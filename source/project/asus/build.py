#!/usr/bin/env python3
"""Build standalone ASUS IPKs. Downloads are pinned; nothing is published.

Requires a production frontend build in webui/web/dist. --offline refuses any
download and uses only already verified files from --cache.
"""
import argparse
import gzip
import hashlib
import importlib.util
import io
import json
from pathlib import Path, PurePosixPath
import re
import os
import runpy
import shutil
import shlex
import subprocess
import tempfile
import tarfile
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
_catalog_spec = importlib.util.spec_from_file_location('nfqws_packaged_catalog', ROOT/'profile-catalog/packaged.py')
packaged_catalog = importlib.util.module_from_spec(_catalog_spec)
_catalog_spec.loader.exec_module(packaged_catalog)
_blob_spec = importlib.util.spec_from_file_location('nfqws_blob_bundle', ROOT/'asus/blob_bundle.py')
blob_bundle = importlib.util.module_from_spec(_blob_spec)
_blob_spec.loader.exec_module(blob_bundle)
_profiles_spec = importlib.util.spec_from_file_location('nfqws_device_profiles_payload', ROOT/'experimental/device-profiles/package_payload.py')
device_profiles = importlib.util.module_from_spec(_profiles_spec)
_profiles_spec.loader.exec_module(device_profiles)
_idna_spec = importlib.util.spec_from_file_location('nfqws_idna_payload', ROOT/'webui/idna_payload.py')
idna_payload = importlib.util.module_from_spec(_idna_spec)
_idna_spec.loader.exec_module(idna_payload)
_public_spec = importlib.util.spec_from_file_location('nfqws_asus_public_payload', ROOT/'webui/public_payload.py')
public_payload = importlib.util.module_from_spec(_public_spec)
_public_spec.loader.exec_module(public_payload)
TARGETS = {
    'armv7-3.2': {'opkg_arch': 'all', 'filename_arch': 'armv7', 'family': 'armv7', 'elf_class': 1, 'elf_machine': 40,
                 'engine_asset': 'nfqws2-keenetic_1.3.3_all_entware.ipk',
                 'engine_member': 'opt/tmp/nfqws2_binary/nfqws2-armv7',
                 'packed_sha256': '0d6bdd1b1411d22420f25bddd21ad70d25aee66da6bf49722decf2bb39624452',
                 'unpacked_sha256': 'aacad2fdbb7db4338c5472ca6505fc117be8636d50dbf3df31dc38fb633fc168'},
    'aarch64-3.10': {'opkg_arch': 'aarch64-3.10', 'elf_class': 2, 'elf_machine': 183,
                     'engine_asset': 'nfqws2-keenetic_1.3.3_aarch64-3.10.ipk',
                     'engine_member': 'opt/usr/bin/nfqws2'},
}
for arch, target in TARGETS.items():
    for component, stem in [('busybox', 'busybox_1.38.0-5'),
                            ('lighttpd', 'lighttpd_1.4.85-1'),
                            ('mod_cgi', 'lighttpd-mod-cgi_1.4.85-1')]:
        target[component+'_asset'] = f'{stem}_{arch}.ipk'


def validate_elf(data, target, component):
    if (len(data) < 20 or data[:4] != b'\x7fELF' or
            data[4] != target['elf_class'] or data[5] != 1 or
            int.from_bytes(data[18:20], 'little') != target['elf_machine']):
        raise RuntimeError(f"Wrong ELF for {target['opkg_arch']}: {component}")


def prepare_engine(data, target):
    """Unpack the pinned ARM ELF on the build host, never on the router.

    UPX's old ARM loader can leave /proc/PID/exe unreadable on Linux2.6.
    Keep strict process identity checks and verify the derived bytes instead.
    """
    if 'unpacked_sha256' not in target:
        return data
    if hashlib.sha256(data).hexdigest() != target['packed_sha256']:
        raise RuntimeError('Unexpected packed engine SHA256')
    upx = os.environ.get('NFQWS_BUILD_UPX') or shutil.which('upx') or shutil.which('upx-ucl')
    if not upx:
        raise RuntimeError('ARM build requires host UPX (upx/upx-ucl or NFQWS_BUILD_UPX=/path/to/upx)')
    with tempfile.TemporaryDirectory(prefix='nfqws2-unpack-') as td:
        source, result = Path(td)/'packed', Path(td)/'unpacked'
        source.write_bytes(data)
        subprocess.run([upx, '-d', '-o', str(result), str(source)], check=True,
                       stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=30,
                       env={k: v for k, v in os.environ.items() if k != 'UPX'})
        unpacked = result.read_bytes()
    if hashlib.sha256(unpacked).hexdigest() != target['unpacked_sha256']:
        raise RuntimeError('Unexpected unpacked engine SHA256')
    return unpacked
engine_spec=importlib.util.spec_from_file_location('nfqws_engine_release',ROOT/'core/engine_release.py')
engine_release=importlib.util.module_from_spec(engine_spec)
engine_spec.loader.exec_module(engine_release)
CORE_VERSION = '1.3.2-asus6'
WEB_VERSION = (ROOT/'VERSION').read_text().strip()
ASSETS = json.loads((ROOT/'asus/assets.json').read_text())


def package_version(build_number=None):
    number = (ROOT/'BUILD_NUMBER').read_text().strip() if build_number is None else str(build_number)
    if not re.fullmatch(r'[1-9][0-9]{0,8}', number):
        raise ValueError('Build number must be a positive decimal integer without leading zeros')
    return f'{CORE_VERSION}+b{number}'


def runtime_shim(family, service, binary):
    return (f'#!/bin/sh\n. /opt/lib/nfqws2-asus/abi.sh || exit 1\n'
            f'abi=$(asus_resolve_package_abi {family}) || exit 1\n'
            f'exec /opt/libexec/{service}/"$abi"/{binary} "$@"\n').encode(), 0o755


def raw_asset(name, cache, offline):
    path = cache / name
    expected = ASSETS[name]
    if not path.exists():
        if offline:
            raise RuntimeError(f'Missing cached asset: {name}')
        print('Downloading', name)
        data = urllib.request.urlopen(expected['url'], timeout=60).read()
        if hashlib.sha256(data).hexdigest() != expected['sha256']:
            raise RuntimeError(f'SHA256 mismatch: {name}')
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)
    data = path.read_bytes()
    if hashlib.sha256(data).hexdigest() != expected['sha256']:
        raise RuntimeError(f'SHA256 mismatch: {name}')
    return data


def asset(name, cache, offline):
    data = raw_asset(name, cache, offline)
    with tarfile.open(fileobj=io.BytesIO(data)) as outer:
        member = next(m for m in outer if m.name.removeprefix('./') == 'data.tar.gz')
        with tarfile.open(fileobj=io.BytesIO(outer.extractfile(member).read())) as inner:
            # Read bytes only; never extract paths/symlinks from external archives.
            return {m.name.removeprefix('./'): inner.extractfile(m).read() for m in inner if m.isfile()}


