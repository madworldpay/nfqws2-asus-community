"""Operator-only immutable release publisher. Signing key never enters the feed."""
import argparse
import base64
import fcntl
import gzip
import hashlib
import io
import json
import os
from pathlib import Path
import re
import secrets
import stat
import subprocess
import zlib

from common import MAX_PACKAGE, PACKAGE_RE, QUOTA, VERSION_RE, current_version, decode, directory, read_regular


# Keep the signed IPK envelope and bounds in step with AsusUpdatePackage.
BLOCK_SIZE = 512
OUTER_PAYLOAD_MAX = 128 * 1024 * 1024
CONTROL_COMPRESSED_MAX = 2 * 1024 * 1024
CONTROL_EXPANDED_MAX = 4 * 1024 * 1024
CONTROL_FIELDS_MAX = 16 * 1024
MAINTAINER_FILE_MAX = 128 * 1024
MIGRATION_HELPER_MAX = 1024 * 1024
MAINTAINER_SCRIPTS = {'preinst', 'postinst', 'prerm', 'postrm'}
MIGRATION_HELPERS = {
    'aarch64-3.10': {'busybox-migration-aarch64-3.10'},
    'armv7': {'busybox-migration-armv7-2.6', 'busybox-migration-armv7-3.2'},
}


def _read_exact(stream, size):
    data = stream.read(size)
    if len(data) != size:
        raise ValueError('invalid_release')
    return data


def _octal(raw, digits):
    value = raw.strip(b' \0')
    if not 1 <= len(value) <= digits or not re.fullmatch(rb'[0-7]+', value):
        raise ValueError('invalid_release')
    return int(value, 8)


def _tar_records(stream, limits, payload_max, skip=()):
    records = {}
    total = 0
    while True:
        header = _read_exact(stream, BLOCK_SIZE)
        if not header.strip(b'\0'):
            # Read through gzip EOF to check the trailer. Tar padding must be zero.
            # Charge padding against the same payload budget before reading it all.
            while padding := stream.read(16384):
                total += len(padding)
                if total > payload_max or padding.strip(b'\0'):
                    raise ValueError('invalid_release')
            return records
        name = header[:100].rstrip(b'\0').removeprefix(b'./')
        size = _octal(header[124:136], 11)
        checksum = sum(header[:148]) + 8 * ord(' ') + sum(header[156:])
        if (header[156:157] not in (b'\0', b'0') or header[345:500].strip(b'\0')
                or not re.fullmatch(rb'[A-Za-z0-9.-]+', name)
                or checksum != _octal(header[148:156], 7)):
            raise ValueError('invalid_release')
        name = name.decode('ascii')
        if name in records or name not in limits or size > limits[name] or total + size > payload_max:
            raise ValueError('invalid_release')
        total += size
        data = None
        if name in skip:
            for offset in range(0, size, 16384):
                _read_exact(stream, min(16384, size - offset))
        else:
            data = _read_exact(stream, size)
        _read_exact(stream, -size % BLOCK_SIZE)
        records[name] = (data, header[100:108])


def _control_fields(raw):
    if b'\0' in raw:
        raise ValueError('invalid_release')
    fields = {}
    key = None
    for line in raw.decode().rstrip('\n').split('\n'):
        if line.startswith((' ', '\t')) and key is not None:
            fields[key] += ' ' + line.strip(' \t\n\r\v')
            continue
        field = re.fullmatch(r'([A-Za-z][A-Za-z0-9-]*):[ \t]*(.*)', line)
        if not field or field[1] in fields:
            raise ValueError('invalid_release')
        key = field[1]
        fields[key] = field[2]
    return fields


