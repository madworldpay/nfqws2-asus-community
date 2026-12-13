"""Use real inherited descriptors and Linux lock records on private files."""

import fcntl
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time
import unittest


ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_TEST_BINARY', 'php')
MODULE = ROOT / 'asus/core-component/core-service-lease.php'
DESCRIPTOR_CHECK = '''
require $argv[1];
$check = new ReflectionMethod(AsusCoreServiceLease::class, 'descriptorLocked');
echo json_encode([
    $check->invoke(null, 8, lstat($argv[2]), 'READ'),
    $check->invoke(null, 9, lstat($argv[3]), 'WRITE'),
]);
'''


class CoreServiceLeaseTests(unittest.TestCase):
    def setUp(self):
        scratch = tempfile.TemporaryDirectory()
        self.addCleanup(scratch.cleanup)
        self.root = Path(scratch.name)
        self.apply = self.root / 'apply.lock'
        self.control = self.root / 'control.lock'
        self.other = self.root / 'other.lock'
        for path in (self.apply, self.control, self.other):
            path.touch(mode=0o600)

    def test_inheritance_requires_correct_mode_inode_and_open_description(self):
        def proof(setup, apply=None):
            command = (
                'set -eu\n'
                'exec 8>>"$1" 9>>"$2"\n' + setup +
                '\nexec "$3" -n -r "$4" "$5" "$6" "$2"'
            )
            result = subprocess.run(
                ['bash', '-c', command, 'fixture', str(self.apply), str(self.control), PHP,
                 DESCRIPTOR_CHECK, str(MODULE), str(apply or self.apply)],
                capture_output=True, text=True, timeout=5, check=True,
            )
            self.assertEqual(result.stderr, '')
            return json.loads(result.stdout)

        self.assertEqual(proof('flock -sn 8; flock -xn 9'), [True, True])
        self.assertEqual(proof('flock -xn 8; flock -sn 9'), [False, False])
        self.assertEqual(proof('flock -sn 8; exec 9>&-'), [True, False])
        self.assertEqual(proof('flock -sn 8; flock -xn 9', apply=self.other), [False, True])
        self.assertEqual(proof('flock -sn 8; exec 6>>"$2"; flock -xn 6'), [True, False])

    def test_opkg_detects_writers_and_waiters_on_only_the_named_inode(self):
        code = '''
        require $argv[1];
        $check = new ReflectionMethod(AsusCoreServiceLease::class, 'opkgWriter');
        echo json_encode($check->invoke(null, lstat($argv[2])));
        '''

        def busy(path):
            result = subprocess.run(
                [PHP, '-n', '-r', code, str(MODULE), str(path)],
                capture_output=True, text=True, timeout=5, check=True,
            )
            self.assertEqual(result.stderr, '')
            return json.loads(result.stdout)

        with self.apply.open('r+') as descriptor:
            fcntl.lockf(descriptor, fcntl.LOCK_EX | fcntl.LOCK_NB)
            self.assertTrue(busy(self.apply))
            self.assertFalse(busy(self.other))
            fcntl.lockf(descriptor, fcntl.LOCK_SH | fcntl.LOCK_NB)
            self.assertFalse(busy(self.apply))

            wait = 'import fcntl,sys; f=open(sys.argv[1],"r+"); fcntl.lockf(f,fcntl.LOCK_EX)'
            with subprocess.Popen([sys.executable, '-c', wait, str(self.apply)]) as waiter:
                try:
                    deadline = time.monotonic() + 2
                    while time.monotonic() < deadline:
                        if busy(self.apply):
                            break
                        time.sleep(0.01)
                    else:
                        self.fail('waiting POSIX write lock was not detected')
                finally:
                    waiter.terminate()
        self.assertFalse(busy(self.apply))

    def test_selector_uses_the_verified_service_lease_only_when_supplied(self):
        code = '''
        require $argv[1].'/webui/web/public/share-read.php';
        require $argv[1].'/asus/core-component/core-selection.php';
        function outcome(callable $fn): string {
            try { return $fn(); } catch (RuntimeException $error) { return $error->getMessage(); }
        }
        $access = new ReflectionMethod(AsusCoreSelection::class, 'withLease');
        $token = str_repeat('a',64);
        $events = [];
        $callback = function() use (&$events): void { $events[] = 'lease'; };
        $work = function() use (&$events): string { $events[] = 'work'; return 'done'; };
        $select = new AsusCoreSelection(null, $argv[2], '', $token, $token, $callback);
        $readOnly = new AsusCoreSelection(null, $argv[2], '', $token, $token);
        $reject = new AsusCoreSelection(null, $argv[2], '', $token, $token,
            function(): void { throw new RuntimeException('core_service_lease_required'); });
        echo json_encode([
            outcome(fn() => $access->invoke($select, $work)),
            outcome(fn() => $access->invoke($readOnly, $work)),
            outcome(fn() => $access->invoke($reject, $work)),
            outcome(fn() => $select->candidateExecutable('wrong')),
            $events,
        ]);
        '''
        result = subprocess.run(
            [PHP, '-n', '-r', code, str(ROOT), str(self.root)],
            capture_output=True, text=True, timeout=5, check=True,
        )
        self.assertEqual(result.stderr, '')
        self.assertEqual(json.loads(result.stdout), [
            'done', 'core_selection_read_only', 'core_service_lease_required',
            'invalid_core_input', ['lease', 'work'],
        ])


if __name__ == '__main__':
    unittest.main()