def compressed_tar(files, *, omit_directories=()):
    """files: path -> (bytes, mode). Normalize ownership, timestamps and order."""
    stream = io.BytesIO()
    with gzip.GzipFile(fileobj=stream, mode='wb', filename='', mtime=0) as gz:
        with tarfile.open(fileobj=gz, mode='w', format=tarfile.USTAR_FORMAT) as tar:
            directories = set()
            for name in files:
                path = PurePosixPath(name)
                if path.is_absolute() or '..' in path.parts:
                    raise ValueError(f'Unsafe package path: {name}')
                directories.update(str(p) for p in path.parents if str(p) != '.')
            for name in sorted(directories.difference(omit_directories)):
                info = tarfile.TarInfo(name)
                info.type, info.mode = tarfile.DIRTYPE, 0o755
                tar.addfile(info)
            for name, (content, mode) in sorted(files.items()):
                info = tarfile.TarInfo(name)
                info.size, info.mode = len(content), mode
                tar.addfile(info, io.BytesIO(content))
    return stream.getvalue()


def local(path, executable=False):
    return (ROOT/path).read_bytes(), 0o755 if executable else 0o644


def mtproto_payload(*, keenetic=False):
    core = {}
    core['opt/lib/nfqws2-asus/mtproto/install.sh'] = mtproto_router_installer()
    core['opt/lib/nfqws2-asus/mtproto/worker.php'] = local('asus/mtproto/worker.php')
    core['opt/lib/nfqws2-asus/mtproto/command.php'] = local('asus/mtproto/command.php')
    for name in ('checkpoint.py', 'control.py', 'readiness.py', 'transition.py'):
        core['opt/lib/nfqws2-asus/mtproto/'+name] = local('asus/mtproto/'+name)
    core['opt/lib/nfqws2-asus/mtproto/probe.py'] = local('webui/web/src/utils/mtproto-readiness.py')
    if keenetic:
        path = 'opt/lib/nfqws2-asus/mtproto/install.sh'
        body, mode = core[path]
        # The service calls Entware's BusyBox. Both the shell ownership
        # check and the update controller must trust that exact service.
        asus_pin = b'85649350bdda9fbce2e55c9619b4bd36589626d2076042a86455ef25a499c634'
        keenetic_pin = b'5831db55df969a11fcbf917dd35754a112d6d228b8a863dabc700fde0d7137ef'
        core[path] = body.replace(b'/opt/libexec/nfqws2-asus/busybox', b'/opt/bin/busybox'), mode
        for program in (path, 'opt/lib/nfqws2-asus/mtproto/control.py'):
            code, mode = core[program]
            if code.count(asus_pin) != 1:
                raise ValueError('Review MTProto service pins for both Entware layouts')
            core[program] = code.replace(asus_pin, keenetic_pin), mode
    return core


def mtproto_router_installer():
    sources = ROOT/'webui/web/src/utils'
    script = (sources/'mtproto-install.sh').read_bytes()
    # Web requests choose a fixed Entware action and never supply shell text.
    parts = {
        b'READINESS': (sources/'mtproto-readiness.py').read_bytes().rstrip(b'\n'),
        b'LOG_REDACTION': (sources/'mtproto-log-redaction.py').read_bytes(),
        b'DOCKER_IMAGE': b'unsupported',
        b'DOCKER_LAUNCHER': b'exit 1',
        b'HEALTH_COMMAND': b'exit 1',
    }
    for name, body in parts.items():
        marker = b'@@MTPROTO_' + name + b'@@'
        if script.count(marker) != 1:
            raise ValueError('MTProto installer template changed')
        script = script.replace(marker, body)
    header = b'''#!/bin/sh
set -eu
NFQWS_MT_METHOD=entware
NFQWS_MT_LANG=en
NFQWS_MT_LINK=""
NFQWS_MT_CONTROLLER=/opt/lib/nfqws2-asus/mtproto/control.py
case "${1:-install}" in
    install)
        [ "$#" -le 1 ] || exit 2
        NFQWS_MT_ACTION=install
        NFQWS_MT_FRESH_ONLY=yes
        IFS= read -r NFQWS_MT_PORT
        IFS= read -r NFQWS_MT_KEY
        ;;
    update)
        [ "$#" -eq 1 ] || exit 2
        if /opt/bin/python3 -B "$NFQWS_MT_CONTROLLER" recover; then :
        else exit "$?"; fi
        NFQWS_MT_ACTION=update
        ;;
    rollback)
        [ "$#" -eq 2 ] || exit 2
        exec /opt/bin/python3 -B "$NFQWS_MT_CONTROLLER" rollback "$2"
        ;;
    *) exit 2 ;;
esac
'''
    return header + script, 0o755


def dpi_terminal_payload(family):
    spec = importlib.util.spec_from_file_location('nfqws_dpi_terminal_build', ROOT/'asus/dpi/terminal_build.py')
    helper = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(helper)
    return {'opt/libexec/nfqws2-asus/dpi-terminal': (helper.payload_for(family), 0o755)}


def dpi_terminal_stop_hook():
    spec = importlib.util.spec_from_file_location('nfqws_dpi_package_hook', ROOT/'asus/dpi/package_hook.py')
    hook = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(hook)
    return hook.shutdown_hook('/opt/bin/php-cgi', asus_busybox=True)


def update_launcher(target, base=None, stem='opkg-launch', manifest='launchers.json', source=None):
    base = base or ROOT/'asus/update'
    meta = json.loads((base/'bin'/manifest).read_text())
    if meta['source_sha256'] != hashlib.sha256((base/(source or stem+'.c')).read_bytes()).hexdigest():
        raise RuntimeError('Update launcher source changed; reproduce both launchers first')
    family = 'aarch64' if target['elf_class'] == 2 else 'armv7'
    data = (base/'bin'/(family+'-'+stem)).read_bytes()
    if hashlib.sha256(data).hexdigest() != meta['outputs'][family]['sha256']:
        raise RuntimeError('Update launcher hash mismatch')
    validate_elf(data, target, 'update-launch')
    if int.from_bytes(data[16:18], 'little') != 2:
        raise RuntimeError('Update launcher must be a static executable')
    is64 = target['elf_class'] == 2
    offset = int.from_bytes(data[32:40] if is64 else data[28:32], 'little')
    size = int.from_bytes(data[54:56] if is64 else data[42:44], 'little')
    count = int.from_bytes(data[56:58] if is64 else data[44:46], 'little')
    if count > 16 or size != (56 if is64 else 32) or offset+size*count > len(data):
        raise RuntimeError('Invalid update launcher program headers')
    for index in range(count):
        header = data[offset+index*size:offset+(index+1)*size]
        kind = int.from_bytes(header[:4], 'little')
        flags = int.from_bytes(header[4:8] if is64 else header[24:28], 'little')
        if kind in [2, 3] or kind == 0x6474e551 and flags & 1:
            raise RuntimeError('Update launcher must not depend on a loader or executable stack')
    return data, 0o755



def release_feature_payload(target):
    """Include the SmartDNS and rollback files required by installed APIs."""
    asus = ROOT / 'asus'
    manifest = json.loads((asus / 'release-features.json').read_text())
    files = {
        dest: ((asus / record['source']).read_bytes(), record['mode'])
        for dest, record in manifest['files'].items()
    }
    family = target.get('family', target['opkg_arch'])
    for dest, variants in manifest['native'].items():
        record = variants[family]
        payload = (asus / record['source']).read_bytes()
        validate_elf(payload, target, dest)
        if hashlib.sha256(payload).hexdigest() != record['sha256']:
            raise RuntimeError(f'Native feature helper hash mismatch: {dest}')
        files[dest] = payload, 0o755
    return files


