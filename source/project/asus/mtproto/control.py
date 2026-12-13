#!/opt/bin/python3
"""Root-only entry point for the packaged ASUS Entware MTProto controller."""

import errno
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import signal
import stat
import subprocess
import sys
import time
import uuid

from checkpoint import LiveConfig
from readiness import ProcReadiness, ReadinessError, Runner
from transition import Transition, validate_staged_source


MODULE = Path('/opt/lib/nfqws2-asus/mtproto')
PYTHON = Path('/opt/bin/python3')
RUNTIME = Path('/opt/share/nfqws-mtproto')
SERVICE = Path('/opt/etc/init.d/S98nfqws-mtproto')
PIDFILE = Path('/opt/var/run/nfqws-mtproto.pid')
RUNNER_SHA = '75454eeed81b138cea9648d69170823c5a17e4cfd0e25b51504ac0a6ea2751b9'
SERVICE_SHA = '85649350bdda9fbce2e55c9619b4bd36589626d2076042a86455ef25a499c634'
REQUIRES_RECOVERY = {'recovery_required', 'component_recovery_required', 'component_recovery_assets_changed'}


class ControlError(RuntimeError):
    pass


def fingerprint(info):
    return (info.st_dev, info.st_ino, info.st_mode, info.st_uid, info.st_gid,
            info.st_nlink, info.st_size, info.st_mtime_ns, info.st_ctime_ns)


def protected_path(path, root, *, directory, mode=None):
    paths = [path]
    while paths[-1] != root:
        parent = paths[-1].parent
        if parent == paths[-1]:
            raise ControlError('not_managed')
        paths.append(parent)
    for leaf in reversed(paths):
        info = leaf.lstat()
        expected = stat.S_ISDIR if leaf != path or directory else stat.S_ISREG
        if (not expected(info.st_mode) or info.st_uid != 0 or info.st_gid != 0 or
                info.st_mode & 0o022 or (leaf == path and not directory and info.st_nlink != 1)):
            raise ControlError('not_managed')
    if mode is not None and stat.S_IMODE(info.st_mode) != mode:
        raise ControlError('not_managed')
    return info


def protected_file(path, root, *, mode=None, limit):
    named = protected_path(path, root, directory=False, mode=mode)
    if named.st_size > limit:
        raise ControlError('not_managed')
    with path.open('rb') as handle:
        held = os.fstat(handle.fileno())
        raw = handle.read(limit + 1)
        if (fingerprint(held) != fingerprint(named) or len(raw) != named.st_size or
                fingerprint(os.fstat(handle.fileno())) != fingerprint(held)):
            raise ControlError('not_managed')
    return raw


def entware():
    alias = Path('/opt')
    root = alias.resolve(strict=True)
    if root == Path('/') or root == Path('/tmp'):
        raise ControlError('not_managed')
    named = protected_path(root, root, directory=True)
    # Only admit a root-owned Entware tree on an actual writable Linux mount.
    # This includes the normal /opt alias on ASUS, without trusting /tmp.
    filesystem = None
    with Path('/proc/self/mountinfo').open('r', encoding='utf-8') as mounts:
        for line in mounts:
            ahead, divider, tail = line.strip().partition(' - ')
            left, right = ahead.split(), tail.split()
            if not divider or len(left) < 6 or len(right) < 3:
                raise ControlError('not_managed')
            mount = Path(re.sub(r'\\([0-7]{3})', lambda match: chr(int(match.group(1), 8)), left[4]))
            if mount in (root, *root.parents) and (filesystem is None or len(mount.parts) >= len(filesystem[0].parts)):
                filesystem = mount, left[2], right[0], left[5].split(',')
    if (filesystem is None or filesystem[1] != f'{os.major(named.st_dev)}:{os.minor(named.st_dev)}' or
            filesystem[2] not in {'ext2', 'ext3', 'ext4', 'btrfs', 'f2fs', 'xfs', 'ubifs', 'jffs2'} or
            'rw' not in filesystem[3]):
        raise ControlError('update_unsupported')
    fd = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    if fingerprint(os.fstat(fd)) != fingerprint(named) or fingerprint(alias.stat()) != fingerprint(named):
        os.close(fd)
        raise ControlError('not_managed')
    return root, fd


