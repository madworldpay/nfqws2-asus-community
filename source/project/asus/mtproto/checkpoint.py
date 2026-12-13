"""Local ASUS Entware MTProto rollback-state primitives.

The caller authenticates the directory anchors and owns the package mutation
lease. All component mutations must hold this checkpoint's service lease.
"""

from __future__ import annotations

from contextlib import contextmanager
from dataclasses import dataclass
import fcntl
import hashlib
import hmac
import json
import os
import re
import secrets
import stat


RECEIPT = 'rollback.json'
LOCK = 'apply.lock'
MAX_CONFIG = 65536
MAX_RECEIPT = 2048
MAX_SERVICE = 65536
MAX_CODE = 128 * 1024 * 1024
MAX_ENTRIES = 8192
FILE_FLAGS = os.O_CLOEXEC | os.O_NOFOLLOW | os.O_NONBLOCK
HASH = re.compile(r'[a-f0-9]{64}\Z')
SAFE_NAME = re.compile(r'[A-Za-z0-9_.+-]+\Z')


class CheckpointError(RuntimeError):
    pass


def _leaf(name):
    if not isinstance(name, str) or name in ('.', '..') or not SAFE_NAME.fullmatch(name):
        raise CheckpointError('invalid_name')
    return name


def _stamp(s):
    return (s.st_dev, s.st_ino, s.st_mode, s.st_uid, s.st_gid, s.st_nlink,
            s.st_size, s.st_mtime_ns, s.st_ctime_ns)


def _safe(s, owner, directory=False, exact_mode=None):
    expected_type = stat.S_ISDIR if directory else stat.S_ISREG
    mode = stat.S_IMODE(s.st_mode)
    if (not expected_type(s.st_mode) or (s.st_uid, s.st_gid) != owner or mode & 0o7022 or
            (not directory and s.st_nlink != 1) or
            (exact_mode is not None and mode != exact_mode)):
        raise CheckpointError('unsafe_checkpoint_path')
    return s


@contextmanager
def _open_at(anchor, name, owner, *, directory=False, mode=None, optional=False):
    name = _leaf(name)
    flags = os.O_RDONLY | FILE_FLAGS | (os.O_DIRECTORY if directory else 0)
    try:
        expected = os.stat(name, dir_fd=anchor, follow_symlinks=False)
    except FileNotFoundError:
        if not optional:
            raise CheckpointError('missing_checkpoint_path') from None
        yield None, None
        return
    except OSError:
        raise CheckpointError('unsafe_checkpoint_path') from None
    _safe(expected, owner, directory, mode)
    try:
        fd = os.open(name, flags, dir_fd=anchor)
    except OSError:
        raise CheckpointError('unsafe_checkpoint_path') from None
    try:
        before = _safe(os.fstat(fd), owner, directory, mode)
        if _stamp(expected) != _stamp(before):
            raise CheckpointError('checkpoint_path_changed')
        yield fd, before
        named = os.stat(name, dir_fd=anchor, follow_symlinks=False)
        if _stamp(named) != _stamp(before) or _stamp(os.fstat(fd)) != _stamp(before):
            raise CheckpointError('checkpoint_path_changed')
    except OSError:
        raise CheckpointError('checkpoint_io_failed') from None
    finally:
        os.close(fd)


def _unique(pairs):
    value = {}
    for key, part in pairs:
        if key in value:
            raise ValueError('duplicate key')
        value[key] = part
    return value


def _reject_constant(_):
    raise ValueError('invalid constant')


def _object(raw, problem):
    try:
        value = json.loads(raw.decode('utf-8'), object_pairs_hook=_unique, parse_constant=_reject_constant)
        if not isinstance(value, dict):
            raise ValueError('expected JSON object')
        return value
    except (ValueError, RecursionError):
        raise CheckpointError(problem) from None


def _read(fd, expected_size, limit):
    if expected_size > limit:
        raise CheckpointError('checkpoint_size_exceeded')
    result = bytearray()
    while True:
        chunk = os.read(fd, min(65536, expected_size + 1 - len(result)))
        if not chunk:
            break
        result.extend(chunk)
        if len(result) > expected_size:
            raise CheckpointError('checkpoint_path_changed')
    if len(result) != expected_size:
        raise CheckpointError('checkpoint_path_changed')
    return bytes(result)