def licenses(data, package):
    for path in sorted((ROOT/'licenses').iterdir()):
        if path.is_file():
            data[f'opt/share/licenses/{package}/{path.name}'] = (path.read_bytes(), 0o644)
    data[f'opt/share/licenses/{package}/UPSTREAM.md'] = local('UPSTREAM.md')
    if package == 'nfqws2-asus':
        # Unified payload: keep the complete supplement once, not once per service.
        for name in ['LICENSE', 'THIRD-PARTY-NOTICES.txt']:
            data[f'opt/share/licenses/{package}/{name}'] = local(name)


def relay_preserver(action, version, *, opt='/opt', php='/opt/bin/php-cgi', owner=0, busybox=None, script_parent=None):
    """Inline the bounded preserver: old updaters accept no new control names."""
    if action not in ['prepare', 'finish']:
        raise ValueError('Invalid relay preservation action')
    quote = lambda value: "'" + str(value).replace('\\', '\\\\').replace("'", "\\'") + "'"
    digest = hashlib.sha256((ROOT/'asus/support-relay.json').read_bytes()).hexdigest()
    script = (ROOT/'asus/ipk/relay-config.php').read_text()
    script += ('\ntry {(new AsusRelayConffile('+quote(opt)+','+quote(version)+','+quote(digest)+','+str(int(owner))+'))->'+action+'();}'
               'catch(Throwable $e){file_put_contents("php://stderr","Cannot preserve support delivery settings.\\n");exit(1);}\n')
    bb=shlex.quote(busybox) if busybox else '"$ASUS_MIGRATION_BUSYBOX"'
    parent=shlex.quote(script_parent+'/.relay-script.XXXXXX') if script_parent else '"$ASUS_MIGRATION_DIR/.relay-script.XXXXXX"'
    secure_parent='' if script_parent else 'asus_migration_safe_dir "$ASUS_MIGRATION_DIR" || exit 1\n'
    return ('umask 077\n'+secure_parent+'ASUS_RELAY_SCRIPT_DIR=$('+bb+' mktemp -d '+parent+') || exit 1\n'+
            bb+' cat > "$ASUS_RELAY_SCRIPT_DIR/config.php" <<\'NFQWS_RELAY_CONFIG_PHP\'\n'+script+
            'NFQWS_RELAY_CONFIG_PHP\n'+
            'ASUS_RELAY_SCRIPT_STATUS=0\n'+shlex.quote(php)+' -n -d register_argc_argv=1 -q -f "$ASUS_RELAY_SCRIPT_DIR/config.php" || ASUS_RELAY_SCRIPT_STATUS=$?\n'+
            bb+' rm -f "$ASUS_RELAY_SCRIPT_DIR/config.php" || ASUS_RELAY_SCRIPT_STATUS=1\n'+
            bb+' rmdir "$ASUS_RELAY_SCRIPT_DIR" || ASUS_RELAY_SCRIPT_STATUS=1\n'+
            '[ "$ASUS_RELAY_SCRIPT_STATUS" = 0 ] || exit 1\n').encode()


def package(output, name, version, depends, conflicts, payload, prefix, conffiles='', arch='aarch64-3.10', filename_arch=None, family=None):
    control = {
        'Package': name, 'Version': version, 'Architecture': arch,
        'Maintainer': 'ASUS NFQWS Contributors <contributors@example.invalid>',
        'Depends': depends, 'Conflicts': conflicts, 'Replaces': 'nfqws-asus-web', 'Section': 'net',
        'License': 'Multiple (MIT, GPL-2.0, LGPL-2.1, BSD-3-Clause and others); see THIRD-PARTY-NOTICES.txt',
        'Description': f'{name}: NFQWS2 and WebUI for ASUS routers',
        'Installed-Size': str(sum(len(v[0]) for v in payload.values())),
    }
    scripts = {'control': (''.join(f'{k}: {v}\n' for k, v in control.items()).encode(), 0o644)}
    for script in ['preinst', 'postinst', 'prerm', 'postrm']:
        source = script if script in ['preinst', 'postrm'] else prefix+'-'+script
        scripts[script] = local('asus/ipk/'+source, True)
        if script == 'preinst':
            scripts[script] = (scripts[script][0].replace(b"ASUS_PACKAGE_ARCH='aarch64-3.10'", f"ASUS_PACKAGE_ARCH='{family or arch}'".encode()), 0o755)
            scripts[script] = (scripts[script][0].replace(b'. /opt/lib/nfqws2-asus/abi.sh', (ROOT/'asus/abi.sh').read_bytes()), 0o755)
        if prefix == 'unified' and script in ['preinst', 'postinst']:
            source_bytes = scripts[script][0]
            migration = (ROOT/'asus/ipk/migration.sh').read_bytes()
            migration += b'\n'+(ROOT/'asus/ipk/lua-upgrade.sh').read_bytes()
            if script == 'postinst':
                migration += b'\n'+(ROOT/'asus/ipk/defaults.sh').read_bytes()
            source_bytes = b'#!/bin/sh\n'+migration+b'\n'+source_bytes.split(b'\n', 1)[1]
            if script == 'preinst':
                source_bytes = source_bytes.replace(b"model=''", b"asus_migration_save || exit $?\nasus_lua_upgrade_save || exit $?\nmodel=''", 1)
                source_bytes = source_bytes.replace(b'asus_preserve_relay() { :; }',b'asus_preserve_relay() {\nasus_migration_select_busybox || return 1\n'+dpi_terminal_stop_hook()+relay_preserver('prepare',version)+b'}',1)
            else:
                source_bytes = source_bytes.replace(b'set -e\n',b'set -e\n'+relay_preserver('finish',version),1)
            scripts[script] = source_bytes, 0o755
    if prefix == 'unified':
        # These exact, pinned payload tools are also available to preinst before
        # unpacking. Reinstall must back up retained data after remove deleted
        # the private runtime; stock ASUS BusyBox may lack SHA256 and stat.
        helpers = ({'aarch64-3.10': 'opt/libexec/nfqws2-asus/busybox'} if (family or arch) == 'aarch64-3.10' else
                   {abi: f'opt/libexec/nfqws2-asus/{abi}/busybox' for abi in ['armv7-2.6', 'armv7-3.2']})
        for abi, source in helpers.items():
            scripts['busybox-migration-'+abi] = payload[source][0], 0o755
    if conffiles:
        scripts['conffiles'] = conffiles.encode(), 0o644
    result = compressed_tar({
        'debian-binary': (b'2.0\n', 0o644),
        'control.tar.gz': (compressed_tar(scripts), 0o644),
        'data.tar.gz': (compressed_tar(payload), 0o644),
    })
    path = output/f'{name}_{version}_{filename_arch or arch}.ipk'
    path.write_bytes(result)
    print(path.name, len(result), 'bytes')


def sockets_tar_files(raw, modes, directories):
    """Read only the expected regular files from a pinned sockets IPK member."""
    files = {}
    seen = set()
    with tarfile.open(fileobj=io.BytesIO(raw), mode='r:gz') as archive:
        for member in archive:
            name = member.name.removeprefix('./') or '.'
            if (name in seen or member.uid != 0 or member.gid != 0 or
                    member.linkname or member.pax_headers):
                raise RuntimeError(f'Unexpected IP Health sockets archive member: {name}')
            seen.add(name)
            if member.isdir():
                if name not in directories or member.mode != 0o755 or member.size != 0:
                    raise RuntimeError(f'Unexpected IP Health sockets directory: {name}')
            elif member.type in (tarfile.REGTYPE, tarfile.AREGTYPE) and modes.get(name) == member.mode:
                files[name] = archive.extractfile(member).read(), member.mode
            else:
                raise RuntimeError(f'Unexpected IP Health sockets archive member: {name}')
    if set(files) != set(modes):
        raise RuntimeError('Incomplete IP Health sockets archive')
    return files


