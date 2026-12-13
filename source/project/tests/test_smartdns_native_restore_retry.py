"""Use the production guardian loop with protected metadata and a local restore fault."""

import fcntl
from pathlib import Path
import subprocess
import tempfile
import time
import unittest


SOURCE = Path(__file__).resolve().parents[1] / 'asus' / 'smartdns'
REQUEST = 'a' * 32
BOOT = Path('/proc/sys/kernel/random/boot_id').read_text().strip()

FIRMWARE = r'''
sd_bb=/bin/busybox
sd_opt=$sd_root/opt
sd_updates=$sd_root
sd_lock() {
    exec 7>>"$sd_root/state.lock" || return 1
    flock -n 7 || { exec 7>&-;return 3; }
}
sd_unlock() { exec 7>&-; }
sd_protected() { [ -f "$1" ] && [ ! -L "$1" ]; }
sd_startof() { awk '{print $22}' "/proc/$1/stat" 2>/dev/null; }
sd_same() { [ -n "$2" ] && [ "$(sd_startof "$1")" = "$2" ]; }
sd_runtime_alive() { return 0; }
sd_before() { return 0; }
sd_now() { printf '1.000\n'; }
sd_log() { :; }
sd_rollback() {
    sd_phase=rolling_back
    sd_state_save || return 1
    printf '%s\n' restart >> "$sd_root/attempts"
    if [ -f "$sd_root/restart-fail" ]; then
        sd_phase=conflict
        sd_state_save
        return 1
    fi
    sd_phase=rolled_back
    sd_state_save
}
'''

BOOTSTRAP = r'''
slb_load() {
    . "$sd_root/live-journal.sh" || return 1
    slj_root=$sd_root
    slj_owner=$(id -u)
    . "$sd_root/live-restore.sh"
}
slg_tick() { :; }
slb_maybe_finish() { :; }
'''

WAIT_RESTORE = r'''
. "$1/native-common.sh"
. "$1/live-bootstrap.sh"
slb_load || exit 2
fixture_busybox() {
    if [ "$1" = cmp ] && [ "$3" = "$sd_root/state" ] && [ -f "$sd_root/replacement" ]; then
        # Publish only after tr opened the prior, valid state file.
        /bin/busybox cat > "$sd_root/read-before-rename" &&
            /bin/busybox mv "$sd_root/replacement" "$sd_root/state" || return 2
        /bin/busybox cmp -s "$sd_root/state" "$sd_root/read-before-rename"
    else
        /bin/busybox "$@"
    fi
}
sd_bb=fixture_busybox
previous=$(slj_stamp "$sd_root/state" 16384) || exit 2
slb_wait_restore "$2" "$3" "$4" "$5" "$previous"
'''


