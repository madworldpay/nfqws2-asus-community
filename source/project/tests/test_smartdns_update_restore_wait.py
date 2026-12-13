"""Verify the PHP observer of an already-dispatched legacy native restore."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, PUBLIC, ROOT


REQUEST = 'a' * 32
PROFILE = 'b' * 64
BOOT = Path('/proc/sys/kernel/random/boot_id').read_text().strip()

RECOVERY = r'''
set -eu
umask 077
root=$(dirname "$0")
mode=$(cat "$root/mode")
publish_phase() {
    sed "s/^phase.*/phase	$1/" "$root/state" > "$root/next-state"
    mv "$root/next-state" "$root/state"
}
case "$1" in
    rollback)
        printf '%s\n' "$2" >> "$root/dispatches"
        request=$2
        if [ "$mode" = foreign ]; then request=dddddddddddddddddddddddddddddddd;fi
        printf '1\t%s\t%s\n' "$request" "$(cat /proc/sys/kernel/random/boot_id)" > "$root/next-marker"
        mv "$root/next-marker" "$root/live-restore"
        exit 1;;
    guard)
        while [ ! -f "$root/live-restore" ]; do sleep 0.02;done
        case "$mode" in
            late|failed)
                publish_phase rolling_back
                sleep 0.5
                if [ "$mode" = failed ]; then
                    printf '123.000 %s dns_restart_failed\n' "$2" >> "$root/recovery.log"
                    publish_phase conflict
                else
                    publish_phase rolled_back
                    printf '123.000 %s rolled_back\n' "$2" >> "$root/recovery.log"
                    rm "$root/live-restore"
                fi;;
            *) while :; do sleep 0.05;done;;
        esac;;
esac
'''

CALL_BACKEND = """
require $argv[1].'/smartdns-native.php';
require_once $argv[1].'/update-store.php';
$root=$argv[2];$owner=(int)$argv[5];
$store=new AsusSmartDnsStore($root,$owner);
$installer=new AsusSmartDnsInstaller($root,$owner);
$backend=new AsusSmartDnsNativeBackend($store,$installer,['native'=>$root],['owner'=>$owner]);
try {
    $job=['request_id'=>$argv[3],'profile_hash'=>$argv[4]];
    $ok=$backend->restore($job,[],AsusUpdateStore::uptime()+(float)$argv[6]);
    echo json_encode(['ok'=>$ok,'failure'=>$backend->restoreFailure()]);
} catch (RuntimeException $error) {
    echo json_encode(['error'=>$error->getMessage()]);
}
"""

SHELL_WAITER = r'''
set -u
. "$1"
shift
sd_bb=advance_poll
sd_root=/fixture
polls=0
advance_poll() { [ "$1:$2" = sleep:1 ] || exit 2;polls=$((polls+1)); }
slj_stamp() { printf 'valid\n'; }
sd_before() { [ "$polls" -lt "$1" ]; }
sd_state_load() {
    sd_request_id=one
    sd_boot_id=boot
    sd_guard_pid=7
    sd_guard_ticks=25
    if [ "$polls" -ge 28 ]; then sd_phase=rolled_back;else sd_phase=rolling_back;fi
}
slb_wait_restore one boot 7 25 '' "$@"
'''

START_GUARD = r'''
set -eu
umask 077
root=$(dirname "$0")
while [ ! -f "$root/expected-ready" ]; do sleep 0.02;done
sleep 0.25
cat "$root/expected-ready" > "$root/next-ready"
mv "$root/next-ready" "$root/ready"
while :; do sleep 0.05;done
'''

CALL_GUARD_WAITER = """
require $argv[1].'/smartdns-native.php';
$root=$argv[2];$request=$argv[3];$profile=$argv[4];$owner=(int)$argv[5];$mode=$argv[6];
$tcp=@stream_socket_server('tcp://127.0.0.1:0');
if ($tcp===false) {echo json_encode(['skip'=>'loopback sockets unavailable']);exit;}
$port=(int)substr(strrchr(stream_socket_get_name($tcp,false),':'),1);
$udp=$mode==='missing_udp'?null:@stream_socket_server('udp://127.0.0.1:'.$port,$errno,$error,STREAM_SERVER_BIND);
if ($udp===false) {echo json_encode(['skip'=>'loopback UDP socket unavailable']);exit;}
$guard=proc_open(['/bin/sh',$root.'/recovery.sh','guard',$request],
    [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes);
try {
    $runtime=AsusDpiRuntime::identity(getmypid());
    $pid=proc_get_status($guard)['pid'];$guardian=AsusDpiRuntime::identity($pid);
    if ($guardian===null || $runtime===null) throw new RuntimeException('fixture_identity');
    $state=['schema'=>'2','request_id'=>$request,'boot_id'=>$runtime['boot_id'],'phase'=>'prepared','deadline'=>'0.000',
        'guard_pid'=>(string)$pid,'guard_ticks'=>$guardian['starttime'],'runtime_pid'=>(string)$runtime['pid'],
        'runtime_ticks'=>$runtime['starttime'],'runtime_exe'=>$runtime['exe'],'hook_created'=>'0','profile_hash'=>$profile,
        'runtime_port'=>'6054','runtime_request_id'=>$request,'runtime_pointer'=>''];
    $raw='';foreach ($state as $key=>$value) $raw.=$key.chr(9).$value.chr(10);
    file_put_contents($root.'/state',$raw);chmod($root.'/state',0600);
    $proof=$mode==='foreign'?str_repeat('d',32):$request;
    file_put_contents($root.'/expected-ready',"$proof $pid ".$guardian['starttime'].' '.$runtime['boot_id'].chr(10));
    $backend=new AsusSmartDnsNativeBackend(new AsusSmartDnsStore($root,$owner),
        new AsusSmartDnsInstaller($root,$owner),['native'=>$root],['owner'=>$owner]);
    $wait=new ReflectionMethod($backend,'waitForGuardian');
    $ready=$wait->invoke($backend,$state,$runtime['exe'],$port,$mode==='short'?0.1:0.65);
    echo json_encode(['ok'=>$ready['guard_identity']['pid']===$pid && $ready['identity']===$runtime]);
} catch (RuntimeException $error) {
    echo json_encode(['error'=>$error->getMessage()]);
} finally {
    proc_terminate($guard);
    proc_close($guard);
}
"""


class SmartDnsUpdateRestoreWaitTests(unittest.TestCase):
    def run_restore(self, mode, budget=3):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            recovery = root / 'recovery.sh'
            recovery.write_text(RECOVERY)
            (root / 'mode').write_text(mode)
            with subprocess.Popen(['/bin/sh', str(recovery), 'guard', REQUEST]) as guardian:
                try:
                    stat = Path(f'/proc/{guardian.pid}/stat').read_text()
                    ticks = stat.rsplit(') ', 1)[1].split()[19]
                    state = dict(schema='2', request_id=REQUEST, boot_id=BOOT, phase='confirmed',
                                 deadline='0.000', guard_pid=str(guardian.pid), guard_ticks=ticks,
                                 runtime_pid='2', runtime_ticks='1', runtime_exe='/fixture/smartdns',
                                 hook_created='0', profile_hash=PROFILE, runtime_port='6054',
                                 runtime_request_id=REQUEST, runtime_pointer='1:2:'+'c'*64)
                    journal = root / 'state'
                    journal.write_text(''.join(f'{key}\t{value}\n' for key, value in state.items()))
                    journal.chmod(0o600)
                    result = subprocess.run(
                        [PHP, '-n', '-r', CALL_BACKEND, str(PUBLIC), str(root), REQUEST, PROFILE,
                         str(os.getuid()), str(budget)],
                        text=True, capture_output=True, timeout=5, check=True,
                    )
                    self.assertEqual(result.stderr, '')
                    self.assertEqual((root / 'dispatches').read_text().splitlines(), [REQUEST])
                    return json.loads(result.stdout), (root / 'live-restore').exists()
                finally:
                    if guardian.poll() is None:
                        guardian.terminate()

    def test_waits_for_exact_guard_after_short_legacy_waiter(self):
        self.assertEqual(self.run_restore('late'), ({'ok': True, 'failure': None}, False))

    def test_stops_on_native_conflict_and_retains_specific_fresh_failure(self):
        self.assertEqual(self.run_restore('failed'), ({'ok': False, 'failure': 'dns_restart_failed'}, True))

    def test_rejects_foreign_marker_and_keeps_it(self):
        self.assertEqual(self.run_restore('foreign'), ({'error': 'invalid_state'}, True))

    def test_existing_deadline_expires_without_replay_or_marker_cleanup(self):
        self.assertEqual(self.run_restore('timeout', budget=0.4), ({'ok': False, 'failure': None}, True))

    def test_native_waiter_uses_existing_bound_and_preserves_legacy_polls(self):
        source = ROOT / 'asus/smartdns/live-restore.sh'
        command = ['/bin/sh', '-c', SHELL_WAITER, 'restore-waiter', str(source)]
        for deadline, expected in (([], 1), (['60'], 0), (['20'], 1)):
            with self.subTest(deadline=deadline):
                result = subprocess.run(command+deadline, capture_output=True, timeout=3)
                self.assertEqual(result.stderr, b'')
                self.assertEqual(result.returncode, expected)

    def test_waits_for_late_guardian_and_requires_bound_receipt_and_both_ports(self):
        for mode, expected in (
            ('late', {'ok': True}), ('short', {'error': 'guard_unavailable'}),
            ('foreign', {'error': 'guard_unavailable'}), ('missing_udp', {'error': 'guard_unavailable'}),
        ):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary)
                (root / 'recovery.sh').write_text(START_GUARD)
                result = subprocess.run(
                    [PHP, '-n', '-r', CALL_GUARD_WAITER, str(PUBLIC), str(root), REQUEST, PROFILE, str(os.getuid()), mode],
                    text=True, capture_output=True, timeout=3, check=True,
                )
                self.assertEqual(result.stderr, '')
                outcome = json.loads(result.stdout)
                if 'skip' in outcome:
                    self.skipTest(outcome['skip'])
                self.assertEqual(outcome, expected)