def scriptless_sockets_ipk(raw, entry, derivative=None):
    name = entry['filename']
    if len(raw) != entry['size'] or hashlib.sha256(raw).hexdigest() != entry['sha256']:
        raise RuntimeError(f'IP Health sockets source pin mismatch: {name}')
    outer = sockets_tar_files(raw, {part: 0o644 for part in ('debian-binary', 'control.tar.gz', 'data.tar.gz')}, {'.'})
    if outer['debian-binary'][0] != b'2.0\n':
        raise RuntimeError(f'Unexpected IP Health sockets package format: {name}')
    scripts = derivative['removed_control_scripts'] if derivative is not None else {}
    if derivative is not None and set(scripts) != {'postinst', 'prerm'}:
        raise RuntimeError(f'Unexpected IP Health sockets script policy: {name}')
    control = sockets_tar_files(outer['control.tar.gz'][0],
                                {'control': 0o644, **{script: 0o755 for script in scripts}}, {'.'})
    for script, digest in scripts.items():
        if hashlib.sha256(control[script][0]).hexdigest() != digest:
            raise RuntimeError(f'Unexpected IP Health sockets maintainer script: {name}/{script}')

    fields = {}
    for line in control['control'][0].splitlines():
        key, separator, value = line.partition(b': ')
        if not separator or key in fields:
            raise RuntimeError(f'Invalid IP Health sockets control metadata: {name}')
        fields[key] = value
    expected = {b'Package': b'php8-mod-sockets', b'Version': entry['version'].encode(),
                b'Architecture': entry['abi'].encode(), b'Depends': b'libc, libssp, librt, libpthread, php8'}
    provides = None if entry['abi'] == 'armv7-2.6' else b'php8-mod-sockets-any'
    if (any(fields.get(key) != value for key, value in expected.items()) or
            fields.get(b'Provides') != provides or {b'Conflicts', b'Replaces'} & fields.keys()):
        raise RuntimeError(f'Unexpected IP Health sockets control metadata: {name}')

    data_modes = {'opt/etc/php8/20_sockets.ini': 0o644, 'opt/lib/php8/sockets.so': 0o755}
    data = sockets_tar_files(outer['data.tar.gz'][0], data_modes,
                            {'.', 'opt', 'opt/etc', 'opt/etc/php8', 'opt/lib', 'opt/lib/php8'})
    actual = {part: {'size': len(content), 'sha256': hashlib.sha256(content).hexdigest(), 'mode': mode}
              for part, (content, mode) in data.items()}
    if actual != entry['files'] or data['opt/etc/php8/20_sockets.ini'][0] != b'extension=sockets.so\n':
        raise RuntimeError(f'IP Health sockets file pin mismatch: {name}')
    target = TARGETS['aarch64-3.10' if entry['abi'] == 'aarch64-3.10' else 'armv7-3.2']
    validate_elf(data['opt/lib/php8/sockets.so'][0], target, name)
    if derivative is None:
        return raw

    # Keep the original control record and the compressed data archive exactly.
    # The optional runtime installer may invoke opkg without maintainer scripts.
    outer['control.tar.gz'] = compressed_tar({'control': control['control']}), 0o644
    result = compressed_tar(outer)
    if len(result) != derivative['size'] or hashlib.sha256(result).hexdigest() != derivative['sha256']:
        raise RuntimeError(f'IP Health sockets derivative pin mismatch: {name}')
    return result


def ip_health_sockets_payload(cache, offline, family):
    catalog = json.loads((ROOT/'asus/ip-health-sockets.json').read_text())
    derivatives = catalog['scriptless_derivatives']
    if not derivatives.keys() <= {entry['filename'] for entry in catalog['entries']}:
        raise RuntimeError('Unknown IP Health sockets derivative')
    abis = {'armv7-2.6', 'armv7-3.2'} if family == 'armv7' else {'aarch64-3.10'} if family == 'aarch64-3.10' else set()
    if not abis:
        raise RuntimeError('Unsupported IP Health sockets family')
    entries = [entry for entry in catalog['entries'] if entry['abi'] in abis]
    if {entry['abi'] for entry in entries} != abis:
        raise RuntimeError('Incomplete IP Health sockets catalog')
    prefix = 'opt/share/nfqws2-asus/ip-health-sockets/'
    files = {}
    runtime_entries = []
    for entry in entries:
        name = entry['filename']
        if ASSETS[name]['sha256'] != entry['sha256']:
            raise RuntimeError('IP Health sockets pin mismatch')
        raw = scriptless_sockets_ipk(raw_asset(name, cache, offline), entry, derivatives.get(name))
        files[prefix+'ipks/'+name] = raw, 0o644
        runtime_entries.append(dict(entry, size=len(raw), sha256=hashlib.sha256(raw).hexdigest()))
    files[prefix+'catalog.json'] = (json.dumps({'schema_version': 1, 'entries': runtime_entries}, sort_keys=True)+'\n').encode(), 0o644
    return files


def web_payload(dist=None, *, local_strategy_picker=False):
    dist = Path(dist) if dist is not None else ROOT/'webui/web/dist'
    if not (dist/'index.html').is_file():
        raise RuntimeError('Build frontend before ASUS packaging')
    public = ROOT/'webui/web/public'
    verified = public_payload.payload(public, dist, idna_payload.payload(public),
                                      local_strategy_picker=local_strategy_picker)
    # Keep the verified snapshot class paired with the current resource-layout hook.
    for name in ('keenetic-pair-apply.php', 'keenetic-update.php',
                 'openwrt-update-manager.php', 'openwrt-update-package.php', 'openwrt-update-prepare.php'):
        verified[name] = local('asus/release-features/web-compat/' + name)
    verified.pop('openwrt-update-staged.php', None)
    verified.pop('community/rabbit-respect-once.webp', None)
    connect, mode = verified['smartdns-connect.php']
    old = b"LIVE_SERVERS_FILE='/tmp/nfqws2-smartdns-forward/servers.conf'"
    new = b"LIVE_SERVERS_FILE='/jffs/nfqws2-smartdns-runtime/forward/servers.conf'"
    if connect.count(old) != 1:
        raise RuntimeError('Unknown SmartDNS forwarding path in web assets')
    verified['smartdns-connect.php'] = connect.replace(old, new), mode
    files = {'opt/share/nfqws-asus-web/'+name: value for name, value in verified.items()}
    return files


