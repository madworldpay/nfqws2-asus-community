"""Run ASUS checks against fake proc and iptables, never the host firewall."""
import os
from pathlib import Path
import runpy
import shlex
import subprocess
import tempfile
import unittest

ASUS = Path(__file__).resolve().parents[1] / 'asus'
SHELL = shlex.split(os.environ.get('TEST_SHELL', 'sh'))


class AsusQueuePreflightTests(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.queue = self.root / 'nfnetlink_queue'
        self.calls = self.root / 'calls'
        self.builtin = self.root / 'lib/modules/2.6.36.4brcmarm/modules.builtin'
        self.builtin.parent.mkdir(parents=True)
        self.builtin.write_text('kernel/net/netfilter/nfnetlink.ko\nkernel/net/netfilter/nfnetlink_log.ko\n')
        self.modules = self.root / 'modules'
        self.modules.write_text('xt_NFQUEUE 2412 0 - Live 0x0\n')
        lib = self.root / 'opt/lib/nfqws2-asus'
        lib.mkdir(parents=True)
        (lib / 'target.sh').write_text('ASUS_PACKAGE_ARCH=armv7-3.2\n')
        (lib / 'abi.sh').write_text('asus_resolve_package_abi() { :; }\n')
        runtime = self.root / 'opt/libexec/nfqws2-asus/busybox'
        runtime.parent.mkdir(parents=True)
        runtime.write_text('#!/bin/sh\nexit 0\n')
        runtime.chmod(0o700)
        for part in ('platform.sh', 'lifecycle.sh', 'compatibility.sh', 'legacy.sh'):
            self.write_lib(part, (ASUS / part).read_text())
        for cmd in ('iptables', 'ip6tables', 'iptables-restore', 'ip6tables-restore'):
            binary = self.root / cmd
            binary.write_text(r'''#!/bin/sh
echo "$0 $*" >> "$WORK/calls"
case "$0" in
    *-restore) cat >/dev/null; exit "$RESTORE_RC" ;;
esac
if [ "$1" = -w ] && [ "$NO_WAIT" = 1 ]; then
    echo 'iptables v1.4.21: unknown option "-w"' >&2
    exit 2
fi
case "$*" in
    *' -L '*) printf 'Chain\ncolumns\n1 84 all\n1 84 all\n0 0 all\n' ;;
    *' -S nfqa_probe_'*) echo '-A nfqa_probe_fake -j RETURN' ;;
esac
''')
            binary.chmod(0o700)

    def write_lib(self, name, src):
        src = src.replace('/opt/', str(self.root) + '/opt/')
        src = src.replace('/proc/net/netfilter/nfnetlink_queue', str(self.queue))
        src = src.replace('/proc/modules', str(self.modules))
        for path in ('/sys/module/', '/lib/modules/'):
            src = src.replace(path, str(self.root) + path)
        (self.root / name).write_text(src)

    def check(self, action='asus_check', **params):
        script = r'''
        . ./platform.sh
        . ./lifecycle.sh
        . ./compatibility.sh
        . ./legacy.sh
        RUN_DIR=$WORK
        NFQWS_BIN=/bin/true
        NFQUEUE_NUM=300
        IPV6_ENABLED=1
        ASUS_CLIENT_MODE=all
        TCP_PORTS=443
        UDP_PORTS=443
        id() { echo 0; }
        nvram() {
            case "$2" in
                productid) echo RT-AC87U ;; firmver) echo 3.0.0.4 ;;
                buildno) echo 380.70 ;; extendno) echo HGG-FINAL ;;
                sw_mode) echo 1 ;;
            esac
        }
        modprobe() { return 1; }
        uname() { echo 2.6.36.4brcmarm; }
        find() { :; }
        insmod() { echo insmod >> "$WORK/calls"; return 1; }
        sysctl() { [ "$1" = -n ] && echo 1; }
        ip() { :; }
        cru() { echo cron >> "$WORK/calls"; }
        asus_running() { return 1; }
        asus_probe_ping() { :; }
        asus_native_xtables_path() { printf '%s/%s\n' "$WORK" "$1"; }
        '''
        env = dict(os.environ, WORK=str(self.root), PATH=str(self.root) + ':/usr/bin:/bin',
                   NO_WAIT='0', RESTORE_RC='0')
        return subprocess.run(SHELL + ['-c', script + '\n' + action], cwd=self.root,
                              env={**env, **params}, capture_output=True, text=True, timeout=15)

    def test_missing_backend_stops_check_and_start_before_tool_or_scheduler(self):
        for action in ('asus_check', 'asus_start'):
            with self.subTest(action=action):
                result = self.check(action, NO_WAIT='1')
                self.assertNotEqual(result.returncode, 0)
                self.assertIn('nfnetlink_queue', result.stderr)
                self.assertNotIn('passed', result.stdout)
                self.assertFalse(self.calls.exists())
                self.assertFalse((self.root / 'enabled').exists())

    def test_packaged_overlay_keeps_cleanup_but_never_installs_rules_on_failure(self):
        overlay = ASUS.parent / 'experimental/device-profiles/entware_overlay.py'
        patched = runpy.run_path(str(overlay))['patch_entware']({
            'init': (ASUS / 'S51nfqws2').read_text(),
            'lifecycle': (ASUS / 'lifecycle.sh').read_text(),
            'platform': (ASUS / 'platform.sh').read_text(),
        })
        for name in ('lifecycle', 'platform'):
            self.write_lib(name + '.sh', patched[name])
        result = self.check("""
            asus_firewall_stop() { echo cleanup >> "$WORK/calls"; }
            nfqws_lab_entware_stop() { echo profiles >> "$WORK/calls"; }
            asus_start
        """)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('backend unavailable', result.stderr)
        self.assertEqual(self.calls.read_text(), 'cleanup\nprofiles\n')

    def test_builtin_without_proc_or_lsmod_is_not_rejected(self):
        self.builtin.write_text(self.builtin.read_text() + 'kernel/net/netfilter/nfnetlink_queue.ko\n')
        result = self.check()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Cannot verify', result.stderr)
        self.assertNotIn('Kernel preflight passed', result.stdout)

    def test_loaded_module_without_proc_table_is_not_rejected(self):
        self.modules.write_text('nfnetlink_queue 5120 0 - Live 0x0\n')
        self.assertEqual(self.check().returncode, 0)
        self.modules.write_text('')
        (self.root / 'sys/module/nfnetlink_queue').mkdir(parents=True)
        self.assertEqual(self.check().returncode, 0)

    def test_incomplete_or_noncanonical_module_lists_are_inconclusive(self):
        target = self.modules.read_text()
        for loaded in ('', 'broken', target + 'nfnetlink-queue 5120 0 - Live 0x0\n',
                       target + 'nfnetlink_queue 5120 0 - Live 0x0\n'):
            with self.subTest(loaded=loaded):
                self.modules.write_text(loaded)
                result = self.check()
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertIn('Cannot verify', result.stderr)
        self.modules.write_text(target)
        base = self.builtin.read_text()
        for suffix in ('gz', 'xz', 'zst'):
            with self.subTest(suffix=suffix):
                self.builtin.write_text(base + 'kernel/net/netfilter/nfnetlink_queue.ko.' + suffix + '\n')
                result = self.check()
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertIn('Cannot verify', result.stderr)

    def test_missing_inventory_or_proc_read_failure_is_inconclusive(self):
        self.builtin.unlink()
        result = self.check()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Cannot verify', result.stderr)
        self.builtin.write_text('kernel/net/netfilter/nfnetlink.ko\n')
        self.modules.unlink()
        result = self.check()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Cannot verify', result.stderr)
        self.queue.touch()
        self.modules.touch()
        result = self.check('cat() { return 1; }; asus_check')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Cannot verify', result.stderr)

    def test_empty_proc_table_and_working_wait_are_accepted(self):
        self.queue.touch()
        result = self.check('asus_check && asus_save_compatibility')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Queue binding', result.stdout)
        self.assertIn('-w -t mangle -N', self.calls.read_text())
        self.assertEqual((self.root / 'compatibility').read_text(),
                         'entware normal entware normal\n')

    def test_old_iptables_only_tries_wait_on_reads_then_uses_serialized_fallback(self):
        self.queue.touch()
        result = self.check('asus_check && asus_save_compatibility', NO_WAIT='1')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertNotIn('unknown option', result.stderr)
        calls = self.calls.read_text().splitlines()
        waits = [line for line in calls if ' -w ' in line]
        self.assertTrue(waits)
        self.assertTrue(all(line.endswith(' -w -t mangle -S OUTPUT') for line in waits))
        self.assertTrue(any(' -t mangle -N nfqa_probe_' in line for line in calls))
        self.assertTrue((self.root / 'xtables.lock').exists())
        self.assertEqual((self.root / 'compatibility').read_text(),
                         'native-no-w normal native-no-w normal\n')

    def test_old_iptables_still_requires_working_restore(self):
        self.queue.touch()
        result = self.check('asus_check && asus_save_compatibility',
                            NO_WAIT='1', RESTORE_RC='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('Netfilter tools', result.stderr)
        self.assertIn(' -X nfqa_probe_', self.calls.read_text())
        self.assertNotIn('passed', result.stdout)
        self.assertFalse((self.root / 'compatibility').exists())


if __name__ == '__main__':
    unittest.main()
