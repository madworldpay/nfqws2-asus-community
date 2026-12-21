"""Closed HTTP inputs cannot become shell arguments, paths or hidden defaults."""
import fcntl
import hashlib
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
import test_smartdns_native_restore_retry as native_restore
from test_dpi_normalize import PHP,PUBLIC
from test_smartdns_profile import profile


class SmartDnsConfigApiTests(unittest.TestCase):
    def test_dns_context_only_names_blocked_directives_without_processing_their_arguments(self):
        code = r'''require $argv[1].'/smartdns-config-api.php';
        $io = new AsusReportIO(['tmp'=>$argv[2]]);
        echo json_encode((new ReflectionMethod(AsusSmartDnsConfigApi::class,'dnsContext'))->invoke(null,$io));'''
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            (root/'etc').mkdir()
            config = root/'etc/dnsmasq.conf'
            directory = root/'private-rules'
            directory.mkdir()
            (directory/'one.conf').write_text('server=192.0.2.99\n')
            program = root/'private-loader'
            program.write_text(f'#!/bin/sh\ntouch "{root}/executed"\necho server=192.0.2.98\n')
            program.chmod(0o700)
            for text, expected, state in [
                ('# conf-dir=/private\n#conf-script=/private\nconf-script-other=x\n', [], 'available'),
                ('conf-file=/private\nrev-server=192.0.2.0/24,192.0.2.54\n', [], 'partial'),
                (f'conf-dir = {directory},*.conf\n', ['conf-dir'], 'partial'),
                (f'\tconf-script={program} private-token\n', ['conf-script'], 'partial'),
                (f'conf-dir={directory}\nconf-script={program}\nconf-dir={directory}\n',
                 ['conf-dir','conf-script'], 'partial'),
            ]:
                with self.subTest(expected=expected):
                    source = 'server=192.0.2.53\n' + text
                    config.write_text(source)
                    result = subprocess.run([PHP,'-n','-r',code,str(PUBLIC),work],
                                            timeout=5,capture_output=True,text=True,check=True)
                    self.assertEqual(result.stderr,'')
                    self.assertEqual(json.loads(result.stdout), {
                        'state':state, 'default_servers':['192.0.2.53'], 'conditional_servers':[],
                        'dhcp_dns':[], 'client_overrides_observed':False, 'connectivity_tested':False,
                        **({'blocked_includes':expected} if expected else {}),
                    })
                    self.assertEqual(config.read_text(),source)
                    self.assertFalse((root/'executed').exists())

    def test_dns_context_recognizes_only_the_verified_live_smartdns_pointer(self):
        code = r'''require $argv[1].'/smartdns-config-api.php';
        require_once $argv[1].'/dpi-dns-context.php';
        $io = new AsusReportIO(['tmp'=>$argv[2]]);
        $files = new AsusDpiDnsFiles(['/tmp'=>$argv[2]],(int)$argv[3]);
        $state = json_decode($argv[4],true,8,JSON_THROW_ON_ERROR);
        echo json_encode((new ReflectionMethod(AsusSmartDnsConfigApi::class,'dnsContext'))->invoke(null,$io,$state,$files));'''
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            (root/'etc').mkdir(mode=0o700)
            pointer = root/'nfqws2-smartdns-forward/servers.conf'
            pointer.parent.mkdir(mode=0o700)
            config = root/'etc/dnsmasq.conf'
            managed = 'no-resolv\nservers-file=/tmp/nfqws2-smartdns-forward/servers.conf\nserver=/lan/192.0.2.53\n'

            def read(state):
                result = subprocess.run([PHP,'-n','-r',code,str(PUBLIC),work,str(os.getuid()),json.dumps(state)],
                                        timeout=5,capture_output=True,text=True,check=True)
                self.assertEqual(result.stderr,'')
                return json.loads(result.stdout)

            for port in (6054,6055):
                with self.subTest(port=port):
                    config.write_text(managed)
                    payload = f'server=127.0.0.1#{port}\n'.encode()
                    pointer.write_bytes(payload)
                    pointer.chmod(0o644)
                    stat = pointer.stat()
                    state = {'schema':'2','phase':'confirmed','runtime_port':str(port),
                             'runtime_pointer':f'{stat.st_dev}:{stat.st_ino}:{hashlib.sha256(payload).hexdigest()}'}
                    good = read(state)
                    self.assertEqual(good['state'],'available')
                    self.assertEqual(good['default_servers'],[f'127.0.0.1#{port}'])
                    self.assertEqual(good['conditional_servers'],['/lan/192.0.2.53'])
                    for invalid in (None, dict(state,runtime_pointer='0:1:'+'0'*64),dict(state,phase='rolled_back')):
                        bad = read(invalid)
                        self.assertEqual(bad['state'],'partial')
                        self.assertEqual(bad['default_servers'],[])
                    pointer.write_text('server=192.0.2.99\n')
                    bad = read(state)
                    self.assertEqual(bad['state'],'partial')
                    self.assertEqual(bad['default_servers'],[])
                    pointer.write_bytes(payload)
                    config.write_text(managed+'server=192.0.2.54\n')
                    bad = read(state)
                    self.assertEqual(bad['state'],'partial')
                    self.assertEqual(bad['default_servers'],['192.0.2.54'])

    def validate(self,rows):
        code=r'''$f=$argv[1].'/smartdns-config-api.php';if(!is_file($f)){echo json_encode(['error'=>'missing_config_api']);exit;}
        require $f;$out=[];foreach(json_decode(stream_get_contents(STDIN),true) as $row){try{AsusSmartDnsConfigApi::validate($row);$out[]='ok';}catch(Throwable $e){$out[]=AsusSmartDnsConfigApi::error($e);}}echo json_encode($out);'''
        p=subprocess.run([PHP,'-n','-r',code,str(PUBLIC)],input=json.dumps(rows),capture_output=True,text=True,timeout=5)
        self.assertEqual(p.returncode,0,p.stdout+p.stderr);self.assertEqual(p.stderr,'');return json.loads(p.stdout)

    def test_read_draft_validation_preview_and_connection_commands_have_exact_shapes(self):
        base={'csrf_token':'token'}
        rows=[base|{'cmd':c} for c in ['routercheckup','smartdnsconfigstatus']]
        rows+=[base|{'cmd':'smartdnsdraft','profile':json.dumps(profile())},
               base|{'cmd':'smartdnsvalidate','request_id':'a'*32,'profile_hash':'b'*64},
               base|{'cmd':'smartdnspreview','preview_id':'a'*32},
               base|{'cmd':'smartdnsapply','request_id':'a'*32,'preview_id':'b'*32,'profile_hash':'c'*64,'baseline_hash':'d'*64}]
        rows+=[base|{'cmd':c,'request_id':'a'*32} for c in ['smartdnsconfirm','smartdnsrollback']]
        self.assertEqual(self.validate(rows),['ok']*8)

    def test_unknown_arguments_paths_pollution_or_malformed_identifiers_are_rejected(self):
        base={'cmd':'smartdnsvalidate','csrf_token':'token','request_id':'a'*32,'profile_hash':'b'*64}
        rows=[base|{'path':'/tmp/caller-choice'},base|{'request_id':'../../outside'},base|{'profile_hash':[]},
              base|{'cmd':'smartdnsrestart'},base|{'csrf_token':{}},base|{'config':'server /tmp/command'},
              {'cmd':'smartdnsdraft','csrf_token':'token','profile':'[]'},
              {'cmd':'smartdnsdraft','csrf_token':'token','profile':'x'*65537}]
        out=self.validate(rows);self.assertIsInstance(out,list)
        for item in out:self.assertEqual(item['error'],'invalid_request')

    def test_profile_field_errors_are_specific_and_internal_errors_are_not_echoed(self):
        p=profile();p['upstreams'][0]['address']='resolver.example';p['upstreams'][0]['bootstrap']=[]
        out=self.validate([{'cmd':'smartdnsdraft','csrf_token':'token','profile':json.dumps(p)}])
        self.assertEqual(out,[{'error':'invalid_profile','field':'upstreams.0.bootstrap'}])
        code=r'''require $argv[1].'/smartdns-config-api.php';echo json_encode(AsusSmartDnsConfigApi::error(new RuntimeException('PRIVATE_URL_AND_PATH_CANARY')));'''
        r=subprocess.run([PHP,'-n','-r',code,str(PUBLIC)],capture_output=True,text=True)
        self.assertEqual(r.returncode,0);self.assertNotIn('CANARY',r.stdout);self.assertEqual(json.loads(r.stdout),{'error':'internal_error'})

    def test_dns_hook_permissions_have_a_public_safe_error_code(self):
        code=r'''require $argv[1].'/smartdns-config-api.php';echo json_encode(AsusSmartDnsConfigApi::error(new RuntimeException('hook_permissions')));'''
        r=subprocess.run([PHP,'-n','-r',code,str(PUBLIC)],capture_output=True,text=True)
        self.assertEqual(r.returncode,0,r.stdout+r.stderr)
        self.assertEqual(json.loads(r.stdout),{'error':'hook_permissions'})


    @unittest.skipUnless(Path('/bin/busybox').is_file(), 'requires BusyBox')
    def test_api_retries_only_the_same_native_restore_after_conflict(self):
        fixture = native_restore.SmartDnsNativeRestoreRetryTests(
            'test_explicit_same_boot_retry_reaches_original_guard_once')
        self.addCleanup(fixture.doCleanups)
        fixture.setUp()
        code = r'''require $argv[1].'/smartdns-config-api.php';
        $root=$argv[2];$owner=(int)$argv[3];$id=$argv[5];
        $store=new AsusSmartDnsStore($root.'/store',$owner);
        $backend=new AsusSmartDnsNativeBackend($store,new AsusSmartDnsInstaller(),
            ['native'=>$root],['owner'=>$owner]);
        try {
            if ($argv[4]==='seed') {
                $profile=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
                $hash=$store->saveDraft($profile);$base=str_repeat('a',64);
                $store->savePreview(['id'=>str_repeat('b',32),'profile_hash'=>$hash,
                    'baseline_hash'=>$base,'expires_uptime'=>PHP_FLOAT_MAX]);
                $store->begin($id,$hash,$base);
                $backup=$store->backup(['candidate_profile'=>$profile]);
                $store->transition($id,['applying'],['state'=>'confirmed',
                    'active'=>['profile'=>$profile,'profile_hash'=>$hash,'backup_id'=>$backup]]);
                $store->saveIntent(['schema_version'=>1,'profile'=>$profile,'profile_hash'=>$hash,
                    'engine_sha'=>str_repeat('e',64),'source_request_id'=>$id]);
                echo json_encode(['hash'=>$hash]);
            } else {
                $command=match ($argv[4]) {
                    'validate'=>['cmd'=>'smartdnsvalidate','profile_hash'=>str_repeat('a',64)],
                    'apply'=>['cmd'=>'smartdnsapply','preview_id'=>str_repeat('b',32),
                        'profile_hash'=>str_repeat('a',64),'baseline_hash'=>str_repeat('c',64)],
                    default=>['cmd'=>'smartdnsrollback'],
                };
                $result=AsusSmartDnsConfigApi::dispatch(
                    $command+['request_id'=>$id,'csrf_token'=>'token'],
                    ['store'=>$store,'backend'=>$backend,'lease'=>fn()=>null,
                        'writer'=>fn($fn)=>$fn(),'jobs_deps'=>['owner'=>$owner]]);
                echo json_encode(['result'=>$result,'has_intent'=>$store->intent()!==null]);
            }
        } catch (Throwable $e) {echo json_encode(AsusSmartDnsConfigApi::error($e));}'''

        def dispatch(action, request=native_restore.REQUEST):
            result = subprocess.run(
                [PHP, '-n', '-r', code, str(PUBLIC), str(fixture.root), str(os.getuid()), action, request],
                input=json.dumps(profile()), capture_output=True, text=True, timeout=16,
            )
            self.assertEqual((result.returncode, result.stderr), (0, ''), result.stdout + result.stderr)
            return json.loads(result.stdout)

        seed = dispatch('seed')
        self.assertIn('hash', seed, seed)
        with (fixture.root/'state.lock').open() as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            fixture.replace_state({**fixture.state(), 'profile_hash': seed['hash']})

        (fixture.root/'restart-fail').unlink()
        marker = fixture.root/'live-restore'
        self.assertTrue(marker.exists())
        self.assertEqual(dispatch('restore', 'd'*32), {'error':'busy'})
        for action in ('validate', 'apply'):
            self.assertEqual(dispatch(action, 'd'*32), {'error':'restore_required'})
        fixture.write('live-context', 'foreign live edit')
        self.assertEqual(dispatch('restore'), {'error':'busy'})
        for action in ('validate', 'apply'):
            self.assertEqual(dispatch(action, 'd'*32), {'error':'busy'})
        (fixture.root/'live-context').unlink()
        self.assertEqual(fixture.attempts(), ['restart'])

        result = dispatch('restore')
        self.assertEqual((result.get('result', {}).get('state'), result.get('has_intent')),
                         ('rolled_back', False), result)
        self.assertEqual(fixture.attempts(), ['restart', 'restart'])
        self.assertFalse(marker.exists())


if __name__=='__main__':unittest.main()