def panel_backend_fingerprint(payload, arch):
    """Hash the final regular-file backend contract, independent of static assets."""
    web_root = 'opt/share/nfqws-asus-web/'
    library = 'opt/lib/nfqws-asus-web/'
    resources = 'opt/share/nfqws2-asus/'
    excluded = {web_root+'_nfqws_panel_entry.php', library+'panel-static.conf'}
    metadata = {web_root+'device-profiles-build.json', web_root+public_payload.STRATEGY_PICKER_BUILD,
                'opt/etc/init.d/S81nfqws-asus-web'}
    metadata.update(resources+name for name in (
        'dpi-catalog.json', 'dpi-native-defaults.json', 'dpi-profile.json',
        'profile-catalog-public.pem', 'smartdns-catalog.json', 'technical-channel-public.pem',
        'update-release-key.pem',
    ))
    runtime_roots = (library, 'opt/libexec/nfqws-asus-web/', 'opt/lib/nfqws2-asus/')
    entries = []
    for path, (content, mode) in sorted(payload.items()):
        if path in excluded or path.startswith(web_root+'assets/'):
            continue
        if (path in metadata or path.startswith(runtime_roots)
                or (path.startswith(web_root) and path.endswith('.php'))
                or (path.startswith(resources) and path.endswith('.schema.json'))):
            name = PurePosixPath(path)
            if path != name.as_posix() or '..' in name.parts:
                raise ValueError(f'Unsafe panel backend path: {path}')
            entries.append([path, mode, len(content), hashlib.sha256(content).hexdigest()])
    identity = {'schema': 1, 'architecture': arch, 'uid': 0, 'gid': 0, 'files': entries}
    return hashlib.sha256(json.dumps(identity, separators=(',', ':')).encode('ascii')).hexdigest()


def add_panel_static_payload(payload, arch):
    source = ROOT/'asus/panel-static'
    library = 'opt/lib/nfqws-asus-web/'
    web_root = 'opt/share/nfqws-asus-web/'
    files = {
        web_root+'_nfqws_panel_entry.php': 'entry.php',
        library+'panel-static.php': 'panel-static.php',
        library+'component-admission.php': 'component-admission.php',
        library+'panel-static-worker.php': 'panel-static-worker.php',
    }
    if source.is_symlink():
        raise ValueError('Linked panel module source directory')
    for name in (*files.values(), 'route.py'):
        path = source/name
        if path.is_symlink() or not path.is_file():
            raise ValueError(f'Missing or linked panel module source: {name}')

    assets = web_root+'assets/'
    render_route = runpy.run_path(str(source/'route.py'))['render_route']
    route = render_route(sorted(path.removeprefix(assets) for path in payload if path.startswith(assets)))
    additions = {dest: ((source/name).read_bytes(), 0o644) for dest, name in files.items()}
    additions[library+'panel-static.conf'] = route, 0o644
    marker = 'opt/share/nfqws2-asus/panel-backend.sha256'
    overlap = payload.keys() & (additions.keys() | {marker})
    if overlap:
        raise ValueError(f'Existing panel module files: {sorted(overlap)}')

    payload.update(additions)
    payload[marker] = (panel_backend_fingerprint(payload, arch)+'\n').encode('ascii'), 0o644


def add_core_component_payload(payload):
    family = 'aarch64-3.10'
    library = 'opt/lib/nfqws2-asus/'
    shared = 'opt/share/nfqws2-asus/'
    web = 'opt/share/nfqws-asus-web/'
    factory = 'opt/usr/bin/nfqws2'
    baseline = shared+'report-baseline.json'
    component_files = ('core-runtime.sh','core-binary.php','core-selection.php','core-service.php',
                       'core-service-lease.php','core-activation.php','core-queue-proof.php',
                       'core-transition-journal.php')
    for leaf in component_files:
        destination = library+leaf
        if destination in payload:
            raise ValueError(f'Existing core component file: {destination}')
        payload[destination] = local('asus/core-component/'+leaf)
    paths = (
        factory, baseline, shared+'update-release-key.pem',
        'opt/etc/init.d/S51nfqws2', 'opt/etc/nfqws2/nfqws2.conf.notactive',
        library+'args.sh', library+'platform.sh', library+'lifecycle.sh',
        library+'device-profiles-entware.sh', library+'ip-health/runtime.sh',
        library+'ip-health/worker.php', library+'ip-health-sockets/control.sh',
        *(library+leaf for leaf in component_files),
        web+'core-runtime.php', web+'device-profiles-runtime.php',
        web+'ip-health-runtime.php', web+'ip-health-sockets.php', web+'update-lifecycle.php',
        web+'support-report-io.php', web+'support-report-platform.php',
    )
    resource_roots = (
        'opt/etc/nfqws2/lua/', 'opt/etc/nfqws2/lists/',
        shared+'factory/lua/', shared+'factory/lists/', shared+'defaults/blobs/',
    )
    compatibility_inputs = {path: payload[path] for path in paths}
    compatibility_inputs.update((path, value) for path, value in payload.items() if path.startswith(resource_roots))
    report_bytes, report_mode = compatibility_inputs[baseline]
    report = json.loads(report_bytes)
    # Keep factory ABI and resource pins, without changing the shipped report.
    del report['package_version']
    compatibility_inputs[baseline] = (
        json.dumps(report, sort_keys=True, separators=(',', ':')).encode('ascii'), report_mode)
    files = [[path, mode, hashlib.sha256(data).hexdigest()]
             for path, (data, mode) in sorted(compatibility_inputs.items())]
    raw = json.dumps({'schema': 1, 'family': family, 'files': files}, separators=(',', ':')).encode('ascii')
    marker = {'schema': 1, 'family': family, 'compatibility': hashlib.sha256(raw).hexdigest(),
              'factory_sha256': hashlib.sha256(payload[factory][0]).hexdigest()}
    payload[shared+'core-compatibility.json'] = (
        (json.dumps(marker, sort_keys=True, separators=(',', ':'))+'\n').encode('ascii'), 0o644)


def add_lua_factory_resources(payload):
    """opkg protects owner edits; postinst advances only verified old stock."""
    conffiles = []
    prefix = 'opt/etc/nfqws2/lua/'
    for name, value in list(payload.items()):
        if name.startswith(prefix) and name.endswith('.lua'):
            payload['opt/share/nfqws2-asus/factory/lua/'+name[len(prefix):]] = value
            conffiles.append('/'+name+'\n')
    return ''.join(sorted(conffiles))


