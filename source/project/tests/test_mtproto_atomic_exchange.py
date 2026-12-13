"""Exercise the atomic update primitive without a router or network."""
import errno
from pathlib import Path
import sys
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, call, mock_open, patch


sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'asus/mtproto'))
import transition


def elf_header(elf_class, machine, eabi=0):
    raw = bytearray(40)
    raw[:7] = b'\x7fELF' + bytes((elf_class, 1, 1))
    raw[18:20] = machine.to_bytes(2, 'little')
    raw[39] = eabi
    return bytes(raw)


class AtomicExchangeTests(unittest.TestCase):
    def test_missing_libc_wrapper_uses_the_python_executable_abi(self):
        for header, number in ((elf_header(2, 183), 276), (elf_header(1, 40, 5), 382)):
            with self.subTest(number=number):
                syscall = Mock(return_value=0)
                with patch('builtins.open', mock_open(read_data=header)) as exe, \
                        patch.object(transition.ctypes, 'CDLL', return_value=SimpleNamespace(syscall=syscall)), \
                        patch.object(transition.os, 'fsync') as fsync:
                    transition._exchange(12, 'active', 14, 'candidate')
                exe.assert_called_once_with('/proc/self/exe', 'rb')
                syscall.assert_called_once()
                actual_number, *arguments = syscall.call_args.args
                self.assertEqual(actual_number, number)
                self.assertEqual([arg.value for arg in arguments], [12, b'active', 14, b'candidate', 2])
                self.assertEqual(fsync.call_args_list, [call(12), call(14)])

    def test_missing_libc_wrapper_rejects_unknown_executable_abis(self):
        for header in (elf_header(2, 62), elf_header(1, 40), b'not ELF'):
            with self.subTest(header=header):
                syscall = Mock()
                with patch('builtins.open', mock_open(read_data=header)), \
                        patch.object(transition.ctypes, 'CDLL', return_value=SimpleNamespace(syscall=syscall)), \
                        patch.object(transition.os, 'fsync') as fsync:
                    with self.assertRaisesRegex(transition.TransitionError, '^atomic_exchange_unavailable$'):
                        transition._exchange(12, 'active', 14, 'candidate')
                syscall.assert_not_called()
                fsync.assert_not_called()

    def test_syscall_failure_does_not_fsync_or_retry(self):
        for error, code in ((errno.ENOSYS, 'atomic_exchange_unavailable'), (errno.EINVAL, 'atomic_exchange_failed')):
            with self.subTest(error=error):
                syscall = Mock(return_value=-1)
                with patch('builtins.open', mock_open(read_data=elf_header(2, 183))), \
                        patch.object(transition.ctypes, 'CDLL', return_value=SimpleNamespace(syscall=syscall)), \
                        patch.object(transition.ctypes, 'get_errno', return_value=error), \
                        patch.object(transition.os, 'fsync') as fsync:
                    with self.assertRaisesRegex(transition.TransitionError, '^' + code + '$'):
                        transition._exchange(12, 'active', 14, 'candidate')
                syscall.assert_called_once()
                fsync.assert_not_called()

    def test_present_libc_wrapper_keeps_its_existing_failure_path(self):
        renameat2, syscall = Mock(return_value=-1), Mock()
        with patch.object(transition.ctypes, 'CDLL', return_value=SimpleNamespace(renameat2=renameat2, syscall=syscall)), \
                patch.object(transition.os, 'fsync') as fsync:
            with self.assertRaisesRegex(transition.TransitionError, '^atomic_exchange_failed$'):
                transition._exchange(12, 'active', 14, 'candidate')
        renameat2.assert_called_once_with(12, b'active', 14, b'candidate', 2)
        syscall.assert_not_called()
        fsync.assert_not_called()