@dataclass(frozen=True)
class Identity:
    code_sha256: str
    service_sha256: str

    def __post_init__(self):
        if any(not isinstance(value, str) or not HASH.fullmatch(value)
               for value in (self.code_sha256, self.service_sha256)):
            raise CheckpointError('invalid_rollback_identity')

    @classmethod
    def decode(cls, value):
        if not isinstance(value, dict) or set(value) != {'code_sha256', 'service_sha256'}:
            raise CheckpointError('invalid_rollback_identity')
        return cls(**value)


@dataclass(frozen=True)
class Receipt:
    current: Identity
    previous: Identity

    def __post_init__(self):
        if not isinstance(self.current, Identity) or not isinstance(self.previous, Identity) or self.current == self.previous:
            raise CheckpointError('invalid_rollback_receipt')

    @classmethod
    def decode(cls, raw):
        value = _object(raw, 'invalid_rollback_receipt')
        if set(value) != {'schema', 'current', 'previous'} or type(value['schema']) is not int or value['schema'] != 1:
            raise CheckpointError('invalid_rollback_receipt')
        return cls(Identity.decode(value['current']), Identity.decode(value['previous']))

    def encode(self):
        return (json.dumps({'schema': 1, 'current': vars(self.current), 'previous': vars(self.previous)},
                           sort_keys=True, separators=(',', ':')) + '\n').encode('ascii')

    def verify(self, current, previous):
        if self.current != current or self.previous != previous:
            raise CheckpointError('rollback_payload_changed')


class LiveConfig:
    """The active config stays authoritative. This object never formats its bytes."""

    def __init__(self, raw):
        value = _object(raw, 'invalid_live_config')
        port, secret = value.get('port'), value.get('secret')
        if (type(port) is not int or not 1024 <= port <= 65535 or not isinstance(secret, str) or
                re.fullmatch(r'[0-9a-fA-F]{32}', secret) is None):
            raise CheckpointError('invalid_live_config')
        self._raw = raw
        self.port = port
        self.secret = secret

    @classmethod
    def read(cls, runtime_fd, owner=(0, 0)):
        _safe(os.fstat(runtime_fd), owner, directory=True)
        with _open_at(runtime_fd, 'config.json', owner, mode=0o600) as (fd, info):
            return cls(_read(fd, info.st_size, MAX_CONFIG))

    def verify_unchanged(self, current):
        if not isinstance(current, LiveConfig) or not hmac.compare_digest(self._raw, current._raw):
            raise CheckpointError('live_config_changed')


class _CodeHash:
    def __init__(self, owner):
        self.owner = owner
        self.digest = hashlib.sha256(b'nfqws-mtproto-code-v1\0')
        self.remaining = MAX_CODE
        self.entries = 0

    def _record(self, path, mode, kind):
        self.entries += 1
        if self.entries > MAX_ENTRIES:
            raise CheckpointError('checkpoint_size_exceeded')
        self.digest.update(f'{kind}\0{path}\0{mode:04o}\0'.encode('ascii'))

    def file(self, directory_fd, name, relative):
        with _open_at(directory_fd, name, self.owner) as (fd, info):
            self.remaining -= info.st_size
            if self.remaining < 0:
                raise CheckpointError('checkpoint_size_exceeded')
            self._record(relative, stat.S_IMODE(info.st_mode), 'file')
            contents = hashlib.sha256()
            remaining = info.st_size
            while remaining:
                chunk = os.read(fd, min(65536, remaining))
                if not chunk:
                    raise CheckpointError('checkpoint_path_changed')
                contents.update(chunk)
                remaining -= len(chunk)
            if os.read(fd, 1):
                raise CheckpointError('checkpoint_path_changed')
            self.digest.update(contents.digest())

    def directory(self, directory_fd, name, relative, depth=0):
        if depth > 32:
            raise CheckpointError('checkpoint_size_exceeded')
        with _open_at(directory_fd, name, self.owner, directory=True) as (fd, info):
            self._record(relative, stat.S_IMODE(info.st_mode), 'directory')
            with os.scandir(fd) as entries:
                names = []
                for entry in entries:
                    names.append(_leaf(entry.name))
                    if len(names) + self.entries > MAX_ENTRIES:
                        raise CheckpointError('checkpoint_size_exceeded')
            for leaf in sorted(names):
                child = f'{relative}/{leaf}'
                kind = os.stat(leaf, dir_fd=fd, follow_symlinks=False).st_mode
                if stat.S_ISDIR(kind):
                    self.directory(fd, leaf, child, depth + 1)
                else:
                    self.file(fd, leaf, child)


