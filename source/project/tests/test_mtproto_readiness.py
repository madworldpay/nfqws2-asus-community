"""Check MTProto process and listener proof for both ASUS procfs layouts."""

import gzip
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'asus' / 'mtproto'))
from readiness import MAX_KERNEL_CONFIG, ProcReadiness, ReadinessError, Runner


class ReadinessTests(unittest.TestCase):
    PID = 234
    UID = 1001
    PORT = 18443
    TCP_HEADER = '  sl  local_address rem_address st\n'

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.proc = self.root / 'proc'
        self.task = self.proc / str(self.PID)
        for directory in (
            self.task / 'ns', self.task / 'net', self.task / 'fd',
            self.proc / 'self/ns', self.proc / 'self/net', self.proc / 'net',
            self.proc / 'sys/kernel/random',
        ):
            directory.mkdir(parents=True)
        for name in ('python', 'run.py'):
            (self.root / name).touch()
        interpreter = self.root / 'python'
        script = self.root / 'run.py'
        interpreter_fd = os.open(interpreter, os.O_RDONLY)
        script_fd = os.open(script, os.O_RDONLY)
        self.addCleanup(os.close, interpreter_fd)
        self.addCleanup(os.close, script_fd)
        self.runner = Runner(str(interpreter), str(script), interpreter_fd, script_fd, self.UID)
        (self.task / 'exe').symlink_to(interpreter)
        (self.task / 'cmdline').write_bytes(b'\0'.join((os.fsencode(interpreter), os.fsencode(script), b'')))
        (self.task / 'status').write_text('Uid:\t' + '\t'.join([str(self.UID)] * 4) + '\n')
        (self.task / 'stat').write_text(f'{self.PID} (proxy) S ' + '0 ' * 18 + '999\n')
        (self.proc / 'sys/kernel/random/boot_id').write_text('11111111-2222-3333-4444-555555555555\n')
        (self.task / 'fd/7').symlink_to('socket:[1234]')
        self.table = self.proc / 'net/tcp'
        self.table.write_text(self.TCP_HEADER + (
            f'  0: 0100007F:{self.PORT:04X} 00000000:0000 0A 00000000:00000000 '
            '00:00000000 00000000 1001 0 1234\n'
        ))
        for path in (self.proc / 'self/net/tcp', self.task / 'net/tcp'):
            os.link(self.table, path)
        self.reader = ProcReadiness(self.proc)
        self.config = self.proc / 'config.gz'
        self.kernel_config(b'# CONFIG_NAMESPACES is not set\n')

    def kernel_config(self, value):
        self.config.write_bytes(gzip.compress(value))

    def capture(self):
        return self.reader.capture(self.PID, self.runner)

    def test_entware_without_kernel_config_requires_matching_procfs_entries(self):
        self.config.unlink()
        self.table.unlink()
        (self.proc / 'net').rmdir()
        (self.proc / 'net').symlink_to('self/net')
        (self.proc / '1/net').mkdir(parents=True)
        init_table = self.proc / '1/net/tcp'
        os.link(self.table, init_table)
        mounts = self.proc / 'self/mountinfo'
        proc_mount = '1 0 0:4 / /proc ro,nodev - proc proc ro\n'
        mounts.write_text(proc_mount)
        process = self.capture()
        self.reader.verify_ready(process, self.PORT, lambda: True)
        for value in ('', proc_mount.replace(' - proc ', ' - tmpfs '),
                      proc_mount + '2 1 0:5 / /proc/net rw - tmpfs tmpfs rw\n'):
            with self.subTest(mount=value):
                mounts.write_text(value)
                with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
                    self.capture()
        mounts.write_text(proc_mount)
        init_table.unlink()
        init_table.write_bytes(self.table.read_bytes())
        with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
            self.capture()
        init_table.unlink()
        os.link(self.table, init_table)
        target = self.task / 'net/tcp'
        target.unlink()
        target.write_bytes(self.table.read_bytes())
        with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
            self.capture()

    def test_explicit_single_namespace_proves_socket_before_and_after_probe(self):
        table6 = self.proc / 'net/tcp6'
        table6.write_text(self.TCP_HEADER)
        for path in (self.proc / 'self/net/tcp6', self.task / 'net/tcp6'):
            os.link(table6, path)
        process = self.capture()
        self.reader.verify_ready(process, self.PORT, lambda: True)
        with self.assertRaisesRegex(ReadinessError, 'readiness_probe_failed'):
            self.reader.verify_ready(process, self.PORT, lambda: False)
        (self.task / 'stat').unlink()
        self.table.write_text(self.TCP_HEADER)
        self.reader.wait_stopped(process, self.PORT, 0.1)

    def test_explicit_disabled_net_ns_needs_only_ipv4_if_ipv6_is_unavailable(self):
        self.kernel_config(b'CONFIG_NAMESPACES=y\n# CONFIG_NET_NS is not set\n')
        self.reader.assert_listening(self.capture(), self.PORT)

    def test_requires_an_unambiguous_kernel_config(self):
        for config in (
            b'# CONFIG_NET_NSH is not set\n',
            b'CONFIG_NAMESPACES=y\nCONFIG_NET_NS=y\n',
            b'# CONFIG_NAMESPACES is not set\nCONFIG_NET_NS=y\n',
            b'# CONFIG_NET_NS is not set\nCONFIG_NET_NS=y\n',
            b'# CONFIG_NAMESPACES is not set\n' + b'X' * MAX_KERNEL_CONFIG,
        ):
            with self.subTest(config=config[:80]):
                self.kernel_config(config)
                with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
                    self.capture()
        self.config.write_bytes(b'not a gzip file')
        with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
            self.capture()
        self.config.unlink()
        with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
            self.capture()

    def test_a_foreign_table_with_identical_contents_is_rejected(self):
        child_table = self.task / 'net/tcp'
        child_table.unlink()
        child_table.write_bytes(self.table.read_bytes())
        with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
            self.capture()
        child_table.unlink()
        with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
            self.capture()

    def test_mixed_namespace_evidence_and_dangling_links_are_rejected(self):
        link = self.task / 'ns/net'
        link.symlink_to(self.root / 'missing-namespace')
        with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
            self.capture()
        (self.root / 'missing-namespace').touch()
        with self.assertRaisesRegex(ReadinessError, 'runner_unverified'):
            self.capture()

    def test_permission_error_does_not_trigger_the_config_fallback(self):
        original_stat = Path.stat

        def denied(path, *args, **kwargs):
            if path == self.proc / 'self/ns/net':
                raise PermissionError
            return original_stat(path, *args, **kwargs)

        with patch.object(Path, 'stat', denied):
            with self.assertRaisesRegex(ReadinessError, 'listener_namespace_unverified'):
                self.capture()

    def test_namespace_handles_remain_authoritative_when_available(self):
        entry = self.root / 'network-namespace'
        entry.touch()
        for link in (self.proc / 'self/ns/net', self.task / 'ns/net'):
            link.symlink_to(entry)
        self.config.unlink()
        self.reader.assert_listening(self.capture(), self.PORT)
        (self.task / 'ns/net').unlink()
        different = self.root / 'different-network-namespace'
        different.touch()
        (self.task / 'ns/net').symlink_to(different)
        with self.assertRaisesRegex(ReadinessError, 'runner_unverified'):
            self.capture()

    def test_single_namespace_still_requires_matching_process_and_socket(self):
        process_status = self.task / 'status'
        process_status.write_text('Uid:\t1001\t1002\t1001\t1001\n')
        with self.assertRaisesRegex(ReadinessError, 'runner_unverified'):
            self.capture()
        process_status.write_text('Uid:\t1001\t1001\t1001\t1001\n')
        socket = self.task / 'fd/7'
        socket.unlink()
        socket.symlink_to('socket:[4321]')
        with self.assertRaisesRegex(ReadinessError, 'listener_owner_unverified'):
            self.reader.assert_listening(self.capture(), self.PORT)


if __name__ == '__main__':
    unittest.main()
