"""Exercise the router button with the production store and detached worker in a private /opt."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, PUBLIC, ROOT


class RouterInstallTests(unittest.TestCase):
    def test_entware_targets_do_not_accept_cross_abi_or_big_endian(self):
        script = '''require $argv[1].'/mtproto-install-api.php';
        foreach ([['aarch64-3.10','aarch64',8,true],['mipsel-3.4','mips',4,true],
                  ['mipsel-3.4','mips',4,false],['mips-3.4','mips',4,true],
                  ['aarch64-3.10','mipsel',4,true],['aarch64-3.10','aarch64',4,true]] as $target)
            echo (int)AsusMtprotoInstall::supportedEntware(...$target);'''
        self.assertEqual(subprocess.check_output([PHP,'-n','-r',script,PUBLIC]),b'110000')

    def test_rejects_untrusted_programs_actions_paths_and_ports(self):
        script = """require $argv[1].'/mtproto-install-api.php';
        $base=['cmd'=>'mtprotoinstall','csrf_token'=>'test','request_id'=>str_repeat('a',32),
               'port'=>'1443','secret'=>'dd'.str_repeat('1',32)];$results=[];
        foreach([[],['port'=>'443'],['port'=>'65536'],['port'=>[]],['secret'=>'bad'],
                 ['request_id'=>'../x'],['program'=>'other'],['method'=>'linux'],['action'=>'remove']] as $change){
          try{AsusMtprotoInstall::validate(array_replace($base,$change));$results[]=true;}
          catch(RuntimeException $e){$results[]=false;}
        }echo json_encode($results);"""
        proc = subprocess.run([PHP, '-n', '-r', script, str(PUBLIC)], check=True, capture_output=True)
        self.assertEqual(json.loads(proc.stdout), [True]+[False]*8)

    def test_maintenance_has_no_client_connection_settings_or_paths(self):
        script = """require $argv[1].'/mtproto-install-api.php';
        $update=['cmd'=>'mtprotoinstallupdate','csrf_token'=>'test','request_id'=>str_repeat('a',32)];
        $rollback=array_replace($update,['cmd'=>'mtprotoinstallrollback','rollback_id'=>str_repeat('b',32)]);
        $results=[];
        foreach([$update,$rollback,$update+['port'=>'1443'],$update+['secret'=>str_repeat('b',32)],
                 $update+['program'=>'/bin/sh'],array_replace($rollback,['rollback_id'=>'../old']),
                 array_diff_key($rollback,['rollback_id'=>true]),$rollback+['path'=>'/tmp/stage']] as $post) {
            try {AsusMtprotoInstall::validate($post);$results[]=true;}
            catch(RuntimeException $e){$results[]=false;}
        }echo json_encode($results);"""
        proc = subprocess.run([PHP, '-n', '-r', script, str(PUBLIC)], check=True, capture_output=True)
        self.assertEqual(json.loads(proc.stdout), [True, True]+[False]*6)

    @unittest.skipUnless(shutil.which('bwrap') and shutil.which('busybox'), 'requires a private Linux mount and network namespace')
    def test_live_job_reopen_retry_and_telegram_failure_in_isolated_entware(self):
        self.exercise_jobs(False)

    @unittest.skipUnless(shutil.which('bwrap') and shutil.which('busybox'), 'requires isolated Entware')
    def test_keenetic_jobs_with_emulated_cpu_and_offline_telegram(self):
        self.exercise_jobs(True)

    @unittest.skipUnless(os.environ.get('NFQWS_TEST_ENTWARE_PHP_ROOTS') and
                             os.environ.get('NFQWS_TEST_QEMU_DIR') and shutil.which('bwrap') and
                             shutil.which('busybox'), 'local Entware PHP roots and QEMU required')
    def test_entware_guest_jobs_without_replacing_php_machine(self):
        # Offline, unpacked runtime fixtures: <arch>/opt/{bin/php-cgi,lib}.
        for arch, cpu in [('aarch64-3.10', 'aarch64'), ('mipsel-3.4', 'mipsel')]:
            with self.subTest(arch=arch):
                self.exercise_jobs(True, arch, cpu)

    def exercise_jobs(self, keenetic, arch='aarch64-3.10', cpu=None):
        with tempfile.TemporaryDirectory() as directory:
            opt = Path(directory)
            for rel in ['bin', 'libexec/nfqws2-asus', 'lib/nfqws2-asus/mtproto', 'share', 'etc/init.d']:
                (opt/rel).mkdir(parents=True, exist_ok=True)
            if cpu:
                guest = Path(os.environ['NFQWS_TEST_ENTWARE_PHP_ROOTS']) / arch / 'opt'
                emulator = Path(os.environ['NFQWS_TEST_QEMU_DIR']) / ('qemu-' + cpu)
                shutil.copytree(guest/'lib', opt/'lib', dirs_exist_ok=True, symlinks=True)
                shutil.copyfile(guest/'bin/php-cgi', opt/'bin/php-real')
                (opt/'bin/php-real').chmod(0o755)
                wrapper = opt/'bin/php-cgi'
                wrapper.write_text('#!/bin/sh\nexec /qemu /opt/bin/php-real -d display_errors=0 '
                                   '-d log_errors=0 -d cgi.force_redirect=0 -q "$@"\n')
                wrapper.chmod(0o755)
            else:
                (opt/'bin/php-cgi').symlink_to(Path(PHP).resolve())
            (opt/'bin/opkg').symlink_to('/bin/false')
            python = opt/'bin/python3'
            python.write_text('''#!/bin/sh
if [ -f /opt/rollback-receipt ]; then
    printf '{"managed":true,"rollback_id":"%s","recovery_pending":false}\\n' "$(cat /opt/rollback-receipt)"
else
    printf '{"managed":true,"rollback_id":null,"recovery_pending":false}\\n'
fi
''')
            python.chmod(0o755)
            (opt/'libexec/nfqws2-asus/busybox').symlink_to(shutil.which('busybox'))
            web = opt/'share/nfqws-asus-web'
            if keenetic:
                shutil.copytree(PUBLIC, web)
                web.chmod(0o755)
                web.parent.chmod(0o755)
                (web/'platform-profile.json').write_text('{"schema_version":1,"platform":"keenetic-entware"}')
                (opt/'bin/busybox').symlink_to(shutil.which('busybox'))
                (opt/'libexec/nfqws2-asus/busybox').unlink()
                (opt/'bin/opkg').unlink()
                (opt/'bin/opkg').write_text('''#!/bin/sh
[ "$1" = status ] && [ "$2" = nfqws2-keenetic-community ] || exit 1
echo "Package: $2"
echo 'Status: install ok installed'
cat /opt/fixture-arch
echo 'Version: 1.6.2'
''')
                (opt/'bin/opkg').chmod(0o755)
                (opt/'fixture-arch').write_text('Architecture: ' + arch + '\n')
                if not cpu:
                    # The host runs x86_64 PHP. Keep the application, guard and ABI checks intact.
                    api = web/'mtproto-install-api.php'
                    script = api.read_text()
                    self.assertEqual(script.count("php_uname('m')"), 1)
                    api.write_text(script.replace("php_uname('m')","'aarch64'"))
            else:
                web.symlink_to(PUBLIC)
            lib = opt/'lib/nfqws2-asus/mtproto'
            shutil.copyfile(ROOT/'asus/mtproto/worker.php', lib/'worker.php')
            (lib/'control.py').touch()
            # The proxy installer is the only simulated service. Nothing can reach the LAN.
            (lib/'install.sh').write_text('''#!/bin/sh
set -eu
case "${1:-install}" in
    update|rollback)
        if IFS= read -r extra; then exit 29; fi
        printf '%s\\n' "$1" >> /opt/maintenance
        if [ "$1" = update ]; then
            [ "$#" -eq 1 ]
            printf 'cccccccccccccccccccccccccccccccc' > /opt/rollback-receipt
        else
            [ "$#" -eq 2 ]
            [ "$2" = "$(cat /opt/rollback-receipt)" ] || exit 22
            rm /opt/rollback-receipt
        fi
        exit 0
        ;;
esac
IFS= read -r port
IFS= read -r key
echo invoked >> /opt/invocations
sleep 0.4
if [ "$port" = 1444 ]; then exit 19; fi
umask 077
mkdir /opt/share/nfqws-mtproto
printf '{"port":%s,"secret":"%s"}' "$port" "$key" > /opt/share/nfqws-mtproto/config.json
touch /opt/share/nfqws-mtproto/run.py /opt/etc/init.d/S98nfqws-mtproto
''')
            (lib/'install.sh').chmod(0o755)
            (opt/'test.php').write_text('''<?php
require '/opt/share/nfqws-asus-web/mtproto-install-api.php';
$api=new AsusMtprotoInstall();$base=['cmd'=>'mtprotoinstall','csrf_token'=>'x',
 'request_id'=>str_repeat('a',32),'secret'=>'dd'.str_repeat('1',32),'port'=>'1444'];
$poll=['cmd'=>'mtprotoinstallstatus','csrf_token'=>'x'];
function finish($api,$poll) {
    for($i=0;$i<100;$i++){usleep(50000);$s=$api->dispatch($poll)['job'];
      if(in_array($s['state'],['completed','failed'],true))return $s;}
    throw new RuntimeException('test timeout');
}
$out=[];$out[]=$api->dispatch($base)['job']['state'];
$out[]=$api->dispatch($base)['job']['id']===$base['request_id'];
try{$api->dispatch(array_replace($base,['request_id'=>str_repeat('c',32)]));$out[]='bad';}
catch(RuntimeException $e){$out[]=$e->getMessage();}
$out[]=finish($api,$poll)['code'];$base['port']='1443';$base['request_id']=str_repeat('b',32);
$api->dispatch($base);$s=finish($api,$poll);$out[]=$s['state'];
$out[]=array_keys($s);$link=['cmd'=>'mtprotoinstalllink','csrf_token'=>'x','request_id'=>$s['id']];
$out[]=$api->dispatch($link)['secret']===$base['secret'];$out[]=$api->dispatch($base)['job']['state'];
$out[]=count(file('/opt/invocations'));
$update=['cmd'=>'mtprotoinstallupdate','csrf_token'=>'x','request_id'=>str_repeat('d',32)];
$api->dispatch($update);$out[]=finish($api,$poll)['action'];
$current=$api->dispatch($poll);$out[]=$current['rollback_id'];
$rollback=['cmd'=>'mtprotoinstallrollback','csrf_token'=>'x','request_id'=>str_repeat('e',32),'rollback_id'=>str_repeat('a',32)];
$api->dispatch($rollback);$out[]=finish($api,$poll)['code'];
$rollback['request_id']=str_repeat('f',32);$rollback['rollback_id']=$current['rollback_id'];
$api->dispatch($rollback);$out[]=finish($api,$poll)['state'];$out[]=$api->dispatch($poll)['rollback_id'];
$out[]=$api->dispatch($rollback)['job']['state'];$out[]=count(file('/opt/maintenance'));
$out[]=$api->command(['update']);$out[]=$api->dispatch($poll)['rollback_id'];
$out[]=$api->command(['rollback',str_repeat('c',32)]);$out[]=$api->dispatch($poll)['rollback_id'];
try{$api->command(['remove']);$out[]='bad';}catch(RuntimeException $e){$out[]=$e->getMessage();}
echo json_encode($out);
''')
            args = ['bwrap','--unshare-user','--uid','0','--gid','0','--unshare-net','--unshare-pid',
                    '--ro-bind','/','/','--bind',str(opt),'/opt','--proc','/proc','--dev','/dev',
                    '/opt/bin/php-cgi','-n','-f','/opt/test.php']
            if cpu:
                # The actual PHP executable queries its own word size, byte order
                # and machine. Only the package status stanza is supplied by us.
                args[args.index('--ro-bind'):] = [
                    '--ro-bind', '/usr', '/usr', '--symlink', 'usr/bin', '/bin',
                    '--symlink', 'usr/lib', '/lib', '--symlink', 'usr/lib64', '/lib64',
                    '--tmpfs', '/tmp', '--proc', '/proc', '--dev', '/dev',
                    '--bind', str(opt), '/opt', '--ro-bind', str(emulator), '/qemu',
                    '--clearenv', '--setenv', 'PATH', '/usr/bin:/bin',
                    '/opt/bin/php-cgi', '-n', '-f', '/opt/test.php',
                ]
                self.assertEqual((web/'mtproto-install-api.php').read_bytes(),
                                 (PUBLIC/'mtproto-install-api.php').read_bytes())
                (opt/'verify.php').write_text('''<?php
require '/opt/share/nfqws-asus-web/mtproto-install-api.php';
$check=new ReflectionMethod(AsusMtprotoInstall::class,'checkTarget');
try { $check->invoke(null); echo 'accepted'; }
catch (RuntimeException $e) { echo $e->getMessage(); }
''')
                wrong = 'mipsel-3.4' if cpu == 'aarch64' else 'aarch64-3.10'
                for label, expected in [(wrong, 'unsupported_runtime'), (arch, 'accepted')]:
                    (opt/'fixture-arch').write_text('Architecture: ' + label + '\n')
                    probe = subprocess.run(args[:-1]+['/opt/verify.php'], capture_output=True, text=True, timeout=10)
                    self.assertEqual(probe.returncode, 0)
                    self.assertEqual(probe.stdout, expected)
            run = subprocess.run(args, capture_output=True, text=True, timeout=25)
            if not cpu and run.returncode and run.stderr.startswith('bwrap:'):
                self.skipTest(run.stderr.strip())
            self.assertEqual(run.returncode, 0, run.stdout+run.stderr)
            self.assertEqual(json.loads(run.stdout), ['queued',True,'busy','telegram_unreachable','completed',
                             ['id','state','code','port'],True,'completed',2,
                             'update','c'*32,'rollback_unavailable','completed',None,'completed',3,
                             None,'c'*32,None,None,'invalid_request'])
            self.assertNotIn('"key"',(opt/'var/lib/nfqws2-asus/mtproto-installer/install.json').read_text())