def build_one(cache, output, offline, arch, build_number=None, web_dist=None, *, local_strategy_picker=False):
    target = TARGETS[arch]
    nfq = asset(target['engine_asset'], cache, offline)
    core = {}
    for name, content in nfq.items():
        if name == 'opt/usr/bin/nfqws2' or name.startswith(('opt/etc/nfqws2/lua/', 'opt/etc/nfqws2/blobs/', 'opt/etc/nfqws2/lists/')):
            if name.endswith('.lua.gz'):
                name, content = name[:-3], gzip.decompress(content)
            if name.startswith('opt/etc/nfqws2/lists/'):
                name += '.notactive'
            if name.startswith('opt/etc/nfqws2/blobs/'):
                name = name.replace('opt/etc/nfqws2/blobs/', 'opt/share/nfqws2-asus/defaults/blobs/', 1)
            core[name] = content, 0o755 if '/bin/' in name else 0o644
    release = engine_release.read(cache)
    engine = release['engine/arm64' if arch == 'aarch64-3.10' else 'engine/arm']
    engine = prepare_engine(engine, target)
    for name, raw in release.items():
        if name.startswith('lua/'):
            core['opt/etc/nfqws2/'+name] = raw, 0o644
    validate_elf(engine, target, 'engine')
    core['opt/usr/bin/nfqws2'] = engine, 0o755
    core['opt/etc/nfqws2/lua/local-guarded-ts.lua'] = local('asus/lua/local-guarded-ts.lua')
    core['opt/etc/nfqws2/lua/local-tls13-stun.lua'] = local('asus/lua/local-tls13-stun.lua')
    core['opt/etc/nfqws2/lua/local-flowseal-compat.lua'] = local('asus/lua/local-flowseal-compat.lua')
    if local_strategy_picker:
        core['opt/etc/nfqws2/lua/community-orchestrator.lua'] = local('asus/lua/community-orchestrator.lua')
        core['opt/lib/nfqws2-asus/orchestrator-cli.php'] = local('asus/orchestrator-cli.php')
        core.update(public_payload.strategy_automation_payload('asus-entware'))
        media=runpy.run_path(str(ROOT/'webui/orchestrator_media.py'))['payload']
        core.update(media(arch,'opt/lib/nfqws2-asus/orchestrator-media','opt/libexec/nfqws2-asus/orchestrator-media'))
    conffiles = add_lua_factory_resources(core)
    core['opt/lib/nfqws2-asus/lua-upgrade.php'] = local('asus/lua-upgrade.php')
    blob_bundle.add_bundle(core, 'opt/share/nfqws2-asus', 'opt/share/nfqws2-asus/defaults')
    list_pins = blob_bundle.add_module_resources(
        core, 'opt/share/nfqws2-asus/factory/lists', 'opt/share/nfqws2-asus/defaults/blobs')
    baseline = {'schema_version': 1, 'package_version': package_version(build_number), 'web_version': WEB_VERSION,
                'engine': {**engine_release.PROVENANCE,
                           'sha256': hashlib.sha256(engine).hexdigest(),
                           'elf_class': engine[4], 'elf_machine': int.from_bytes(engine[18:20], 'little')},
                'resources': {}, 'package_lists': list_pins}
    for resource_name, (resource_data, _) in core.items():
        for kind, directory in [('lua', 'lua'), ('blob', 'blobs')]:
            prefix = ('opt/share/nfqws2-asus/defaults/blobs/' if kind == 'blob' else f'opt/etc/nfqws2/{directory}/')
            if resource_name.startswith(prefix):
                baseline['resources'][kind + '/' + resource_name[len(prefix):]] = {
                    'sha256': hashlib.sha256(resource_data).hexdigest(), 'bytes': len(resource_data)}
    family = target.get('family', arch)
    core.update(ip_health_sockets_payload(cache, offline, family))
    core['opt/lib/nfqws2-asus/target.sh'] = f"ASUS_PACKAGE_ARCH='{family}'\n".encode(), 0o644
    config = (ROOT/'core/etc/nfqws2/nfqws2.conf').read_text()
    config = config.replace('# Provider network interface, e.g. eth3\n'
                            '# You can specify multiple interfaces separated by space, e.g. ISP_INTERFACE="eth3 nwg1"',
                            '# ASUS WAN: ISP_INTERFACE="" selects active WAN interfaces automatically.\n'
                            '# For manual selection, separate interface names with spaces, e.g. ISP_INTERFACE="eth0 ppp0"')
    config = config.replace('ISP_INTERFACE="eth3"', 'ISP_INTERFACE=""').replace('IPV6_ENABLED=1', 'IPV6_ENABLED=0')
    config = re.sub(r'# Keenetic policy name\nPOLICY_NAME=.*?POLICY_EXCLUDE=0',
                    '# ASUS client selection: all, include or exclude\nASUS_CLIENT_MODE="all"\n'
                    '# Space-separated IP addresses or CIDRs\nASUS_CLIENTS4=""\nASUS_CLIENTS6=""', config, flags=re.S)
    core['opt/etc/nfqws2/nfqws2.conf.notactive'] = config.encode(), 0o600
    stock = {'nfqws2.conf': config.encode()}
    for name in ('user.list', 'auto.list', 'exclude.list', 'ipset.list', 'ipset_exclude.list'):
        stock['lists/'+name] = core['opt/etc/nfqws2/lists/'+name+'.notactive'][0]
    baseline['stock_strategy'] = {
        name: {'sha256': hashlib.sha256(raw).hexdigest(), 'bytes': len(raw)} for name, raw in stock.items()
    }
    core['opt/share/nfqws2-asus/report-baseline.json'] = (
        (json.dumps(baseline, sort_keys=True, separators=(',', ':')) + '\n').encode(), 0o644)
    for name in ['guard.sh', 'probe.sh', 'drop.sh', 'stop.sh', 'worker.php', 'cli.php', 'paths.sh']:
        core['opt/lib/nfqws2-asus/dpi/'+name] = local('asus/dpi/'+name)
    if family == 'armv7':
        # Resolve the unified ARM BusyBox while the guardian is still root.
        # The dispatcher cannot read a private opkg.conf after switching to nobody.
        path = 'opt/lib/nfqws2-asus/dpi/paths.sh'
        data, mode = core[path]
        dispatcher = b'bb=/opt/libexec/nfqws2-asus/busybox\n'
        resolved = (b'. /opt/lib/nfqws2-asus/abi.sh || exit 1\n'
                    b'dpi_abi=$(asus_resolve_package_abi armv7) || exit 1\n'
                    b'bb=/opt/libexec/nfqws2-asus/$dpi_abi/busybox\n')
        if data.count(dispatcher) != 1:
            raise RuntimeError('Unexpected DPI BusyBox path')
        core[path] = data.replace(dispatcher, resolved), mode
    core['opt/bin/nfqws2-dpi'] = local('asus/dpi/cli.sh', True)
    core.update(mtproto_payload())
    core.update(dpi_terminal_payload(arch))
    if family == 'armv7':
        legacy_dpi = (ROOT/'asus/dpi/legacy/dpi-detector-armv5te').read_bytes()
        legacy_spec = json.loads((ROOT/'support/dpi-catalog.json').read_text())['artifacts']['armv7-2.6']
        validate_elf(legacy_dpi, target, 'legacy DPI Detector')
        if len(legacy_dpi) != legacy_spec['size'] or hashlib.sha256(legacy_dpi).hexdigest() != legacy_spec['sha256']:
            raise RuntimeError('Unexpected legacy DPI Detector payload')
        # Dormant package data; only the consented installer makes an executable copy.
        core['opt/libexec/nfqws2-asus/optional/dpi-detector-armv5te'] = legacy_dpi, 0o644
    if arch == 'aarch64-3.10':
        dpi_spec = json.loads((ROOT/'support/dpi-catalog.json').read_text())['artifacts'][arch]
        sni_spec = dpi_spec.get('sni_analysis')
        if sni_spec is not None:
            sni_dpi = (ROOT/'asus/dpi/sni/dpi-detector-arm64-sni').read_bytes()
            validate_elf(sni_dpi, target, 'SNI DPI Detector')
            if len(sni_dpi) != sni_spec['size'] or hashlib.sha256(sni_dpi).hexdigest() != sni_spec['sha256']:
                raise RuntimeError('Unexpected SNI DPI Detector payload')
            core['opt/libexec/nfqws2-asus/optional/dpi-detector-arm64-sni'] = sni_dpi, 0o755
    for name in ['worker.sh', 'worker.php', 'cli.php', 'config-worker.sh', 'config-worker.php',
                 'native-state.sh', 'native-common.sh', 'primary-dns.sh', 'recovery.sh',
                 'lifecycle.sh', 'control.sh', 'control.php', 'forwarding.awk', 'hook-edit.awk']:
        core['opt/lib/nfqws2-asus/smartdns/'+name] = local('asus/smartdns/'+name, name.endswith('.sh'))
    core['opt/lib/nfqws2-asus/smartdns/runtime.sh'] = (ROOT / 'asus/smartdns/runtime.sh').read_bytes(), 0o700
    for name in ('link-cli.php','link-supervisor.sh'):
        core['opt/lib/nfqws2-asus/smartdns/'+name] = local('asus/smartdns/'+name, name.endswith('.sh'))
    core.update(release_feature_payload(target))
    tools = {'schema_version': 1}
    for stem in ('live-process-owner', 'stat-proof'):
        helper = core['opt/lib/nfqws2-asus/smartdns/' + stem][0]
        tools[stem.replace('-', '_') + '_sha256'] = hashlib.sha256(helper).hexdigest()
    for stem, manifest in [('dns-probe', 'probes.json'), ('session-owner', 'owners.json')]:
        helper = update_launcher(target, ROOT/'asus/smartdns', stem, manifest)
        core['opt/lib/nfqws2-asus/smartdns/'+stem] = helper
        tools[stem.replace('-', '_')+'_sha256'] = hashlib.sha256(helper[0]).hexdigest()
    tools['dns_probe_ttl'] = True
    core['opt/lib/nfqws2-asus/smartdns/tools.json'] = json.dumps(tools, sort_keys=True).encode(), 0o644
    core['opt/bin/nfqws2-smartdns'] = local('asus/smartdns/cli.sh', True)
    core['opt/bin/nfqws2-smartdns-control'] = local('asus/smartdns/control-cli.sh', True)
    core['opt/etc/init.d/S80nfqws2-smartdns'] = local('asus/smartdns/init.sh', True)
    core['opt/share/nfqws2-asus/smartdns-catalog.json'] = local('support/smartdns-catalog.json')
    for name in ['profile-catalog.schema.json', 'import-addon.schema.json', 'import-addon-catalog.schema.json', 'dpi-catalog.json', 'dpi-profile.json', 'dpi-native-defaults.json', 'dpi-analysis-v2.schema.json', 'dpi-report.schema.json', 'dpi-envelope.schema.json', 'dpi-saved.schema.json', 'strategy.schema.json', 'strategy-v2.schema.json', 'resources.schema.json', 'resources-v2.schema.json', 'dns-share.schema.json', 'share-v4.schema.json', 'share-envelope.schema.json', 'report.schema.json']:
        core['opt/share/nfqws2-asus/'+name] = local('support/'+name)
    core['opt/share/nfqws2-asus/package-manifest.schema.json'] = local('updates/package-manifest.schema.json')
    core['opt/share/nfqws2-asus/update-release-key.pem'] = local('updates/trusted-release-key.pem')
    core['opt/share/nfqws2-asus/profile-catalog-public.pem'] = local('asus/profile-catalog-public.pem')
    core.update({'opt/share/nfqws2-asus/'+name: value for name, value in packaged_catalog.payload(ROOT).items()})
    core['opt/share/nfqws2-asus/technical-channel-public.pem'] = local('technical-channel/technical-channel-public.pem')
    for name in ['worker.php','session.sh','guard.sh']:
        core['opt/lib/nfqws2-asus/technical-channel/'+name] = local('asus/technical-channel/'+name,name.endswith('.sh'))
    core['opt/libexec/nfqws2-asus/update-launch'] = update_launcher(target)
    core['opt/libexec/nfqws2-asus/sockets-launch'] = update_launcher(target, stem='sockets-launch', manifest='sockets-launchers.json', source='opkg-launch.c')
    for name in ['worker.php', 'control.sh']:
        core['opt/lib/nfqws2-asus/ip-health-sockets/'+name] = local('asus/ip-health-sockets/'+name, name == 'control.sh')
    core['opt/libexec/nfqws2-asus/location-launch'] = update_launcher(target, ROOT/'asus/share', 'location-launch')
    for name in ['worker.php', 'worker.sh', 'check.sh', 'lifecycle.sh']:
        core['opt/lib/nfqws2-asus/update/'+name] = local('asus/update/'+name, name in ['worker.sh', 'check.sh'])
    core['opt/share/licenses/nfqws2-asus/dpi-detector-MIT.txt'] = local('support/dpi-detector-MIT.txt')
    core['opt/share/doc/nfqws2-asus/USAGE.md'] = local('docs/USAGE.md')
    core['opt/share/doc/nfqws2-asus/IMPORT.md'] = local('docs/IMPORT.md')
    for name in ['platform.sh', 'lifecycle.sh', 'restart-schedule.sh', 'diagnostics.sh', 'abi.sh', 'compatibility.sh', 'legacy.sh']:
        core['opt/lib/nfqws2-asus/'+name] = local('asus/'+name)
    if family == 'armv7':
        profile = ROOT/'asus/legacy/rt-ac87u-384.13_10'
        module = (profile/'nfnetlink_queue.ko').read_bytes()
        validate_elf(module, target, 'legacy NFQUEUE module')
        if hashlib.sha256(module).hexdigest() != '1e5fd88ebf5830d56f6b151de0c791f02b3c3db0a539490fbf32709add0151ab':
            raise RuntimeError('Legacy NFQUEUE module SHA256 mismatch')
        core['opt/lib/nfqws2-asus/legacy/rt-ac87u-384.13_10/nfnetlink_queue.ko'] = module, 0o644
        for path in sorted(profile.iterdir()):
            if path.is_file() and path.suffix not in ['.ko', '.py']:
                core['opt/share/doc/nfqws2-asus/legacy/rt-ac87u-384.13_10/'+path.name] = path.read_bytes(), 0o644
    args = re.search(r'^_startup_args\(\) \{.*?^\}', (ROOT/'core/etc/init.d/common').read_text(), flags=re.M|re.S)
    if not args:
        raise RuntimeError('Pinned upstream argument function missing')
    # Keep the pinned upstream profile construction, including IPv6 binding.
    startup = args[0]
    tcp_default = '  args="$args $NFQWS_ARGS $NFQWS_EXTRA_ARGS"'
    if startup.count(tcp_default) != 1:
        raise RuntimeError('Pinned TCP strategy insertion point missing')
    startup = startup.replace(tcp_default,
                              '  args="$args ${ASUS_SMARTDNS_LINK_ARGS:-}"\n'+tcp_default)
    if local_strategy_picker:
        startup = public_payload.instrument_strategy_startup(startup,
            '  local args="--user=$USER --qnum=$NFQUEUE_NUM $fastpath_workaround $NFQWS_BASE_ARGS"')
    core['opt/lib/nfqws2-asus/args.sh'] = ('#!/bin/sh\n'+startup+'\n').encode(), 0o644
    core['opt/etc/init.d/S51nfqws2'] = local('asus/S51nfqws2', True)
    for name in ['runtime.sh', 'worker.php', 'monitor.lua', 'dns.lua', 'control.sh']:
        core['opt/lib/nfqws2-asus/ip-health/'+name] = local('ip-health/'+name, name == 'control.sh')
    busybox = asset(target['busybox_asset'], cache, offline)
    validate_elf(busybox['opt/bin/busybox'], target, 'busybox')
    shell_path = '/opt/libexec/nfqws2-asus/busybox'
    if family == 'armv7':
        legacy = asset('busybox_1.36.1-1b_armv7-2.6.ipk', cache, offline)['opt/bin/busybox']
        validate_elf(legacy, target, 'legacy busybox')
        core['opt/libexec/nfqws2-asus/armv7-2.6/busybox'] = legacy, 0o755
        core['opt/libexec/nfqws2-asus/armv7-3.2/busybox'] = busybox['opt/bin/busybox'], 0o755
        core[shell_path[1:]] = runtime_shim(family, 'nfqws2-asus', 'busybox')
    else:
        core[shell_path[1:]] = busybox['opt/bin/busybox'], 0o755
    # Isolate applets from global Entware/POSIX symlinks. In particular, the
    # current Entware busybox preinst requires busybox before first installation.
    for applet in 'awk cat chmod cmp cp cut date find grep head id ip kill ls mkdir mv readlink rm rmdir sed sh sha256sum sleep stat sysctl touch tr uname wc'.split():
        core['opt/lib/nfqws2-asus/bin/'+applet] = (
            f'#!{shell_path} sh\nexec {shell_path} {applet} "$@"\n'.encode(), 0o755)
    licenses(core, 'nfqws2-asus')

    web = web_payload(web_dist, local_strategy_picker=local_strategy_picker)
    light = asset(target['lighttpd_asset'], cache, offline)
    cgi = asset(target['mod_cgi_asset'], cache, offline)
    validate_elf(light['opt/sbin/lighttpd'], target, 'lighttpd')
    validate_elf(cgi['opt/lib/lighttpd/mod_cgi.so'], target, 'mod_cgi')
    if family == 'armv7':
        legacy_light = asset('lighttpd_1.4.71-1_armv7-2.6.ipk', cache, offline)['opt/sbin/lighttpd']
        legacy_cgi = asset('lighttpd-mod-cgi_1.4.71-1_armv7-2.6.ipk', cache, offline)['opt/lib/lighttpd/mod_cgi.so']
        validate_elf(legacy_light, target, 'legacy lighttpd')
        validate_elf(legacy_cgi, target, 'legacy mod_cgi')
        for abi, elf, module in [('armv7-2.6', legacy_light, legacy_cgi),
                                  ('armv7-3.2', light['opt/sbin/lighttpd'], cgi['opt/lib/lighttpd/mod_cgi.so'])]:
            web[f'opt/libexec/nfqws-asus-web/{abi}/lighttpd'] = elf, 0o755
            web[f'opt/lib/nfqws-asus-web/lighttpd/{abi}/mod_cgi.so'] = module, 0o644
        web['opt/libexec/nfqws-asus-web/lighttpd'] = runtime_shim(family, 'nfqws-asus-web', 'lighttpd')
    else:
        web['opt/libexec/nfqws-asus-web/lighttpd'] = light['opt/sbin/lighttpd'], 0o755
        web['opt/lib/nfqws-asus-web/lighttpd/mod_cgi.so'] = cgi['opt/lib/lighttpd/mod_cgi.so'], 0o644
    # mod_rewrite and mod_setenv are compiled into this pinned Entware binary.
    for name in ['web-lib.sh', 'php-cgi.sh']:
        web['opt/lib/nfqws-asus-web/'+name] = local('asus/'+name, name == 'php-cgi.sh')
    web['opt/etc/init.d/S81nfqws-asus-web'] = local('asus/S81nfqws-asus-web', True)
    web['opt/etc/nfqws-asus-web/auth.json'] = (ROOT/'asus/web-auth.json').read_bytes(), 0o600
    web['opt/etc/nfqws-asus-web/support-relay.json'] = (ROOT/'asus/support-relay.json').read_bytes(), 0o600
    web['opt/share/nfqws2-asus/support-relay-default.json'] = (ROOT/'asus/support-relay.json').read_bytes(), 0o644
    licenses(web, 'nfqws-asus-web')
    # Preserve notices from bundled frontend dependencies, including nested ones.
    notices = []
    modules = ROOT/'webui/web/node_modules'
    for p in sorted(modules.rglob('*')):
        if p.is_file() and p.name.lower().split('.')[0] in ['license', 'licence', 'notice', 'copying']:
            notices.append(str(p.relative_to(modules))+'\n'+p.read_text(errors='replace'))
    if not notices:
        raise RuntimeError('Frontend dependency license files are missing; install with the lockfile first')
    web['opt/share/licenses/nfqws-asus-web/frontend-notices.txt'] = '\n\n'.join(notices).encode(), 0o644
    output.mkdir(parents=True, exist_ok=True)
    overlap = core.keys() & web.keys()
    if overlap:
        raise RuntimeError(f'Overlapping core/web payload: {sorted(overlap)}')
    payload = {**core, **web}
    public_payload.add_strategy_package_inputs(
        payload, 'opt/share/nfqws-asus-web', 'opt/share/nfqws2-asus',
        'opt/share/nfqws2-asus/factory/lua', build_number if build_number is not None else (ROOT/'BUILD_NUMBER').read_text(),
        local_strategy_picker=local_strategy_picker,
    )
    if local_strategy_picker:
        public_payload.add_orchestrator_pool(payload, 'opt/share/nfqws-asus-web', 'opt/share/nfqws2-asus',
            'opt/share/nfqws2-asus/factory/lua', build_number if build_number is not None else (ROOT/'BUILD_NUMBER').read_text())
    payload = device_profiles.integrate(payload, 'asus-entware', ROOT / 'asus/device-profiles')
    if arch == 'aarch64-3.10':
        add_core_component_payload(payload)
        add_panel_static_payload(payload, arch)
    package(output, 'nfqws2-asus', package_version(build_number),
            'iptables, flock, php8-cgi, php8-mod-session, php8-mod-openssl, ca-bundle, libc, libssp, librt, libpthread, libpcre2, libnettle',
            'nfqws2-keenetic, nfqws-keenetic, tpws-keenetic, nfqws-keenetic-web, nfqws-asus-web',
            payload, 'unified', conffiles+'/opt/etc/nfqws-asus-web/auth.json\n/opt/etc/nfqws-asus-web/support-relay.json\n',
            target['opkg_arch'], target.get('filename_arch', arch), family)