def measure(runtime_fd, service_directory_fd, service_name, owner=(0, 0)):
    """Measure an admitted runtime tree and service. Does not read config.json."""
    _safe(os.fstat(runtime_fd), owner, directory=True)
    _safe(os.fstat(service_directory_fd), owner, directory=True)
    code = _CodeHash(owner)
    code.file(runtime_fd, 'run.py', 'run.py')
    code.directory(runtime_fd, 'app', 'app')
    with _open_at(service_directory_fd, service_name, owner) as (fd, info):
        if not info.st_mode & stat.S_IXUSR:
            raise CheckpointError('unsafe_checkpoint_path')
        contents = _read(fd, info.st_size, MAX_SERVICE)
        service = hashlib.sha256(f'{stat.S_IMODE(info.st_mode):04o}\0'.encode('ascii') + contents).hexdigest()
    return Identity(code.digest.hexdigest(), service)


class Checkpoint:
    """Private dirfd state. The caller must keep the protected anchor open."""

    def __init__(self, directory_fd, owner=(0, 0)):
        self._fd = directory_fd
        self._owner = owner
        self._active_lease = None
        self._verify_anchor()

    def _verify_anchor(self):
        return _safe(os.fstat(self._fd), self._owner, directory=True, exact_mode=0o700)

    def read(self):
        self._verify_anchor()
        with _open_at(self._fd, RECEIPT, self._owner, mode=0o600, optional=True) as (fd, info):
            return None if fd is None else Receipt.decode(_read(fd, info.st_size, MAX_RECEIPT))

    def _same_lock(self, lock_fd):
        self._verify_anchor()
        opened = _safe(os.fstat(lock_fd), self._owner, exact_mode=0o600)
        try:
            named = os.stat(LOCK, dir_fd=self._fd, follow_symlinks=False)
        except OSError:
            raise CheckpointError('checkpoint_lock_changed') from None
        if _stamp(opened) != _stamp(named) or opened.st_size != 0:
            raise CheckpointError('checkpoint_lock_changed')

    @contextmanager
    def locked(self):
        """Create the lock if necessary and hold it across the full caller operation."""
        self._verify_anchor()
        if self._active_lease is not None:
            raise CheckpointError('checkpoint_busy')
        created = False
        try:
            flags = os.O_RDWR | FILE_FLAGS
            try:
                fd = os.open(LOCK, flags | os.O_CREAT | os.O_EXCL, 0o600, dir_fd=self._fd)
                created = True
            except FileExistsError:
                fd = os.open(LOCK, flags, dir_fd=self._fd)
        except OSError:
            raise CheckpointError('unsafe_checkpoint_lock') from None
        try:
            if created:
                os.fchmod(fd, 0o600)
            self._same_lock(fd)
            try:
                fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError:
                raise CheckpointError('checkpoint_busy') from None
            self._same_lock(fd)
            self._active_lease = fd
            yield self
        finally:
            self._active_lease = None
            os.close(fd)

    def publish(self, receipt, *, expected):
        """Commit a verified pre/post receipt or clear precisely the expected receipt."""
        if self._active_lease is None:
            raise CheckpointError('checkpoint_lease_required')
        self._same_lock(self._active_lease)
        if self.read() != expected:
            raise CheckpointError('rollback_receipt_changed')
        if receipt is None:
            if expected is not None:
                os.unlink(RECEIPT, dir_fd=self._fd)
                os.fsync(self._fd)
            return
        if not isinstance(receipt, Receipt):
            raise CheckpointError('invalid_rollback_receipt')
        tmp = '.receipt-' + secrets.token_hex(16)
        fd = os.open(tmp, os.O_WRONLY | FILE_FLAGS | os.O_CREAT | os.O_EXCL, 0o600, dir_fd=self._fd)
        try:
            os.fchmod(fd, 0o600)
            _safe(os.fstat(fd), self._owner, exact_mode=0o600)
            with os.fdopen(fd, 'wb', closefd=False) as handle:
                handle.write(receipt.encode())
                handle.flush()
                os.fsync(fd)
            self._same_lock(self._active_lease)
            os.replace(tmp, RECEIPT, src_dir_fd=self._fd, dst_dir_fd=self._fd)
            os.fsync(self._fd)
        finally:
            os.close(fd)
            try:
                os.unlink(tmp, dir_fd=self._fd)
            except FileNotFoundError:
                pass