@unittest.skipUnless(Path('/bin/busybox').is_file(), 'requires BusyBox')
class SmartDnsNativeRestoreRetryTests(unittest.TestCase):
    def setUp(self):
        fixture = tempfile.TemporaryDirectory()
        self.addCleanup(fixture.cleanup)
        self.root = Path(fixture.name)
        for name in ('live-journal.sh', 'live-restore.sh'):
            self.write(name, (SOURCE / name).read_text(), 0o700)
        self.write('native-state.sh', (SOURCE / 'native-state.sh').read_text().replace(
            '/jffs/nfqws2-asus-smartdns', str(self.root)), 0o700)
        self.write('native-common.sh', '. "'+str(self.root/'native-state.sh')+'"\n'+FIRMWARE, 0o700)
        self.write('live-bootstrap.sh', BOOTSTRAP, 0o700)
        self.write('recovery.sh', (SOURCE / 'recovery.sh').read_text().replace(
            '/jffs/nfqws2-asus-smartdns/native-common.sh', str(self.root/'native-common.sh')), 0o700)
        (self.root/'opt/smartdns').mkdir(parents=True)
        self.write('apply.lock', '')
        self.write('restart-fail', '')
        state = dict(schema='2', request_id=REQUEST, boot_id=BOOT, phase='prepared', deadline='0.000',
                     guard_pid='0', guard_ticks='0', runtime_pid='2', runtime_ticks='1',
                     runtime_exe='/fixture/smartdns', hook_created='0', profile_hash='b'*64,
                     runtime_port='6054', runtime_request_id=REQUEST, runtime_pointer='')
        self.replace_state(state)
        self.guard = subprocess.Popen(
            ['/bin/sh', str(self.root/'recovery.sh'), 'guard', REQUEST],
            stdout=subprocess.DEVNULL, stderr=subprocess.PIPE,
        )
        self.addCleanup(self.close_guard)
        deadline = time.monotonic()+3
        while not (self.root/'ready').exists():
            if self.guard.poll() is not None or time.monotonic() >= deadline:
                self.fail('fixture guardian did not publish its identity')
            time.sleep(0.02)
        with (self.root/'state.lock').open() as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            state = self.state()
            self.assertEqual(int(state['guard_pid']), self.guard.pid)
            state['phase'] = 'confirmed'
            state['runtime_pointer'] = '1:2:'+'c'*64
            self.replace_state(state)
        self.assertEqual(self.rollback(), 1)
        self.assertEqual(self.state()['phase'], 'conflict')
        self.assertEqual(self.attempts(), ['restart'])

    def write(self, name, data, mode=0o600):
        path = self.root/name
        path.write_text(data)
        path.chmod(mode)

    def state(self):
        return dict(line.split('\t', 1) for line in (self.root/'state').read_text().splitlines())

    def replace_state(self, state):
        self.write('fixture-state', self.encode_state(state))
        (self.root/'fixture-state').replace(self.root/'state')

    @staticmethod
    def encode_state(state):
        return ''.join(f'{name}\t{value}\n' for name, value in state.items())

    def close_guard(self):
        if self.guard.poll() is None:
            self.guard.kill()
        self.guard.communicate(timeout=3)

    def rollback(self):
        deadline = time.monotonic()+3
        while True:
            result = subprocess.run(
                ['/bin/sh', str(self.root/'recovery.sh'), 'rollback', REQUEST],
                capture_output=True, timeout=7,
            )
            if result.returncode != 3 or time.monotonic() >= deadline:
                self.assertEqual(result.stderr, b'')
                return result.returncode
            time.sleep(0.02)

    def attempts(self):
        return (self.root/'attempts').read_text().splitlines()

    def test_explicit_same_boot_retry_reaches_original_guard_once(self):
        original = self.state()
        time.sleep(1.2)
        self.assertEqual(self.attempts(), ['restart'])
        self.assertIsNone(self.guard.poll())
        (self.root/'restart-fail').unlink()
        self.assertEqual(self.rollback(), 0)
        self.assertEqual(self.attempts(), ['restart', 'restart'])
        self.assertEqual(self.state(), {**original, 'phase':'rolled_back'})
        self.assertEqual(self.guard.wait(timeout=3), 0)
        self.assertFalse((self.root/'live-restore').exists())

    def test_each_failed_generation_waits_for_another_explicit_retry(self):
        marker = self.root/'live-restore'
        original = (marker.stat().st_ino, marker.read_bytes())
        self.assertEqual(self.rollback(), 1)
        self.assertNotEqual(marker.stat().st_ino, original[0])
        self.assertEqual(marker.read_bytes(), original[1])
        time.sleep(1.2)
        self.assertEqual(self.attempts(), ['restart', 'restart'])
        self.assertEqual(self.state()['phase'], 'conflict')

    def test_foreign_marker_cannot_be_replaced_or_rearmed(self):
        foreign = '1\t'+'d'*32+'\t'+BOOT+'\n'
        self.write('live-restore', foreign)
        (self.root/'restart-fail').unlink()
        self.assertEqual(self.rollback(), 1)
        self.assertEqual((self.root/'live-restore').read_text(), foreign)
        self.assertEqual(self.attempts(), ['restart'])
        self.assertEqual(self.state()['phase'], 'conflict')

    def test_waiter_retries_a_racing_rename_but_refuses_stable_invalid_and_foreign_state(self):
        self.close_guard()
        original = self.state()
        command = ['/bin/sh', '-c', WAIT_RESTORE, 'wait-fixture', str(self.root), REQUEST, BOOT,
                   original['guard_pid'], original['guard_ticks']]
        self.write('replacement', self.encode_state({**original, 'phase':'rolled_back'}))
        self.assertEqual(subprocess.run(command, capture_output=True, timeout=4).returncode, 0)
        self.assertEqual((self.root/'read-before-rename').read_text(), self.encode_state(original))
        self.assertFalse((self.root/'replacement').exists())

        self.write('state', 'invalid\n')
        self.assertEqual(subprocess.run(command, capture_output=True, timeout=2).returncode, 1)
        self.replace_state({**original, 'phase':'rolled_back', 'request_id':'d'*32})
        self.assertEqual(subprocess.run(command, capture_output=True, timeout=2).returncode, 1)