def build(cache, output, offline, architectures=None, build_number=None, web_dist=None, *, local_strategy_picker=False):
    package_version(build_number)  # Reject invalid identity before producing either IPK.
    targets = list(architectures or TARGETS)
    for arch in targets:
        build_one(cache, output, offline, arch, build_number, web_dist,
                  local_strategy_picker=local_strategy_picker)
    (output/'SHA256SUMS').write_text(''.join(hashlib.sha256(p.read_bytes()).hexdigest()+'  '+p.name+'\n'
                                          for p in sorted(output.glob('*.ipk'))))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cache', type=Path, default=ROOT/'.work/downloads')
    parser.add_argument('--output', type=Path, default=ROOT/'dist')
    parser.add_argument('--offline', action='store_true')
    parser.add_argument('--arch', action='append', choices=sorted(TARGETS))
    parser.add_argument('--build-number', help='Explicit release build number; defaults to BUILD_NUMBER')
    parser.add_argument('--web-dist', type=Path, help='Production frontend directory for this package')
    parser.add_argument('--local-strategy-picker', '--strategy-tools-beta', action='store_true',
                        help='Include the beta strategy picker and orchestrator on ASUS')
    cli = parser.parse_args()
    build(cli.cache.resolve(), cli.output.resolve(), cli.offline, cli.arch, cli.build_number, cli.web_dist,
          local_strategy_picker=cli.local_strategy_picker)
