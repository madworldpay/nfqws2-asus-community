"""Fixture-backed checks for the privileged core queue preflight."""
import json
from pathlib import Path
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, ROOT


MODULE = ROOT/'asus/core-component/core-queue-proof.php'
HEADER = 'sk Eth Pid Groups Rmem Wmem Dump Locks Drops Inode\n'


class AsusCoreQueueProofTests(unittest.TestCase):
    def setUp(self):
        work = tempfile.TemporaryDirectory()
        self.addCleanup(work.cleanup)
        self.root = Path(work.name)
        self.proc = self.root/'proc'
        self.queues = self.proc/'net/netfilter/nfnetlink_queue'
        self.queues.parent.mkdir(parents=True)
        self.netlink = self.proc/'net/netlink'
        self.engine = self.root/'nfqws2'
        self.engine.write_bytes(b'engine')
        self.entware = self.root/'opt'
        self.entware.symlink_to(self.root)
        self.process = self.proc/'42'
        self.fd = self.process/'fd'
        self.fd.mkdir(parents=True)
        (self.process/'exe').symlink_to(self.engine)
        self.set_start('977')
        self.set_socket('9001')

    def set_start(self, ticks, state='S'):
        fields = ' '.join(['0']*18+[ticks, '0'])
        (self.process/'stat').write_text(f'42 (nfqws2 worker (ASUS)) {state} {fields}\n')

    def set_socket(self, inode, port='955', queue=300):
        self.queues.write_text(f'{queue} {port} 0 2 65535 0 0 0 1\n')
        self.netlink.write_text(HEADER+f'00000000 12 {port} 00000000 0 0 deadbeef 2 0 {inode}\n')
        leaf = self.fd/'5'
        leaf.unlink(missing_ok=True)
        leaf.symlink_to(f'socket:[{inode}]')

    def call(self, queue=300, pid=42, engine=None, module=MODULE):
        code = '''require $argv[1];$proof=new AsusCoreQueueProof($argv[2]);
          $queue=(int)$argv[3];echo json_encode([$proof->queueFree($queue),$proof->owns($queue,(int)$argv[4],$argv[5])]);'''
        result = subprocess.run(
            [PHP, '-n', '-r', code, str(module), str(self.proc), str(queue), str(pid),
             str(engine or self.entware/'nfqws2')],
            capture_output=True, text=True, timeout=5,
        )
        self.assertEqual(result.returncode, 0, result.stdout+result.stderr)
        self.assertEqual(result.stderr, '')
        return json.loads(result.stdout)

    def test_exact_peer_is_independent_of_pid_and_supports_kernel_word_sizes(self):
        for port in ['955', '4294967295', '-2147483648']:
            with self.subTest(port=port):
                self.set_socket('18446744073709551615', port)
                self.assertEqual(self.call(), [False, True])
        (self.fd/'6').symlink_to('socket:[18446744073709551615]')
        self.assertEqual(self.call(), [False, True])

    def test_free_requires_valid_tables_and_allows_neighbouring_queues(self):
        self.assertEqual(self.call(queue=0), [True, False])
        self.assertEqual(self.call(queue=65535), [True, False])
        self.assertEqual(self.call(queue=-1), [False, False])
        self.assertEqual(self.call(queue=65536), [False, False])
        self.queues.write_text('')
        self.assertEqual(self.call(), [True, False])
        self.netlink.unlink()
        self.assertEqual(self.call(), [False, False])
        self.netlink.write_text(HEADER)
        self.queues.unlink()
        self.assertEqual(self.call(), [False, False])

    def test_malformed_or_ambiguous_evidence_is_not_free_or_owned(self):
        for row in ['1 4 broken 2 65535 0 0 0 1\n', '1 -0 0 2 65535 0 0 0 1\n',
                    '1 4294967296 0 2 65535 0 0 0 1\n', '001 9 0 2 65535 0 0 0 1\n',
                    '1 9 0 2 65535 0 0 0 1', 'x'*65537, 'x\0\n']:
            with self.subTest(row=row[:40]):
                self.queues.write_text(row)
                self.assertEqual(self.call(), [False, False])
        self.set_socket('9001')
        self.netlink.write_text(self.netlink.read_text()+'00000000 0 355 00000000 0 0 0 2 0 9001\n')
        self.assertEqual(self.call(), [False, False])
        self.set_socket('9001')
        self.netlink.write_text(self.netlink.read_text()+'00000000 12 955 00000000 0 0 0 2 0 9002\n')
        self.assertEqual(self.call(), [False, False])
        self.netlink.write_text(HEADER+'00000000 0 955 00000000 0 0 0 2 0 9001\n')
        self.assertEqual(self.call(), [False, False])
        self.queues.write_text('')
        self.netlink.write_text(HEADER+'00000000 0 955 00000000 no 0 0 2 0 9001\n')
        self.assertEqual(self.call(), [False, False])

    def test_wrong_executable_zombie_and_missing_descriptor_fail_closed(self):
        other = self.root/'other'
        other.touch()
        self.assertEqual(self.call(engine=other), [False, False])
        self.set_start('977', 'Z')
        self.assertEqual(self.call(), [False, False])
        self.set_start('977')
        (self.fd/'5').unlink()
        (self.fd/'5').symlink_to('socket:[9002]')
        self.assertEqual(self.call(), [False, False])

    def test_invalid_executable_path_returns_false(self):
        code = '''require $argv[1];$proof=new AsusCoreQueueProof($argv[2]);
          echo json_encode($proof->owns(300,42,$argv[3].chr(0)));'''
        result = subprocess.run(
            [PHP, '-n', '-r', code, str(MODULE), str(self.proc), str(self.engine)],
            capture_output=True, text=True, timeout=5,
        )
        self.assertEqual((result.returncode, result.stdout, result.stderr), (0, 'false', ''))

    def test_reloads_socket_and_process_evidence_after_descriptor_walk(self):
        marker = '            $fd = $this->socketDescriptor($pid, $target);'
        source = MODULE.read_text()
        self.assertEqual(source.count(marker), 1)
        instrumented = self.root/'instrumented.php'
        for path, replacement in [
            (self.queues, '300 999 0 2 65535 0 0 0 1\n'),
            (self.netlink, HEADER+'00000000 12 955 00000000 0 0 0 2 0 9002\n'),
            (self.process/'stat', '42 (reused) S '+'0 '*18+'978 0\n'),
        ]:
            with self.subTest(path=path):
                self.set_socket('9001')
                self.set_start('977')
                statement = '\n            file_put_contents('+json.dumps(str(path))+','+json.dumps(replacement)+');'
                instrumented.write_text(source.replace(marker, marker+statement))
                self.assertEqual(self.call(module=instrumented), [False, False])

    def test_descriptor_count_is_bounded(self):
        for fd in range(10, 1034):
            (self.fd/str(fd)).symlink_to('/dev/null')
        self.assertEqual(self.call(), [False, False])
