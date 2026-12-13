"""Recover stock DNS from a dead ASUS guardian with real local DNS sockets."""
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import unittest

from test_dpi_normalize import PHP, PUBLIC, ROOT
import test_smartdns_recovery as recovery
from test_smartdns_profile import profile


CALL = r'''require $argv[1].'/smartdns-config-api.php';
$root=$argv[2];$native=$root.'/jffs';$id=$argv[3];$owner=(int)$argv[4];
$store=new AsusSmartDnsStore($root.'/store',$owner);
$backend=new AsusSmartDnsNativeBackend($store,new AsusSmartDnsInstaller(),
    ['native'=>$native,'library'=>$root.'/package'],['owner'=>$owner]);
try {
    if ($argv[5]==='seed') {
        $profile=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
        $hash=$store->saveDraft($profile);$base=str_repeat('a',64);
        $store->savePreview(['id'=>str_repeat('b',32),'profile_hash'=>$hash,
            'baseline_hash'=>$base,'expires_uptime'=>PHP_FLOAT_MAX]);
        $store->begin($id,$hash,$base);
        $backup=$store->backup(['candidate_profile'=>$profile]);
        $store->transition($id,['applying'],['state'=>'confirmed',
            'active'=>['profile'=>$profile,'profile_hash'=>$hash,'backup_id'=>$backup]]);
        echo json_encode(['hash'=>$hash]);
    } else {
        $post=['cmd'=>'smartdnsrollback','request_id'=>$id,'csrf_token'=>'token'];
        $result=AsusSmartDnsConfigApi::dispatch($post,
            ['store'=>$store,'backend'=>$backend,'lease'=>fn()=>null,
                'writer'=>fn($fn)=>$fn(),'jobs_deps'=>['owner'=>$owner]]);
        echo json_encode(['status'=>$result,'live_busy'=>$backend->liveBusy()]);
    }
} catch (Throwable $e) {echo json_encode(AsusSmartDnsConfigApi::error($e));}'''


