"""Exercise package removal against the native SmartDNS recovery boundary."""
import hashlib
import json
import os
from pathlib import Path
import subprocess
import unittest

from test_dpi_normalize import PHP, PUBLIC
from test_smartdns_profile import profile
from test_smartdns_boot_recovery import install_cold_stock_fixture
import test_smartdns_recovery as native_fixture


class SmartDnsPackageRemoveTests(unittest.TestCase):
    setUp = native_fixture.SmartDnsRecoveryTests.setUp
    tearDown = native_fixture.SmartDnsRecoveryTests.tearDown
    state = native_fixture.SmartDnsRecoveryTests.state
    read_state = native_fixture.SmartDnsRecoveryTests.read_state

    def remove(self, mode):
        self.state(phase='conflict')
        if mode.startswith('wait-'):
            self.prepare_guardian_rollback('rolling_back' if mode=='wait-rolling' else 'confirmed')
        if mode.startswith('previous-'):
            self.state(schema='2', phase='conflict', boot_id='00000000-0000-0000-0000-000000000000',
                       runtime_port='6054', runtime_request_id='c'*32, runtime_pointer='1:2:'+'f'*64)
            install_cold_stock_fixture(self.root,self.jffs)
        if mode=='foreign-edit':
            (self.jffs/'live-request').touch(mode=0o600)
        code = r'''require $argv[1].'/smartdns-lifecycle.php';
        $root=$argv[2];$owner=(int)$argv[3];$mode=$argv[4];$id=str_repeat('c',32);
        $previous=str_starts_with($mode,'previous-');$boot=AsusUpdateStore::boot();
        $old='00000000-0000-0000-0000-000000000000';
        $store=new AsusSmartDnsStore($root.'/dns',$owner,['boot'=>fn()=>$previous?$old:$boot]);
        $profile=json_decode(stream_get_contents(STDIN),true);$hash=$store->saveDraft($profile);
        $store->savePreview(['id'=>str_repeat('b',32),'profile_hash'=>$hash,
            'baseline_hash'=>str_repeat('a',64),'expires_uptime'=>PHP_FLOAT_MAX]);
        $store->begin($id,$hash,str_repeat('a',64));
        $backup=$store->backup(['candidate_profile'=>$profile]);
        $store->transition($id,['applying'],['state'=>'confirmed',
            'active'=>['profile'=>$profile,'profile_hash'=>$hash,'backup_id'=>$backup]]);
        $store->saveIntent(['schema_version'=>1,'profile'=>$profile,'profile_hash'=>$hash,
            'engine_sha'=>str_repeat('e',64),'source_request_id'=>$id]);
        $path=$root.'/jffs/state';
        $native=file_get_contents($path);
        if ($mode==='foreign-request') $native=str_replace($id,str_repeat('f',32),$native);
        $native=str_replace(str_repeat('d',64),$mode==='previous-foreign'?str_repeat('f',64):$hash,$native);
        file_put_contents($path,$native);
        if ($previous) {
            $receipt="claim\t-\n";$digest=hash('sha256',$receipt);
            file_put_contents($root.'/cold-state',str_replace("phase\tconflict\n","phase\trolled_back\n",$native));
            file_put_contents($root.'/cold-receipt',$receipt);
            file_put_contents($root.'/cold-complete',"1\t".$digest."\n");
            file_put_contents($root.'/cold-proof',implode("\t",['1',$old,$boot,$id,$id,$hash,$digest])."\n");
            if (in_array($mode,['previous-failed','previous-delayed'],true)) touch($root.'/cold-unready');
        }
        if ($mode==='orphan') {unlink($path);rename($root.'/jffs',$root.'/orphan');}
        $store=new AsusSmartDnsStore($root.'/dns',$owner);
        $paths=['native'=>$root.'/jffs','library'=>$root.'/lib'];
        $backendDeps=['owner'=>$owner];
        if (str_starts_with($mode,'wait-')) {
            $paths['config']=$root.'/dnsmasq.conf';
            $backendDeps['baseline']=static fn()=>['hash'=>str_repeat('a',64),'conflicts'=>[],
                'snapshot'=>['hook'=>['value'=>file_get_contents($root.'/scripts/dnsmasq.postconf')]]];
        }
        $backend=new AsusSmartDnsNativeBackend($store,new AsusSmartDnsInstaller(),$paths,$backendDeps);
        $pause=static function(int $seconds)use($mode,$root):void {
            if ($mode==='previous-delayed') unlink($root.'/cold-unready');
        };
        $ticks=0;
        $observe=static function()use(&$ticks,$mode,$root,$path,$id):void {
            $ticks++;
            $native=file_get_contents($path);
            if ($mode==='wait-foreign') {
                file_put_contents($path,str_replace($id,str_repeat('f',32),$native));
                return;
            }
            if ($ticks===1) {
                file_put_contents($path,str_replace("phase\tconfirmed\n","phase\trolling_back\n",$native));
                return;
            }
            file_put_contents($root.'/scripts/dnsmasq.postconf',"#!/bin/sh\n# foreign\n# later foreign edit");
            file_put_contents($root.'/dnsmasq.conf',"server=9.9.9.9\nserver=192.0.2.45@wgs1\n");
            chmod($root.'/dnsmasq.conf',0644);
            touch($root.'/finish-guard');
            file_put_contents($path,str_replace("phase\trolling_back\n","phase\trolled_back\n",$native));
            if ($mode==='wait-dns-failed') touch($root.'/failed-tcp');
        };
        $life=new AsusSmartDnsLifecycle($store,$backend,null,
            ['boot_pause'=>$pause,'package_restore_pause'=>$observe]);
        $repeat=null;
        try {
            if ($mode==='reinstall') {
                $result=$life->recoverForPackage();
                $repeat=$life->recoverForPackage()['state'];
            } else {
                $result=$life->stop($mode==='upgrade'?'upgrade':'remove');
            }
        }
        catch (RuntimeException $error) {$result=['error'=>$error->getMessage()];}
        echo json_encode(['result'=>$result,'job'=>$store->transaction()['state'],
            'draft_preserved'=>AsusSmartDnsProfile::hash($store->draft())===$hash,'intent_saved'=>$store->intent()!==null,
            'backup_preserved'=>$store->snapshot($backup)['candidate_profile']===$profile,
            'repeat'=>$repeat,'observations'=>$ticks]);'''
        result = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC), str(self.root),
                                 str(os.getuid()), mode], input=json.dumps(profile()),
                                capture_output=True, text=True, timeout=8)
        self.assertEqual((result.returncode, result.stderr), (0, ''), result.stdout)
        value = json.loads(result.stdout)
        self.assertTrue(value['draft_preserved'])
        self.assertTrue(value['backup_preserved'])
        return value

    def prepare_guardian_rollback(self, phase):
        self.library.chmod(0o755)
        recovery = self.jffs/'recovery.sh'
        recovery.write_text('#!/bin/sh\n[ "$1" = guard ] || exit 2\n'
                            'root=$(dirname "$(dirname "$0")")\n'
                            'while [ ! -f "$root/finish-guard" ]; do sleep 0.02; done\n')
        guard = subprocess.Popen(['/bin/sh', str(recovery), 'guard', native_fixture.JOB])
        self.guards.append(guard)
        ticks = Path(f'/proc/{guard.pid}/stat').read_text().rsplit(') ',1)[1].split()[19]
        self.state(schema='2', phase=phase, guard_pid=str(guard.pid), guard_ticks=ticks,
                   runtime_port='6054', runtime_request_id=native_fixture.JOB, runtime_pointer='1:2:'+'f'*64)
        self.runtime.kill()
        self.runtime.wait()
        (self.library/'primary-dns.sh').write_text('#!/bin/sh\n[ "$1" = identity ] && printf "123 456\\n"\n')
        (self.library/'primary-dns.sh').chmod(0o700)
        probe=self.library/'dns-probe'
        probe.write_text("""#!/bin/sh
[ "$2" = 53 ] || exit 9
root=$(dirname "$(dirname "$0")")
printf '%s\n' "$5" >> "$root/events"
[ "$5" != tcp ] || [ ! -e "$root/failed-tcp" ] || exit 1
printf '%s\n' '{"ok":true,"rcode":0,"truncated":false,"answers":["192.0.2.41"]}'
""")
        probe.chmod(0o700)
        (self.library/'tools.json').write_text(json.dumps({'schema_version':1,
            'dns_probe_sha256':hashlib.sha256(probe.read_bytes()).hexdigest()}))
        (self.library/'tools.json').chmod(0o600)

    def test_waits_for_exact_guardian_rollback_and_rechecks_stock_dns(self):
        result = self.remove('wait-restore')
        self.assertEqual(result['result'].get('state'), 'rolled_back', result)
        self.assertEqual(result['observations'], 2)
        self.assertFalse(result['intent_saved'])
        self.assertEqual(self.events.read_text(), 'udp\ntcp\n')
        self.assertIn('server=192.0.2.45@wgs1', (self.root/'dnsmasq.conf').read_text())

    def test_waiting_cannot_follow_a_replacement_native_request(self):
        result = self.remove('wait-foreign')
        self.assertEqual(result['result'], {'error': 'busy'})
        self.assertEqual(result['observations'], 1)
        self.assertTrue(result['intent_saved'])
        self.assertEqual(self.events.read_text(), '')

    def test_waits_when_native_rollback_started_before_the_package_hook(self):
        result = self.remove('wait-rolling')
        self.assertEqual(result['result'].get('state'), 'rolled_back', result)
        self.assertFalse(result['intent_saved'])
        self.assertEqual(self.events.read_text(), 'udp\ntcp\n')

    def test_terminal_marker_cannot_replace_both_firmware_dns_probes(self):
        result = self.remove('wait-dns-failed')
        self.assertEqual(result['result'], {'error': 'dns_restore_failed'})
        self.assertEqual(result['observations'], 2)
        self.assertTrue(result['intent_saved'])
        self.assertEqual(self.events.read_text(), 'udp\ntcp\n')

    def test_exact_owned_conflict_restores_dns_and_allows_remove(self):
        result = self.remove('remove')
        self.assertEqual(result['result'].get('state'), 'rolled_back', result)
        self.assertFalse(result['intent_saved'])
        self.assertEqual(self.hook.read_bytes(), b'#!/bin/sh\n# foreign\n\n# later foreign edit')
        self.assertEqual(self.events.read_text(), 'restart\nconfigured\nprobe\n')
        self.runtime.wait(timeout=2)
        self.assertIsNone(self.foreign.poll())

    def test_foreign_request_stays_blocked(self):
        self.assert_blocked('foreign-request')

    def test_missing_native_owner_stays_blocked(self):
        self.assert_blocked('orphan')

    def test_foreign_live_operation_stays_blocked(self):
        self.assert_blocked('foreign-edit')

    def test_upgrade_stays_blocked_in_conflict(self):
        self.assert_blocked('upgrade')

    def test_standalone_reinstall_recovers_dns_and_preserves_saved_intent(self):
        result = self.remove('reinstall')
        self.assertEqual(result['result'].get('state'), 'rolled_back', result)
        self.assertEqual(result['repeat'], 'rolled_back')
        self.assertTrue(result['intent_saved'])
        self.assertEqual(self.events.read_text(), 'restart\nconfigured\nprobe\n')

    def test_exact_previous_boot_conflict_requires_stock_recovery_receipt(self):
        result = self.remove('previous-remove')
        self.assertEqual(result['result'].get('state'), 'rolled_back', result)
        self.assertFalse(result['intent_saved'])
        self.assertEqual(self.events.read_text(), 'cold\n')

    def test_previous_boot_recovery_failure_preserves_settings_and_blocks_remove(self):
        result = self.remove('previous-failed')
        self.assertEqual(result['result'], {'error': 'dns_restore_failed'})
        self.assertEqual(result['job'], 'conflict')
        self.assertTrue(result['intent_saved'])
        self.assertEqual(self.events.read_text(), 'cold\n'*4)

    def test_previous_boot_retries_only_until_recovery_succeeds(self):
        result = self.remove('previous-delayed')
        self.assertEqual(result['result'].get('state'), 'rolled_back', result)
        self.assertFalse(result['intent_saved'])
        self.assertEqual(self.events.read_text(), 'cold\n'*2)

    def test_previous_boot_foreign_profile_is_not_recovered(self):
        self.assert_blocked('previous-foreign')

    def assert_blocked(self, mode):
        before = self.hook.read_bytes()
        result = self.remove(mode)
        self.assertEqual(result['result'], {'error': 'busy'})
        self.assertEqual(result['job'], 'conflict')
        self.assertTrue(result['intent_saved'])
        self.assertEqual(self.hook.read_bytes(), before)
        self.assertEqual(self.events.read_text(), '')
        self.assertIsNone(self.foreign.poll())
        self.assertIsNone(self.runtime.poll())
