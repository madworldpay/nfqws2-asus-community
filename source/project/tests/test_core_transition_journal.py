"""Verify the recovery record before any service or package integration."""

import json
import os
from pathlib import Path
import stat
import subprocess
import sys
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_TEST_BINARY', 'php')
JOURNAL = ROOT / 'asus/core-component/core-transition-journal.php'
SCRIPT = r'''
require $argv[1];
try {
    $journal = new AsusCoreTransitionJournal($argv[2], (int)$argv[3]);
    $record = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    switch ($argv[4]) {
        case 'read': break;
        case 'begin': $journal->begin($record); break;
        case 'clear': $journal->clear($record); break;
        case 'replace-root':
            rename($argv[2], $argv[2].'.original');
            mkdir($argv[2], 0700);
            $journal->begin($record);
            break;
    }
    echo json_encode(['record' => $journal->read()], JSON_THROW_ON_ERROR);
} catch (RuntimeException $error) {
    echo json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR);
}
'''


def fixture():
    return {
        'schema': 1,
        'boot': 'efd9834d-6a36-4723-b6bb-67308e9381a5',
        'queue': 300,
        'config_sha256': 'a' * 64,
        'selection': {'generation': 0, 'active': None, 'previous': None},
        'target': 'b' * 64,
    }


class CoreTransitionJournalTests(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name) / 'core'
        self.root.mkdir(mode=0o700)
        self.record = self.root / 'transition.json'

    def call(self, operation, record=None, root=None, owner=None):
        result = subprocess.run(
            [PHP, '-n', '-r', SCRIPT, str(JOURNAL), str(root or self.root),
             str(os.getuid() if owner is None else owner), operation],
            input=json.dumps(record), text=True, capture_output=True, timeout=5,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, '')
        return json.loads(result.stdout)

    def test_roundtrip_requires_fresh_begin_and_exact_clear(self):
        record = fixture()
        self.assertEqual(self.call('read'), {'record': None})
        self.assertEqual(self.call('begin', record), {'record': record})
        self.assertEqual(stat.S_IMODE(self.record.stat().st_mode), 0o600)
        self.assertEqual(self.record.stat().st_nlink, 1)
        self.assertEqual(list(self.root.iterdir()), [self.record])
        before = self.record.read_bytes()
        stale = record | {'queue': 301}
        self.assertEqual(self.call('begin', stale), {'error': 'core_transition_pending'})
        self.assertEqual(self.call('clear', stale), {'error': 'stale_core_transition'})
        self.assertEqual(self.record.read_bytes(), before)
        self.assertEqual(self.call('read'), {'record': record})
        reordered = dict(reversed(list(record.items())))
        self.assertEqual(self.call('clear', reordered), {'record': None})
        self.assertEqual(list(self.root.iterdir()), [])
        self.assertEqual(self.call('clear', record), {'error': 'stale_core_transition'})

    def test_factory_target_requires_an_active_alternate(self):
        record = fixture() | {'target': None}
        self.assertEqual(self.call('begin', record), {'error': 'invalid_core_transition'})
        record['selection'] = {'generation': 2, 'active': 'c' * 64, 'previous': 'b' * 64}
        self.assertEqual(self.call('begin', record), {'record': record})
        self.assertEqual(self.call('clear', record), {'record': None})

    def test_invalid_records_never_publish(self):
        base = fixture()
        zero = base['selection']
        changes = (
            {'schema': True}, {'boot': 'not-a-uuid'}, {'surplus': None},
            {'queue': 0}, {'queue': 65536}, {'queue': '300'},
            {'config_sha256': 'A' * 64}, {'target': 'short'},
            {'selection': zero | {'surplus': None}},
            {'selection': zero | {'generation': -1}},
            {'selection': zero | {'generation': 1}},
            {'selection': zero | {'generation': sys.maxsize - 2, 'active': 'c' * 64}},
            {'selection': zero | {'active': 'c' * 64}},
            {'selection': zero | {'previous': 'c' * 64}},
            {'selection': zero | {'generation': 1, 'active': 'b' * 64}},
            {'selection': {'generation': 2, 'active': 'c' * 64, 'previous': 'c' * 64}},
        )
        for change in changes:
            with self.subTest(change=change):
                self.assertEqual(self.call('begin', base | change), {'error': 'invalid_core_transition'})
                self.assertEqual(list(self.root.iterdir()), [])
        valid = base | {
            'queue': 65535,
            'selection': {'generation': sys.maxsize - 3, 'active': None, 'previous': 'c' * 64},
        }
        self.assertEqual(self.call('begin', valid), {'record': valid})

    def test_malformed_files_and_permissions_fail_closed(self):
        unsafe = {'error': 'unsafe_core_path'}
        self.record.write_bytes(b'{')
        self.record.chmod(0o600)
        self.assertEqual(self.call('read'), {'error': 'invalid_core_transition'})
        self.assertEqual(self.call('begin', fixture()), {'error': 'invalid_core_transition'})
        self.assertEqual(self.record.read_bytes(), b'{')
        self.record.chmod(0o640)
        self.assertEqual(self.call('read'), unsafe)
        self.record.chmod(0o600)
        self.record.write_bytes(b' ' * 1025)
        self.assertEqual(self.call('read'), unsafe)
        self.root.chmod(0o755)
        self.assertEqual(self.call('read'), unsafe)
        self.root.chmod(0o700)
        self.assertEqual(self.call('read', owner=os.getuid() + 1), unsafe)

    def test_links_and_directory_replacement_are_rejected(self):
        unsafe = {'error': 'unsafe_core_path'}
        other = self.root.parent / 'other'
        other.write_text('leave intact')
        other.chmod(0o600)
        self.record.symlink_to(other)
        self.assertEqual(self.call('read'), unsafe)
        self.assertEqual(self.call('clear', fixture()), unsafe)
        self.record.unlink()
        os.link(other, self.record)
        self.assertEqual(self.call('read'), unsafe)
        self.record.unlink()
        self.assertEqual(other.read_text(), 'leave intact')

        alias = self.root.parent / 'alias'
        alias.symlink_to(self.root.parent, target_is_directory=True)
        self.assertEqual(self.call('read', root=alias / 'core'), unsafe)
        self.assertEqual(self.call('replace-root', fixture()), unsafe)
        self.assertFalse(self.record.exists())


if __name__ == '__main__':
    unittest.main()
