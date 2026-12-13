"""Atomic, app-only update and rollback of a managed ASUS Entware MTProto proxy."""

from __future__ import annotations

from contextlib import ExitStack, contextmanager
import ctypes
import errno
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import stat

from checkpoint import (
    Checkpoint, CheckpointError, FILE_FLAGS, HASH, Identity, LiveConfig,
    _CodeHash, _object, _open_at, _read, _safe, _stamp,
)


STATE = 'transition.json'
APP = 'app'
SLOT = re.compile(r'app-[a-f0-9]{32}\Z')
RECEIPT_ID = re.compile(r'[a-f0-9]{32}\Z')
STATE_LIMIT = 8192
RENAME_EXCHANGE = 2


class TransitionError(RuntimeError):
    pass


def _absolute(value):
    path = Path(value)
    if not path.is_absolute() or path.anchor != '/' or '..' in path.parts:
        raise TransitionError('invalid_component_path')
    return path


def _identity(value):
    return vars(value)


def _decode(raw):
    value = _object(raw, 'invalid_transition_state')
    if set(value) != {'schema', 'receipt', 'pending'} or type(value['schema']) is not int or value['schema'] != 1:
        raise TransitionError('invalid_transition_state')
    receipt, pending = value['receipt'], value['pending']
    if receipt is not None:
        if (not isinstance(receipt, dict) or set(receipt) != {'id', 'slot', 'current', 'previous'} or
                not isinstance(receipt['id'], str) or not RECEIPT_ID.fullmatch(receipt['id'])):
            raise TransitionError('invalid_rollback_receipt')
        _validate_pair(receipt, 'current', 'previous')
    if pending is not None:
        if (not isinstance(pending, dict) or set(pending) != {'slot', 'original', 'target', 'running'} or
                type(pending['running']) is not bool):
            raise TransitionError('invalid_transition_state')
        _validate_pair(pending, 'original', 'target')
        if receipt is not None and (pending['original'] != receipt['current'] or
                (pending['slot'] == receipt['slot'] and pending['target'] != receipt['previous'])):
            raise TransitionError('invalid_transition_state')
    return value


def _validate_pair(value, first, second):
    if (not isinstance(value['slot'], str) or not SLOT.fullmatch(value['slot']) or
            Identity.decode(value[first]) == Identity.decode(value[second])):
        raise TransitionError('invalid_transition_state')


def _renameat2_number():
    # The executable ABI matters when 32-bit Entware runs on a 64-bit kernel.
    try:
        with open('/proc/self/exe', 'rb') as binary:
            header = binary.read(40)
    except OSError:
        raise TransitionError('atomic_exchange_unavailable') from None
    if len(header) == 40 and header[:4] == b'\x7fELF':
        machine = int.from_bytes(header[18:20], 'little')
        if header[4:7] == b'\x02\x01\x01' and machine == 183:
            return 276  # AArch64 uses the Linux asm-generic table.
        if header[4:7] == b'\x01\x01\x01' and machine == 40 and header[39] == 5:
            return 382  # 32-bit ARM EABI5.
    raise TransitionError('atomic_exchange_unavailable')


def _exchange(first_fd, first_name, second_fd, second_name):
    libc = ctypes.CDLL(None, use_errno=True)
    rename = getattr(libc, 'renameat2', None)
    first, second = os.fsencode(first_name), os.fsencode(second_name)
    if rename is None:
        # Entware's glibc 2.27 has syscall() but no renameat2() wrapper.
        syscall = getattr(libc, 'syscall', None)
        if syscall is None:
            raise TransitionError('atomic_exchange_unavailable')
        syscall.argtypes = [ctypes.c_long]
        syscall.restype = ctypes.c_long
        result = syscall(_renameat2_number(), ctypes.c_int(first_fd), ctypes.c_char_p(first),
                         ctypes.c_int(second_fd), ctypes.c_char_p(second), ctypes.c_uint(RENAME_EXCHANGE))
        if result == -1 and ctypes.get_errno() == errno.ENOSYS:
            raise TransitionError('atomic_exchange_unavailable')
    else:
        rename.argtypes = [ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_char_p, ctypes.c_uint]
        rename.restype = ctypes.c_int
        result = rename(first_fd, first, second_fd, second, RENAME_EXCHANGE)
    if result != 0:
        raise TransitionError('atomic_exchange_failed')
    os.fsync(first_fd)
    if first_fd != second_fd:
        os.fsync(second_fd)