def _control(raw, family):
    try:
        if not 1 <= len(raw) <= MAX_PACKAGE:
            raise ValueError('invalid_release')
        outer_limits = {'control.tar.gz': CONTROL_COMPRESSED_MAX,
                        'data.tar.gz': OUTER_PAYLOAD_MAX, 'debian-binary': 4}
        source = io.BytesIO(raw)
        stream = gzip.GzipFile(fileobj=source, mode='rb') if raw.startswith(b'\x1f\x8b') else source
        with stream:
            outer = _tar_records(stream, outer_limits, OUTER_PAYLOAD_MAX, skip={'data.tar.gz'})
        if outer.keys() != outer_limits.keys() or outer['debian-binary'][0] != b'2.0\n':
            raise ValueError('invalid_release')
        decoder = zlib.decompressobj(31)
        expanded = decoder.decompress(outer['control.tar.gz'][0], CONTROL_EXPANDED_MAX + 1)
        if len(expanded) > CONTROL_EXPANDED_MAX or not decoder.eof or decoder.unused_data:
            raise ValueError('invalid_release')
        helpers = MIGRATION_HELPERS[family]
        inner_limits = dict.fromkeys(MAINTAINER_SCRIPTS | {'conffiles'}, MAINTAINER_FILE_MAX)
        inner_limits.update(dict.fromkeys(helpers, MIGRATION_HELPER_MAX))
        inner_limits['control'] = CONTROL_FIELDS_MAX
        inner = _tar_records(io.BytesIO(expanded), inner_limits, CONTROL_EXPANDED_MAX)
        bundled = inner.keys() & helpers
        if bundled and bundled != helpers:
            raise ValueError('invalid_release')
        elf_class, elf_machine = (1, 40) if family == 'armv7' else (2, 183)
        for helper in bundled:
            data, mode = inner[helper]
            if (len(data) < 20 or data[:6] != b'\x7fELF' + bytes((elf_class, 1))
                    or int.from_bytes(data[18:20], 'little') != elf_machine or _octal(mode, 7) != 0o755):
                raise ValueError('invalid_release')
        for script in inner.keys() & MAINTAINER_SCRIPTS:
            _octal(inner[script][1], 7)
        conffiles = inner.get('conffiles', (b'', None))[0].split()
        mutable_lua = [path for path in conffiles if path.startswith(b'/opt/etc/nfqws2/lua/')]
        if (len(mutable_lua) > 512 or len(set(mutable_lua)) != len(mutable_lua)
                or any(not re.fullmatch(rb'/opt/etc/nfqws2/lua/[A-Za-z0-9_.-]{1,124}\.lua', path)
                       for path in mutable_lua)):
            raise ValueError('invalid_release')
        return _control_fields(inner['control'][0])
    except (ValueError, OSError, EOFError, zlib.error, KeyError):
        raise ValueError('invalid_release') from None


def _source(source):
    owner = os.geteuid()
    try:
        value = decode(read_regular(source/'release.json', 32768, owner))
        expected = {'schema_version', 'package_version', 'core_version', 'web_version', 'build', 'notes', 'packages'}
        if (not isinstance(value, dict) or set(value) != expected or value['schema_version'] != 1
                or type(value['build']) is not int or not 1 <= value['build'] <= 2147483647
                or not isinstance(value['package_version'], str) or not VERSION_RE.fullmatch(value['package_version'])
                or value['package_version'] != value['core_version']+'+b'+str(value['build'])
                or not isinstance(value['web_version'], str) or not re.fullmatch(r'(?:0|[1-9][0-9]{0,5})\.(?:0|[1-9][0-9]{0,5})\.(?:0|[1-9][0-9]{0,5})', value['web_version'])
                or not isinstance(value['notes'], str) or len(value['notes']) > 2000
                or not isinstance(value['packages'], list) or not 1 <= len(value['packages']) <= 2):
            raise ValueError()
        files, seen = {}, set()
        for package in value['packages']:
            if not isinstance(package, dict) or set(package) != {'family', 'filename', 'size', 'sha256'}:
                raise ValueError()
            family = package['family']
            if (family not in ['aarch64-3.10', 'armv7'] or family in seen
                    or package['filename'] != f'nfqws2-asus_{value["package_version"]}_{family}.ipk'
                    or type(package['size']) is not int or not 1 <= package['size'] <= MAX_PACKAGE
                    or not isinstance(package['sha256'], str) or not re.fullmatch(r'[a-f0-9]{64}', package['sha256'])):
                raise ValueError()
            seen.add(family)
            raw = read_regular(source/package['filename'], MAX_PACKAGE, owner)
            if len(raw) != package['size'] or hashlib.sha256(raw).hexdigest() != package['sha256']:
                raise ValueError()
            control = _control(raw, family)
            if (control.get('Package') != 'nfqws2-asus' or control.get('Version') != value['package_version']
                    or control.get('Architecture') != ('all' if family == 'armv7' else family)):
                raise ValueError()
            files[package['filename']] = raw
        return value, files
    except (ValueError, TypeError, KeyError, OSError, UnicodeError):
        raise ValueError('invalid_release') from None


def _write(path, raw, group):
    with path.open('xb') as target:
        os.fchmod(target.fileno(), 0o640)
        os.fchown(target.fileno(), -1, group)
        target.write(raw);target.flush();os.fsync(target.fileno())