class Service:
    def __init__(self, base, runtime, service):
        self.base, self.runtime, self.service = base, runtime, service
        self.pidfile = base / PIDFILE.relative_to('/opt')
        uid = pwd.getpwnam('nobody').pw_uid
        program = PYTHON.resolve(strict=True)
        protected_path(program, base, directory=False)
        self.python_fd = os.open(program, os.O_RDONLY | os.O_NOFOLLOW)
        try:
            self.script_fd = os.open(runtime / 'run.py', os.O_RDONLY | os.O_NOFOLLOW)
        except Exception:
            os.close(self.python_fd)
            raise
        self.reader = ProcReadiness()
        self.runner = Runner(str(PYTHON), str(RUNTIME / 'run.py'), self.python_fd, self.script_fd, uid)

    def close(self):
        os.close(self.script_fd)
        os.close(self.python_fd)

    def config(self):
        fd = os.open(self.runtime, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            config = LiveConfig.read(fd)
            return config.port, config.secret
        finally:
            os.close(fd)

    def process(self):
        try:
            raw = protected_file(self.pidfile, self.base, limit=24)
        except FileNotFoundError:
            return None
        pid = raw.strip()
        if not re.fullmatch(rb'[1-9][0-9]{0,9}', pid):
            raise ControlError('service_unavailable')
        try:
            return self.reader.capture(int(pid), self.runner)
        except ReadinessError as error:
            if str(error) == 'process_not_running':
                return None
            raise

    def is_running(self):
        if self.process() is not None:
            return True
        self.reader.assert_idle(self.config()[0])
        return False

    def start(self):
        self.is_running()
        if hashlib.sha256(protected_file(self.service, self.base, mode=0o755, limit=8192)).hexdigest() != SERVICE_SHA:
            raise ControlError('not_managed')
        result = subprocess.run([str(self.service), 'start'], stdin=subprocess.DEVNULL,
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=9)
        if result.returncode:
            raise ControlError('service_unavailable')

    def stop(self):
        old = self.process()
        port, _ = self.config()
        if old is None:
            self.reader.assert_idle(port)
            return
        if self.reader.capture(old.pid, self.runner) != old:
            raise ControlError('service_unavailable')
        try:
            os.kill(old.pid, signal.SIGTERM)
        except ProcessLookupError:
            pass
        self.reader.wait_stopped(old, port, 10)
        # The trusted S98 can replace its own stale PID file on next start.
        # Do not delete a record of any process we did not stop.

    def verify_ready(self):
        port, secret = self.config()
        deadline = time.monotonic() + 6
        while True:
            try:
                process = self.process()
                if process is not None:
                    self.reader.assert_listening(process, port)
                    break
            except ReadinessError:
                pass
            if time.monotonic() >= deadline:
                raise ControlError('service_unavailable')
            time.sleep(0.1)

        def nonce_probe():
            env = dict(os.environ, NFQWS_MT_PROBE_ROOT=str(RUNTIME), NFQWS_MT_PROBE_SECRET=secret)
            env.pop('PROXY_SECRET', None)
            probe = subprocess.run([str(PYTHON), '-B', str(MODULE / 'probe.py'), '127.0.0.1', str(port), '15'],
                                   env=env, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                                   stderr=subprocess.DEVNULL, timeout=17)
            return probe.returncode == 0

        self.reader.verify_ready(process, port, nonce_probe)


def stage_app(source, base, state):
    path = Path(source)
    if (path.parent.parent != RUNTIME.parent or path.name != 'app' or
            not re.fullmatch(r'nfqws-mtproto\.new\.[A-Za-z0-9]{6}', path.parent.name)):
        raise ControlError('not_managed')
    physical = base / path.relative_to('/opt')
    protected_path(physical, base, directory=True)
    slot = state / ('app-' + uuid.uuid4().hex)
    parent = os.open(physical.parent, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    storage = os.open(state, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        expected = validate_staged_source(parent)
        shutil.copytree(physical, slot, symlinks=True)
        if validate_staged_source(storage, slot.name) != expected or validate_staged_source(parent) != expected:
            raise ControlError('service_unavailable')
    except Exception:
        if slot.exists():
            shutil.rmtree(slot)
        raise
    finally:
        os.close(parent)
        os.close(storage)
    return slot


def main(args):
    if (os.geteuid() != 0 or not args or args[0] not in ('status', 'recover', 'update', 'rollback') or
            len(args) != (2 if args[0] in ('update', 'rollback') else 1)):
        raise ControlError('not_managed')
    action = args[0]
    base, anchor = entware()
    service = None
    try:
        runtime = base / RUNTIME.relative_to('/opt')
        unit = base / SERVICE.relative_to('/opt')
        state = base / 'var/lib/nfqws2-asus/mtproto-native'
        if (hashlib.sha256(protected_file(runtime / 'run.py', base, mode=0o644, limit=8192)).hexdigest() != RUNNER_SHA or
                hashlib.sha256(protected_file(unit, base, mode=0o755, limit=8192)).hexdigest() != SERVICE_SHA):
            raise ControlError('not_managed')
        config_fd = os.open(runtime, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            LiveConfig.read(config_fd)
        finally:
            os.close(config_fd)
        if action == 'status' and not state.exists() and not state.is_symlink():
            print(json.dumps({'managed': True, 'rollback_id': None, 'recovery_pending': False}))
            return 0
        protected_path(state.parent, base, directory=True)
        state.mkdir(mode=0o700, exist_ok=True)
        protected_path(state, base, directory=True, mode=0o700)
        service = Service(base, runtime, unit)
        control = Transition(runtime, unit, state, service, anchor=(anchor, base),
                             trusted_runner=RUNNER_SHA, trusted_service=SERVICE_SHA)
        if action == 'status':
            print(json.dumps({'managed': True, **control.status()}))
        elif action == 'recover':
            return 27 if control.recover() else 0
        elif action == 'rollback':
            control.rollback(args[1])
        else:
            if not control.update(stage_app(args[1], base, state)):
                return 20
        return 0
    finally:
        if service is not None:
            service.close()
        os.close(anchor)


if __name__ == '__main__':
    os.umask(0o077)
    try:
        code = main(sys.argv[1:])
    except (RuntimeError, ValueError, OSError, subprocess.SubprocessError, KeyError) as error:
        reason = str(error)
        if sys.argv[1:2] == ['status']:
            needs_recovery = reason in REQUIRES_RECOVERY
            print(json.dumps({'managed': needs_recovery, 'rollback_id': None, 'recovery_pending': needs_recovery}))
            code = 0
        elif isinstance(error, OSError) and error.errno in (errno.ENOENT, errno.ELOOP):
            code = 21
        elif reason in REQUIRES_RECOVERY:
            code = 23
        else:
            code = {'not_managed': 21, 'unknown_runner_or_service': 21,
                    'rollback_unavailable': 22, 'stale_rollback_receipt': 22, 'rollback_payload_changed': 22,
                    'update_unsupported': 25, 'atomic_exchange_unavailable': 25,
                    'atomic_exchange_requires_same_filesystem': 25,
                    'busy': 26, 'checkpoint_busy': 26}.get(reason, 24)
    raise SystemExit(code)