def _mount_id(fd):
    with open(f'/proc/self/fdinfo/{fd}', 'rb') as handle:
        value = handle.read(4097)
    match = re.findall(rb'^mnt_id:[ \t]+([0-9]+)$', value, re.MULTILINE)
    if len(value) > 4096 or len(match) != 1:
        raise TransitionError('component_mount_unverified')
    return match[0]


class _AppHash(_CodeHash):
    def file(self, directory_fd, name, relative):
        if name == 'config.json':
            raise TransitionError('config_in_component_payload')
        with _open_at(directory_fd, name, self.owner) as (child, _):
            if _mount_id(directory_fd) != _mount_id(child):
                raise TransitionError('component_payload_crosses_mount')
            super().file(directory_fd, name, relative)

    def directory(self, directory_fd, name, relative, depth=0):
        if name == 'config.json':
            raise TransitionError('config_in_component_payload')
        with _open_at(directory_fd, name, self.owner, directory=True) as (child, _):
            if _mount_id(directory_fd) != _mount_id(child):
                raise TransitionError('component_payload_crosses_mount')
            super().directory(directory_fd, name, relative, depth)


def _hash_app(code, parent, app, owner):
    with _open_at(parent, app, owner, directory=True, mode=0o755) as (fd, _):
        with _open_at(fd, 'proxy', owner, directory=True) as (proxy, _):
            with _open_at(proxy, 'tg_ws_proxy.py', owner):
                pass
        code.directory(parent, app, APP)


def validate_staged_source(parent_fd, app=APP, owner=(0, 0)):
    """Validate the source code tree under an admitted directory before any copy."""
    _safe(os.fstat(parent_fd), owner, directory=True)
    code = _AppHash(owner)
    _hash_app(code, parent_fd, app, owner)
    return code.digest.hexdigest()


