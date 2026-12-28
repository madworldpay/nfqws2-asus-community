"""Read-only process and listener proof for an ASUS Entware MTProto transition."""

from __future__ import annotations

from dataclasses import dataclass
import gzip
import io
import math
import os
from pathlib import Path
import re
import stat
import time
import zlib


BOOT_ID = re.compile(rb'[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\n?\Z')
DECIMAL = re.compile(rb'(?:0|[1-9][0-9]{0,19})\Z')
SOCKET = re.compile(r'socket:\[([1-9][0-9]{0,19})\]\Z')
TCP_ENDPOINT = re.compile(rb'([0-9a-fA-F]+):([0-9a-fA-F]{4})\Z')
MAX_TCP_TABLE = 8 * 1024 * 1024
MAX_KERNEL_CONFIG = 1024 * 1024
NETWORK_CONFIG_OPTIONS = re.compile(
    rb'^(?:# (CONFIG_NAMESPACES|CONFIG_NET_NS) is not set|(CONFIG_NAMESPACES|CONFIG_NET_NS)=(\S+))$',
    re.MULTILINE,
)


class ReadinessError(RuntimeError):
    pass


def _inode(s):
    return s.st_dev, s.st_ino


def _file_stamp(s):
    return (*_inode(s), s.st_mode, s.st_uid, s.st_gid, s.st_nlink, s.st_size, s.st_mtime_ns, s.st_ctime_ns)


@dataclass(frozen=True)
class Runner:
    """The caller admits the named files under a protected Entware anchor."""
    interpreter: str
    script: str
    interpreter_fd: int
    script_fd: int
    uid: int

    def __post_init__(self):
        if (any(not isinstance(path, str) or not path.startswith('/') or '\0' in path
                for path in (self.interpreter, self.script)) or
                type(self.uid) is not int or self.uid < 0):
            raise ReadinessError('invalid_runner_identity')

    def proof(self):
        try:
            entries = (os.fstat(self.interpreter_fd), os.fstat(self.script_fd))
            named = (os.stat(self.interpreter), os.lstat(self.script))
        except OSError:
            raise ReadinessError('runner_unverified') from None
        if (any(not stat.S_ISREG(s.st_mode) for s in (*entries, *named)) or
                tuple(map(_file_stamp, entries)) != tuple(map(_file_stamp, named))):
            raise ReadinessError('runner_unverified')
        return tuple(map(_file_stamp, entries))


@dataclass(frozen=True)
class ProcessIdentity:
    pid: int
    boot: bytes
    start_ticks: bytes
    runner: Runner
    files: tuple
    namespace: tuple