def _remove_owned_directory(path, owner):
    directory(path, owner)
    entries = list(path.iterdir())
    for item in entries:
        if item.name not in ['manifest.json', 'manifest.sig'] and not PACKAGE_RE.fullmatch(item.name):
            raise ValueError('invalid_state')
        read_regular(item, MAX_PACKAGE if item.name.endswith('.ipk') else 32768, owner)
    for item in entries:
        item.unlink()
    path.rmdir()


def _inventory(root, owner):
    total = 0
    for base, dirs, files in os.walk(root, followlinks=False):
        directory(base, owner)
        for name in dirs:
            directory(Path(base)/name, owner)
        for name in files:
            path = Path(base)/name
            read_regular(path, MAX_PACKAGE, owner)
            total += path.stat().st_size
    return total


def publish_release(source, key, output, quota_bytes=QUOTA):
    source, key, output = Path(source).absolute(), Path(key).absolute(), Path(output).absolute()
    value, files = _source(source)
    owner = os.geteuid()
    key_info = key.lstat()
    if (not stat.S_ISREG(key_info.st_mode) or key_info.st_uid != owner
            or stat.S_IMODE(key_info.st_mode) != 0o600 or key_info.st_nlink != 1):
        raise ValueError('invalid_key')
    raw = (json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(',', ':'))+'\n').encode()
    if len(raw) > 32768:
        raise ValueError('invalid_release')
    signed = subprocess.run(['openssl', 'dgst', '-sha256', '-sign', str(key)], input=raw,
                            capture_output=True, timeout=15)
    if signed.returncode or len(signed.stdout) != 384:
        raise ValueError('invalid_key')
    files.update({'manifest.json': raw, 'manifest.sig': base64.b64encode(signed.stdout)+b'\n'})
    info = directory(output, owner, create=True)
    group = info.st_gid
    directory(output/'releases', owner, create=True, group=group)
    fd = os.open(output/'publish.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_CLOEXEC, 0o640)
    with os.fdopen(fd, 'r+b') as lock:
        try:
            fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise ValueError('busy') from None
        read_regular(output/'publish.lock', 0, owner)
        for item in output.iterdir():
            if re.fullmatch(r'\.stage-[a-f0-9]{24}', item.name):
                _remove_owned_directory(item, owner)
            elif re.fullmatch(r'\.pointer-[a-f0-9]{24}', item.name):
                read_regular(item, 1024, owner);item.unlink()
        used = _inventory(output, owner)
        version = value['package_version'];release = output/'releases'/version
        result = {'version': version, 'revision': hashlib.sha256(raw).hexdigest()}
        if release.exists():
            if all(read_regular(release/name, MAX_PACKAGE, owner) == data for name, data in files.items()):
                return result
            raise ValueError('release_exists')
        if (output/'current.json').exists():
            current = current_version(output, owner)
            if int(current.rsplit('+b', 1)[1]) >= value['build']:
                raise ValueError('old_release')
        incoming = sum(map(len, files.values()))+1024
        space = os.statvfs(output)
        if used+incoming > quota_bytes or space.f_bavail*space.f_frsize < incoming+10485760:
            raise ValueError('insufficient_space')
        stage = output/('.stage-'+secrets.token_hex(12))
        directory(stage, owner, create=True, group=group)
        try:
            for name, content in files.items():
                _write(stage/name, content, group)
            os.rename(stage, release)
            pointer = output/('.pointer-'+secrets.token_hex(12))
            _write(pointer, json.dumps({'version': version}).encode(), group)
            os.replace(pointer, output/'current.json')
        finally:
            if stage.exists():
                _remove_owned_directory(stage, owner)
        versions = sorted((p for p in (output/'releases').iterdir() if VERSION_RE.fullmatch(p.name)),
                          key=lambda p: int(p.name.rsplit('+b', 1)[1]), reverse=True)
        for obsolete in versions[2:]:
            _remove_owned_directory(obsolete, owner)
        return result


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--release-dir', required=True, type=Path)
    parser.add_argument('--key-file', required=True, type=Path)
    parser.add_argument('--output', required=True, type=Path)
    args = parser.parse_args()
    try:
        print(json.dumps(publish_release(args.release_dir, args.key_file, args.output)))
    except (ValueError, OSError, subprocess.SubprocessError) as error:
        code = str(error) if isinstance(error, ValueError) and str(error) in ['invalid_release', 'invalid_key', 'invalid_state', 'insufficient_space', 'busy', 'old_release', 'release_exists'] else 'publish_failed'
        parser.exit(1, code+'\n')