class Transition:
    """The caller holds the package lease and passes an admitted, no-network-testable lifecycle.

    is_running() returns bool or raises on ambiguity. start() starts using the
    stable app path. stop() only stops a proved process and waits for port release.
    verify_ready() authenticates the loopback response from the proved new owner.
    """

    def __init__(self, runtime: Path, service: Path, state: Path, lifecycle, owner=(0, 0), *,
                 trusted_runner: str, trusted_service: str, anchor=None):
        self.runtime, self.service, self.state = map(_absolute, (runtime, service, state))
        if (self.runtime == self.state or self.runtime in self.state.parents or self.state in self.runtime.parents or
                not isinstance(trusted_runner, str) or not HASH.fullmatch(trusted_runner) or
                not isinstance(trusted_service, str) or not HASH.fullmatch(trusted_service)):
            raise TransitionError('invalid_component_paths_or_trust')
        self.lifecycle = lifecycle
        self.owner = owner
        self.trusted_runner = trusted_runner
        self.trusted_service = trusted_service
        self.anchor = (anchor[0], _absolute(anchor[1])) if anchor is not None else None

    @contextmanager
    def _walk(self, path):
        with ExitStack() as stack:
            if self.anchor is None:
                fd = os.open('/', os.O_RDONLY | os.O_DIRECTORY | FILE_FLAGS)
                base = Path('/')
            else:
                fd, base = self.anchor
                fd = os.dup(fd)
            stack.callback(os.close, fd)
            if self.anchor is not None:
                self._directory(fd)
                named = os.stat(base, follow_symlinks=False)
                if _stamp(os.fstat(fd)) != _stamp(named):
                    raise TransitionError('component_anchor_changed')
            if path != base and base not in path.parents:
                raise TransitionError('invalid_component_path')
            for leaf in path.relative_to(base).parts:
                try:
                    fd = os.open(leaf, os.O_RDONLY | os.O_DIRECTORY | FILE_FLAGS, dir_fd=fd)
                except OSError:
                    raise TransitionError('unsafe_component_path') from None
                stack.callback(os.close, fd)
                self._directory(fd)
            yield fd

    def _directory(self, fd):
        info = os.fstat(fd)
        if (not stat.S_ISDIR(info.st_mode) or info.st_uid not in (0, self.owner[0]) or
                info.st_mode & 0o7022):
            raise TransitionError('unsafe_component_path')

    @contextmanager
    def _paths(self):
        with self._walk(self.runtime) as runtime, self._walk(self.service.parent) as service, self._walk(self.state) as state:
            _safe(os.fstat(runtime), self.owner, directory=True)
            _safe(os.fstat(service), self.owner, directory=True)
            _safe(os.fstat(state), self.owner, directory=True, exact_mode=0o700)
            self._verify_static(runtime, service)
            yield runtime, service, state

    def _verify_static(self, runtime, service):
        with _open_at(runtime, 'run.py', self.owner, mode=0o644) as (fd, info):
            run = _read(fd, info.st_size, 65536)
        with _open_at(service, self.service.name, self.owner, mode=0o755) as (fd, info):
            unit = _read(fd, info.st_size, 65536)
        if hashlib.sha256(run).hexdigest() != self.trusted_runner or hashlib.sha256(unit).hexdigest() != self.trusted_service:
            raise TransitionError('unknown_runner_or_service')
        return hashlib.sha256(b'0755\0' + unit).hexdigest()

    def _measure(self, runtime, service, parent, app):
        service_hash = self._verify_static(runtime, service)
        code = _AppHash(self.owner)
        code.file(runtime, 'run.py', 'run.py')
        _hash_app(code, parent, app, self.owner)
        return _identity(Identity(code.digest.hexdigest(), service_hash))

    def _config(self, runtime):
        config = LiveConfig.read(runtime, self.owner)
        return config, _stamp(os.stat('config.json', dir_fd=runtime, follow_symlinks=False))

    def _same_config(self, runtime, baseline):
        current, stamp = self._config(runtime)
        baseline[0].verify_unchanged(current)
        if baseline[1] != stamp:
            raise TransitionError('live_config_changed')

    def _read_state(self, state):
        with _open_at(state, STATE, self.owner, mode=0o600, optional=True) as (fd, info):
            if fd is None:
                return {'schema': 1, 'receipt': None, 'pending': None}
            return _decode(_read(fd, info.st_size, STATE_LIMIT))

    def _write(self, state, old, updated):
        if self._read_state(state) != old:
            raise TransitionError('transition_state_changed')
        raw = (json.dumps(updated, sort_keys=True, separators=(',', ':')) + '\n').encode('ascii')
        _decode(raw)
        name = '.write-' + secrets.token_hex(16)
        fd = os.open(name, os.O_WRONLY | FILE_FLAGS | os.O_CREAT | os.O_EXCL, 0o600, dir_fd=state)
        try:
            os.fchmod(fd, 0o600)
            with os.fdopen(fd, 'wb', closefd=False) as handle:
                handle.write(raw)
                handle.flush()
                os.fsync(fd)
            os.replace(name, STATE, src_dir_fd=state, dst_dir_fd=state)
            os.fsync(state)
        finally:
            os.close(fd)
            try:
                os.unlink(name, dir_fd=state)
            except FileNotFoundError:
                pass

    def _fsync_code(self, parent, name, depth=0):
        if depth > 32:
            raise TransitionError('unsafe_component_payload')
        # _measure has bounded the code tree and confirmed owner and link types.
        with _open_at(parent, name, self.owner, directory=True) as (fd, _):
            with os.scandir(fd) as entries:
                for entry in entries:
                    if entry.name == 'config.json':
                        raise TransitionError('config_in_component_payload')
                    if entry.is_dir(follow_symlinks=False):
                        self._fsync_code(fd, entry.name, depth + 1)
                    else:
                        with _open_at(fd, entry.name, self.owner) as (leaf, _):
                            os.fsync(leaf)
            os.fsync(fd)

    def _qualify_exchange(self, runtime, state, slot):
        with _open_at(runtime, APP, self.owner, directory=True) as (active_fd, active):
            with _open_at(state, slot, self.owner, directory=True) as (stage_fd, staged):
                devices = {os.fstat(runtime).st_dev, os.fstat(state).st_dev, active.st_dev, staged.st_dev}
                mounts = {_mount_id(fd) for fd in (runtime, state, active_fd, stage_fd)}
        if len(devices) != 1 or len(mounts) != 1:
            raise TransitionError('atomic_exchange_requires_same_filesystem')
        first, second = '.exchange-' + secrets.token_hex(16), '.exchange-' + secrets.token_hex(16)
        os.mkdir(first, 0o700, dir_fd=runtime)
        try:
            os.mkdir(second, 0o700, dir_fd=state)
            try:
                _exchange(runtime, first, state, second)
            finally:
                os.rmdir(second, dir_fd=state)
        finally:
            os.rmdir(first, dir_fd=runtime)

    def _running(self):
        running = self.lifecycle.is_running()
        if type(running) is not bool:
            raise TransitionError('service_state_unverified')
        return running

    def _stable(self, runtime, service, state, snapshot):
        if snapshot['pending'] is not None:
            raise TransitionError('component_recovery_required')
        active = self._measure(runtime, service, runtime, APP)
        receipt = snapshot['receipt']
        self._previous(runtime, service, state, receipt)
        if receipt is not None and receipt['current'] != active:
            raise TransitionError('rollback_payload_changed')
        return active

    def _previous(self, runtime, service, state, receipt):
        if receipt is not None and self._measure(runtime, service, state, receipt['slot']) != receipt['previous']:
            raise TransitionError('rollback_payload_changed')

    def _layout(self, runtime, service, state, slot):
        return self._measure(runtime, service, runtime, APP), self._measure(runtime, service, state, slot)

    def _discard(self, runtime, service, state, slot, known):
        if not SLOT.fullmatch(slot) or not shutil.rmtree.avoids_symlink_attacks:
            return
        try:
            snapshot = self._read_state(state)
            if snapshot['pending'] is not None or (snapshot['receipt'] and snapshot['receipt']['slot'] == slot):
                return
            if self._measure(runtime, service, state, slot) != known:
                return
            # Retire only this authenticated, unreferenced slot in the held state directory.
            trash = '.retired-' + secrets.token_hex(16)
            os.rename(slot, trash, src_dir_fd=state, dst_dir_fd=state)
            os.fsync(state)
            shutil.rmtree(f'/proc/self/fd/{state}/{trash}')
            os.fsync(state)
        except (CheckpointError, TransitionError, OSError):
            # A committed receipt must not be reported as failed on cleanup alone.
            return

    def status(self):
        with self._paths() as (runtime, service, state):
            snapshot = self._read_state(state)
            if snapshot['pending'] is not None:
                return {'rollback_id': None, 'recovery_pending': True}
            self._stable(runtime, service, state, snapshot)
            return {'rollback_id': snapshot['receipt']['id'] if snapshot['receipt'] else None, 'recovery_pending': False}

    def update(self, staged_app: Path, *, expected_code=None):
        staged_app = _absolute(staged_app)
        if staged_app.parent != self.state or not SLOT.fullmatch(staged_app.name):
            raise TransitionError('invalid_staged_component_path')
        with self._paths() as (runtime, service, state), Checkpoint(state, self.owner).locked():
            prior = self._read_state(state)
            active = self._stable(runtime, service, state, prior)
            slot = staged_app.name
            if prior['receipt'] is not None and prior['receipt']['slot'] == slot:
                raise TransitionError('staged_component_is_rollback')
            target = self._measure(runtime, service, state, slot)
            if expected_code is not None and target['code_sha256'] != expected_code:
                raise TransitionError('staged_component_changed')
            if active == target:
                self._discard(runtime, service, state, slot, target)
                return False
            self._trial(runtime, service, state, prior, slot, active, target)
            return True

    def rollback(self, receipt_id: str):
        with self._paths() as (runtime, service, state), Checkpoint(state, self.owner).locked():
            prior = self._read_state(state)
            active = self._stable(runtime, service, state, prior)
            receipt = prior['receipt']
            if receipt is None or receipt['id'] != receipt_id:
                raise TransitionError('stale_rollback_receipt')
            self._trial(runtime, service, state, prior, receipt['slot'], active, receipt['previous'], rollback=True)

    def _trial(self, runtime, service, state, prior, slot, active, target, rollback=False):
        config = self._config(runtime)
        self._qualify_exchange(runtime, state, slot)
        self._fsync_code(runtime, APP)
        self._fsync_code(state, slot)
        if self._layout(runtime, service, state, slot) != (active, target):
            raise TransitionError('staged_component_changed')
        os.fsync(runtime)
        os.fsync(state)
        running = self._running()
        if running:
            self.lifecycle.verify_ready()
        self._same_config(runtime, config)
        journal = {'slot': slot, 'original': active, 'target': target, 'running': running}
        pending = {**prior, 'pending': journal}
        self._write(state, prior, pending)
        try:
            if running:
                self.lifecycle.stop()
            if self._running():
                raise TransitionError('service_not_stopped')
            self._same_config(runtime, config)
            if self._layout(runtime, service, state, slot) != (active, target):
                raise TransitionError('staged_component_changed')
            _exchange(runtime, APP, state, slot)
            if self._layout(runtime, service, state, slot) != (target, active):
                raise TransitionError('staged_component_changed')
            self.lifecycle.start()
            self.lifecycle.verify_ready()
            if not running:
                self.lifecycle.stop()
            if self._running() != running:
                raise TransitionError('service_state_unverified')
            self._same_config(runtime, config)
            if self._layout(runtime, service, state, slot) != (target, active):
                raise TransitionError('staged_component_changed')
        except Exception:
            self._restore(runtime, service, state, pending, config)
            raise TransitionError('component_trial_failed_rolled_back') from None
        receipt = None if rollback else {'id': secrets.token_hex(16), 'slot': slot, 'current': target, 'previous': active}
        # Once the atomic commit starts a sync error may leave either state on disk.
        # An authorized next action inspects it instead of undoing a visible commit.
        self._write(state, pending, {'schema': 1, 'receipt': receipt, 'pending': None})
        retired = prior['receipt']
        if rollback:
            self._discard(runtime, service, state, slot, active)
        elif retired is not None:
            self._discard(runtime, service, state, retired['slot'], retired['previous'])

    def recover(self):
        with self._paths() as (runtime, service, state), Checkpoint(state, self.owner).locked():
            pending = self._read_state(state)
            if pending['pending'] is None:
                self._stable(runtime, service, state, pending)
                return False
            self._restore(runtime, service, state, pending, self._config(runtime))
            return True

    def _restore(self, runtime, service, state, snapshot, config):
        if self._read_state(state) != snapshot:
            raise TransitionError('transition_state_changed')
        pending = snapshot['pending']
        slot = pending['slot']
        original, candidate = pending['original'], pending['target']
        active, staged = self._layout(runtime, service, state, slot)
        if (active, staged) == (candidate, original):
            if self._running():
                self.lifecycle.stop()
            if self._running():
                raise TransitionError('service_not_stopped')
            _exchange(runtime, APP, state, slot)
        elif (active, staged) != (original, candidate):
            raise TransitionError('component_recovery_assets_changed')
        desired = pending['running']
        if self._running() != desired:
            if desired:
                self.lifecycle.start()
            else:
                self.lifecycle.stop()
        if desired:
            self.lifecycle.verify_ready()
        if self._running() != desired:
            raise TransitionError('service_state_unverified')
        self._same_config(runtime, config)
        if self._measure(runtime, service, runtime, APP) != original:
            raise TransitionError('component_recovery_assets_changed')
        self._previous(runtime, service, state, snapshot['receipt'])
        os.fsync(runtime)
        os.fsync(state)
        self._write(state, snapshot, {**snapshot, 'pending': None})
        self._discard(runtime, service, state, slot, candidate)