@unittest.skipUnless(shutil.which('dnsmasq') and shutil.which('gcc'), 'requires dnsmasq and gcc')
class SmartDnsOrphanStockTests(unittest.TestCase):
    def setUp(self):
        self.fixture = recovery.SmartDnsRecoveryTests()
        self.fixture.setUp()
        self.addCleanup(self.fixture.tearDown)
        self.root = self.fixture.root
        self.jffs = self.fixture.jffs
        package = self.root/'package'
        package.mkdir(mode=0o700)
        shutil.copyfile(self.jffs/'recovery.sh', package/'recovery.sh')
        (package/'recovery.sh').chmod(0o700)
        seed = self.call('seed')
        self.assertIn('hash', seed, seed)
        guardian = self.fixture.foreign.pid
        ticks = Path(f'/proc/{guardian}/stat').read_text().rsplit(') ', 1)[1].split()[19]
        self.fixture.runtime.terminate()
        self.fixture.runtime.wait(timeout=3)
        self.fixture.state(schema='2', phase='conflict', guard_pid=str(guardian), guard_ticks=str(int(ticks)+1),
                           runtime_port='6054', runtime_request_id=recovery.JOB, runtime_pointer='',
                           profile_hash=seed['hash'])
        self.write('live-restore', f'1\t{recovery.JOB}\t{self.fixture.boot}\n')
        self.write('live-handoff.lock', '')
        for name in ('live-journal.sh','live-engine-proof.sh','live-retire.sh','live-restore.sh'):
            self.write(name, (recovery.LIB/name).read_text().replace('slj_owner=0',f'slj_owner={os.getuid()}'), 0o700)
        self.write('live-bootstrap.sh', '''
slb_load() {
    for name in live-journal.sh live-engine-proof.sh live-retire.sh live-restore.sh; do
        . "$sd_root/$name" || return 1
    done
    slj_root=$sd_root
}
''', 0o700)
        binary = self.root/'dns-probe-host'
        subprocess.run(['gcc','-Os','-nostdlib','-static','-fno-builtin','-fno-stack-protector',
                        '-fno-pie','-no-pie','-Wl,--build-id=none','-Wl,-z,noexecstack',
                        str(ROOT/'asus/smartdns/dns-probe.c'),'-o',str(binary)], check=True, capture_output=True)
        for port in (6054,6055):
            for socktype in (socket.SOCK_DGRAM,socket.SOCK_STREAM):
                with socket.socket(socket.AF_INET,socktype) as check:
                    try:
                        check.bind(('127.0.0.1',port))
                    except OSError:
                        self.skipTest(f'fixture requires unoccupied local port {port}')
        listener = socket.socket()
        listener.bind(('127.0.0.1',0))
        port = listener.getsockname()[1]
        listener.close()
        dns = subprocess.Popen([shutil.which('dnsmasq'),'--no-daemon','--no-resolv','--no-hosts','--conf-file=/dev/null',
                                '--listen-address=127.0.0.1','--bind-interfaces',f'--port={port}',
                                '--address=/example.com/192.0.2.1'], stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
        self.addCleanup(self.close_dns, dns)
        self.fixture.wait_for(lambda: subprocess.run([str(binary),'127.0.0.1',str(port),'example.com','A','udp','100'],
                                                     capture_output=True, timeout=1).returncode == 0)
        self.write('dns-probe', f'''#!/bin/sh
[ "$1:$2:$3:$4" = '127.0.0.1:53:example.com:A' ] || exit 9
printf '%s\n' "$5" >> "{self.root/'protocols'}"
port={port}
if [ "$5" = tcp ] && [ -f "{self.root/'broken-tcp'}" ]; then port=$(cat "{self.root/'broken-tcp'}");fi
exec "{binary}" "$1" "$port" "$3" "$4" "$5" 500
''', 0o700)

    @staticmethod
    def close_dns(dns):
        if dns.poll() is None:
            dns.terminate()
        dns.communicate(timeout=3)

    def write(self, name, data, mode=0o600):
        path = self.jffs/name
        path.write_text(data)
        path.chmod(mode)
        return path

    def call(self, action='restore'):
        p = subprocess.run([PHP,'-n','-r',CALL,str(PUBLIC),str(self.root),recovery.JOB,str(os.getuid()),action],
                           input=json.dumps(profile()),capture_output=True,text=True,timeout=22)
        self.assertEqual((p.returncode,p.stderr),(0,''),p.stdout+p.stderr)
        return json.loads(p.stdout)

    def test_exact_restore_marker_is_retired_and_reapply_can_continue(self):
        result = self.call()
        self.assertEqual(result.get('status',{}).get('state'),'rolled_back',result)
        self.assertFalse(result['live_busy'])
        self.assertFalse((self.jffs/'live-restore').exists())
        self.assertEqual(self.fixture.hook.read_bytes(),b'#!/bin/sh\n# foreign\n\n# later foreign edit')
        self.assertIn('tcp',(self.root/'protocols').read_text().splitlines())
        self.assertIsNone(self.fixture.foreign.poll())

    def test_stock_restored_with_unmatched_evidence_and_foreign_file_preserved(self):
        stale = self.write('live-context','partial native record')
        exact = stale.read_bytes()
        stamp = stale.stat().st_ino
        other = self.root/'foreign'
        other.write_bytes(b'leave in place')
        (self.jffs/'live-result').symlink_to(other)
        result = self.call()
        self.assertEqual(result.get('status',{}).get('state'),'rolled_back',result)
        self.assertTrue(result['live_busy'])
        self.assertEqual((stale.stat().st_ino,stale.read_bytes()),(stamp,exact))
        self.assertTrue((self.jffs/'live-result').is_symlink())
        self.assertEqual(other.read_bytes(),b'leave in place')

    def test_busy_port_refuses_before_hook_mutation_or_signaling(self):
        self.write('live-context','still occupied')
        hook = self.fixture.hook.read_bytes()
        with socket.socket(socket.AF_INET,socket.SOCK_DGRAM) as foreign:
            foreign.bind(('127.0.0.1',6055))
            self.assertEqual(self.call(),{'error':'busy'})
            self.assertEqual(foreign.getsockname()[1],6055)
        self.assertEqual(self.fixture.hook.read_bytes(),hook)
        self.assertIsNone(self.fixture.foreign.poll())
        self.assertEqual(self.fixture.events.read_text(),'')

    def test_foreign_journal_generation_cannot_restore_the_native_hook(self):
        journal = self.root/'store/state.json'
        data = json.loads(journal.read_text())
        data['job']['boot'] = '00000000-0000-0000-0000-000000000000'
        journal.write_text(json.dumps(data))
        hook = self.fixture.hook.read_bytes()
        self.assertEqual(self.call(), {'error':'busy'})
        self.assertEqual(self.fixture.hook.read_bytes(), hook)
        self.assertEqual(self.fixture.events.read_text(),'')

    def test_udp_alone_cannot_report_stock_restored(self):
        with socket.socket() as no_listener:
            no_listener.bind(('127.0.0.1',0))
            (self.root/'broken-tcp').write_text(str(no_listener.getsockname()[1]))
            result = self.call()
        self.assertEqual(result.get('status',{}).get('state'),'conflict',result)
        self.assertEqual(self.fixture.read_state()['phase'],'conflict')
        self.assertTrue((self.jffs/'live-restore').exists())
        self.assertIn('tcp',(self.root/'protocols').read_text().splitlines())