class ProcReadiness:
    def __init__(self, proc=Path('/proc')):
        self._proc = Path(proc)

    def _read(self, name, limit, missing=False):
        try:
            with (self._proc / name).open('rb') as handle:
                value = handle.read(limit + 1)
        except FileNotFoundError:
            if missing:
                return None
            raise ReadinessError('proc_unverified') from None
        except OSError:
            raise ReadinessError('proc_unverified') from None
        if len(value) > limit:
            raise ReadinessError('proc_unverified')
        return value

    def _boot(self):
        value = self._read('sys/kernel/random/boot_id', 37)
        if not BOOT_ID.fullmatch(value):
            raise ReadinessError('proc_unverified')
        return value.rstrip(b'\n')

    def _start_ticks(self, pid):
        value = self._read(f'{pid}/stat', 4096, missing=True)
        if value is None:
            return None
        split = value.rfind(b') ')
        if split < 0 or not value.startswith(f'{pid} ('.encode('ascii')):
            raise ReadinessError('proc_unverified')
        fields = value[split + 2:].split()
        if len(fields) < 20 or not DECIMAL.fullmatch(fields[19]) or len(fields[0]) != 1:
            raise ReadinessError('proc_unverified')
        return None if fields[0] in (b'Z', b'X', b'x') else fields[19]

    def _single_network_namespace(self):
        compressed = self._read('config.gz', MAX_KERNEL_CONFIG // 4)
        with gzip.GzipFile(fileobj=io.BytesIO(compressed)) as handle:
            config = handle.read(MAX_KERNEL_CONFIG + 1)
        if len(config) > MAX_KERNEL_CONFIG:
            return False
        options = {}
        for disabled, enabled, value in NETWORK_CONFIG_OPTIONS.findall(config):
            name = disabled or enabled
            if name in options:
                return False
            options[name] = b'n' if disabled else value
        return options.get(b'CONFIG_NET_NS') == b'n' or (
            options.get(b'CONFIG_NAMESPACES') == b'n' and b'CONFIG_NET_NS' not in options
        )

    def _network_tables(self, directory):
        identities = []
        for table in ('tcp', 'tcp6'):
            try:
                entry = (self._proc / directory / table).lstat()
            except FileNotFoundError:
                if table == 'tcp':
                    raise
                identities.append(None)
                continue
            if not stat.S_ISREG(entry.st_mode):
                raise ReadinessError('listener_namespace_unverified')
            identities.append(_inode(entry))
        return tuple(identities)

    def _shared_proc_tables(self, process):
        # Netcraze may omit both ns/net and the embedded kernel config.
        # Compare actual procfs entries, never the text of the TCP tables.
        if os.readlink(self._proc / 'net') != 'self/net':
            return False
        mounts = self._read('self/mountinfo', 1024 * 1024).splitlines()
        proc_mounts = []
        for line in mounts:
            fields, separator, fs = line.partition(b' - ')
            parts = fields.split()
            if not separator or len(parts) < 6:
                return False
            if parts[4] == b'/proc' or parts[4].startswith(b'/proc/'):
                proc_mounts.append((parts[3], parts[4], fs.split()[:1]))
        if proc_mounts != [(b'/', b'/proc', [b'proc'])]:
            return False
        tables = self._network_tables('net')
        return all(self._network_tables(directory) == tables
                   for directory in ('self/net', '1/net', f'{process}/net'))

    def _network_namespace(self, process):
        link = self._proc / f'{process}/ns/net'
        try:
            try:
                return ('netns', *_inode(link.stat()))
            except FileNotFoundError:
                try:
                    link.lstat()
                except FileNotFoundError:
                    pass
                else:
                    raise ReadinessError('listener_namespace_unverified')
            # Firmware without network namespaces omits ns/net. Linux looks up
            # each PID's TCP tables under its task's net->proc_net.
            try:
                (self._proc / 'config.gz').lstat()
            except FileNotFoundError:
                if self._shared_proc_tables(process):
                    return ('shared-proc-net', *self._network_tables('net'))
            else:
                if not self._single_network_namespace():
                    raise ReadinessError('listener_namespace_unverified')
                tables = self._network_tables(f'{process}/net')
                if tables == self._network_tables('net'):
                    return ('proc-net', *tables)
        except (OSError, EOFError, zlib.error, ReadinessError):
            pass
        raise ReadinessError('listener_namespace_unverified')

    def _owned(self, pid, runner):
        files = runner.proof()
        try:
            actual = _inode((self._proc / f'{pid}/exe').stat())
        except OSError:
            raise ReadinessError('runner_unverified') from None
        namespace = self._network_namespace('self')
        target_namespace = self._network_namespace(pid)
        command = self._read(f'{pid}/cmdline', 4096)
        expected = b'\0'.join((os.fsencode(runner.interpreter), os.fsencode(runner.script), b''))
        status = self._read(f'{pid}/status', 16384)
        uid_rows = [line.split()[1:] for line in status.splitlines() if line.startswith(b'Uid:')]
        if (actual != files[0][:2] or namespace != target_namespace or command != expected or
                uid_rows != [[str(runner.uid).encode('ascii')] * 4] or runner.proof() != files):
            raise ReadinessError('runner_unverified')
        return files, namespace

    def capture(self, pid, runner):
        if type(pid) is not int or not 1 < pid <= 2147483647:
            raise ReadinessError('invalid_process_id')
        boot, start = self._boot(), self._start_ticks(pid)
        if start is None:
            raise ReadinessError('process_not_running')
        files, namespace = self._owned(pid, runner)
        if self._boot() != boot or self._start_ticks(pid) != start:
            raise ReadinessError('process_identity_changed')
        return ProcessIdentity(pid, boot, start, runner, files, namespace)

    def _current(self, process):
        if self.capture(process.pid, process.runner) != process:
            raise ReadinessError('process_identity_changed')

    def _listeners(self, port):
        result = set()
        for table, address_length in (('tcp', 8), ('tcp6', 32)):
            raw = self._read('net/' + table, MAX_TCP_TABLE, missing=table == 'tcp6')
            if raw is None:
                continue
            lines = raw.splitlines()
            if not lines or not re.match(rb'\s*sl\s+local_address\s+rem(?:ote)?_address\s+st(?:\s|$)', lines[0]):
                raise ReadinessError('listener_table_unverified')
            for line in lines[1:]:
                fields = line.split()
                if len(fields) < 10 or not re.fullmatch(rb'[0-9A-F]{2}', fields[3]):
                    raise ReadinessError('listener_table_unverified')
                if fields[3] != b'0A':
                    continue
                endpoint = TCP_ENDPOINT.fullmatch(fields[1])
                if (endpoint is None or len(endpoint[1]) != address_length or
                        not DECIMAL.fullmatch(fields[9]) or fields[9] == b'0'):
                    raise ReadinessError('listener_table_unverified')
                if int(endpoint[2], 16) == port:
                    result.add((table, endpoint[1], fields[9].decode('ascii')))
        return result

    def _sockets(self, pid):
        sockets = set()
        try:
            with os.scandir(self._proc / str(pid) / 'fd') as entries:
                for index, entry in enumerate(entries):
                    if index >= 4096:
                        raise ReadinessError('listener_owner_unverified')
                    try:
                        target = os.readlink(entry.path)
                    except FileNotFoundError:
                        continue
                    match = SOCKET.fullmatch(target)
                    if match:
                        sockets.add(match[1])
        except OSError:
            raise ReadinessError('listener_owner_unverified') from None
        return sockets

    @staticmethod
    def _port(port):
        if type(port) is not int or not 1 <= port <= 65535:
            raise ReadinessError('invalid_listener_port')

    def _owned_listeners(self, process, port):
        self._current(process)
        found = self._listeners(port)
        if not found or not {item[2] for item in found}.issubset(self._sockets(process.pid)):
            raise ReadinessError('listener_owner_unverified')
        if self._listeners(port) != found:
            raise ReadinessError('listener_identity_changed')
        self._current(process)
        return found

    def assert_idle(self, port):
        self._port(port)
        if self._listeners(port):
            raise ReadinessError('listener_owner_unverified')

    def assert_listening(self, process, port):
        self._port(port)
        self._owned_listeners(process, port)

    def verify_ready(self, process, port, probe):
        """Run the caller's bounded probe between two exact listening-socket proofs."""
        self._port(port)
        before = self._owned_listeners(process, port)
        try:
            ready = probe()
        except Exception:
            ready = False
        after = self._owned_listeners(process, port)
        if after != before:
            raise ReadinessError('listener_identity_changed')
        if ready is not True:
            raise ReadinessError('readiness_probe_failed')

    def wait_stopped(self, old, port, timeout, poll=0.1):
        """Wait for the captured process and port to disappear. Never signal a PID."""
        self._port(port)
        if (type(timeout) not in (int, float) or not math.isfinite(timeout) or not 0 < timeout <= 60 or
                type(poll) not in (int, float) or not math.isfinite(poll) or not 0 < poll <= 1):
            raise ReadinessError('invalid_stop_deadline')
        deadline = time.monotonic() + timeout
        while True:
            if self._boot() != old.boot:
                raise ReadinessError('process_boot_changed')
            if self._network_namespace('self') != old.namespace:
                raise ReadinessError('listener_namespace_unverified')
            if (self._start_ticks(old.pid) != old.start_ticks and not self._listeners(port) and
                    self._start_ticks(old.pid) != old.start_ticks and not self._listeners(port) and
                    self._boot() == old.boot and self._network_namespace('self') == old.namespace):
                return
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                raise ReadinessError('old_listener_or_process_still_present')
            time.sleep(min(poll, remaining))
