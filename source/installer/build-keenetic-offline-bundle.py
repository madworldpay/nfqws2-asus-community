#!/usr/bin/env python3
"""Package the signed Keenetic and Netcraze update for offline installation."""

import argparse
import gzip
import hashlib
import io
import os
from pathlib import Path
import re
import subprocess
import tarfile
import tempfile


HERE = Path(__file__).resolve().parent
RELEASE_KEY = HERE.parent / 'project/updates/trusted-release-key.pem'
ARCHITECTURES = {'aarch64-3.10', 'mips-3.4', 'mipsel-3.4'}
MANIFEST = 'keenetic-pairs.tsv'
STOCK_PART = r'(?:0|[1-9][0-9]{0,5})'
STOCK = rf'({STOCK_PART}(?:\.{STOCK_PART}){{2}})'
ORDER = r'([1-9][0-9]{0,8})-([1-9][0-9]{0,8})'
PANEL = re.compile(rf'{STOCK}\+b{ORDER}')
CORE = re.compile(rf'{STOCK}\+community{ORDER}')
DIGEST = re.compile(r'[0-9a-f]{64}')
MAX_IPK = 32 * 1024 * 1024
INSTALL_FILES = ('install.sh', 'keenetic-offline-install.sh', 'keenetic-offline-apply.php')


def read_file(path, limit):
    if path.is_symlink() or not path.is_file():
        raise ValueError(f'Expected a regular file: {path}')
    with path.open('rb') as source:
        data = source.read(limit + 1)
    if not 0 < len(data) <= limit:
        raise ValueError(f'Unexpected file size: {path}')
    return data


def package_order(version, pattern):
    match = pattern.fullmatch(version)
    if not match or len(version) > 40:
        raise ValueError(f'Unsupported package version: {version}')
    stock = tuple(map(int, match[1].split('.')))
    return stock, (int(match[2]), int(match[3]))


def verified_release(directory, verify_dir):
    manifest = read_file(directory / MANIFEST, 1024)
    signature = read_file(directory / (MANIFEST + '.sig'), 384)
    if len(signature) != 384:
        raise ValueError(f'Unexpected signature size: {directory}')
    manifest_path = verify_dir / MANIFEST
    signature_path = verify_dir / (MANIFEST + '.sig')
    manifest_path.write_bytes(manifest)
    signature_path.write_bytes(signature)
    result = subprocess.run(
        ['openssl', 'dgst', '-sha256', '-verify', str(RELEASE_KEY), '-signature',
         str(signature_path), str(manifest_path)], capture_output=True, check=False,
    )
    if result.returncode:
        raise ValueError(f'Release signature verification failed: {directory}')

    if not manifest.endswith(b'\n'):
        raise ValueError(f'Missing final newline in signed manifest: {directory}')
    rows = {}
    versions = set()
    for line in manifest[:-1].decode('ascii').split('\n'):
        fields = line.split('\t')
        if len(fields) != 5:
            raise ValueError(f'Invalid signed package row: {directory}')
        arch, core, core_hash, panel, panel_hash = fields
        stock, panel_order = package_order(panel, PANEL)
        core_stock, core_order = package_order(core, CORE)
        if (arch not in ARCHITECTURES or arch in rows or stock != core_stock or stock < (1, 5, 2)
                or panel_order < (112, 5) or core_order < (112, 1) or core_order[0] > panel_order[0]
                or core_hash == panel_hash or not DIGEST.fullmatch(core_hash) or not DIGEST.fullmatch(panel_hash)):
            raise ValueError(f'Invalid signed package row: {directory}')
        versions.add((core, panel, stock, core_order, panel_order))
        rows[arch] = {
            f'nfqws2-keenetic_{core}_{arch}.ipk': core_hash,
            f'nfqws2-keenetic-community_{panel}_{arch}.ipk': panel_hash,
        }
    if rows.keys() != ARCHITECTURES or len(versions) != 1:
        raise ValueError(f'Incomplete signed architecture matrix: {directory}')

    archives = {}
    for row in rows.values():
        for name, digest in row.items():
            data = read_file(directory / name, MAX_IPK)
            if hashlib.sha256(data).hexdigest() != digest:
                raise ValueError(f'Archive does not match the signed release: {name}')
            archives[name] = data
    core, panel, stock, core_order, panel_order = versions.pop()
    return core, panel, stock, core_order, panel_order, manifest, signature, archives


def write_bundle(destination, prefix, files, *, private_members=False):
    directory_mode, file_mode = (0o700, 0o600) if private_members else (0o755, 0o644)
    temporary = None
    try:
        with tempfile.NamedTemporaryFile(dir=destination.parent, delete=False) as output:
            temporary = Path(output.name)
            with gzip.GzipFile(filename='', fileobj=output, mode='wb', mtime=0) as compressed:
                with tarfile.open(fileobj=compressed, mode='w', format=tarfile.USTAR_FORMAT) as archive:
                    directory = tarfile.TarInfo(prefix)
                    directory.type = tarfile.DIRTYPE
                    directory.mode = directory_mode
                    archive.addfile(directory)
                    for name, data in sorted(files.items()):
                        member = tarfile.TarInfo(f'{prefix}/{name}')
                        member.mode = file_mode
                        member.size = len(data)
                        archive.addfile(member, io.BytesIO(data))
        temporary.chmod(0o644)
        os.link(temporary, destination)
    finally:
        if temporary is not None:
            temporary.unlink()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--candidate', type=Path, required=True, help='signed candidate assets')
    parser.add_argument('--rollback', type=Path, required=True, help='exact signed previous release assets')
    parser.add_argument('--output', type=Path, required=True, help='directory for the offline archive')
    parser.add_argument('--architecture', choices=sorted(ARCHITECTURES),
                        help='Entware architecture to package; omit for the legacy combined archive')
    args = parser.parse_args()
    with tempfile.TemporaryDirectory() as temporary:
        verify_dir = Path(temporary)
        core, panel, stock, core_order, panel_order, manifest, signature, packages = verified_release(args.candidate, verify_dir)
        old_core, old_panel, old_stock, old_core_order, old_panel_order, old_manifest, old_signature, old_packages = verified_release(args.rollback, verify_dir)
    build = panel_order[0]
    if build > 128 and args.architecture not in ('aarch64-3.10', 'mipsel-3.4'):
        raise ValueError('This release requires a supported architecture-specific archive')
    if build <= old_panel_order[0] or stock < old_stock or core_order < old_core_order:
        raise ValueError('The candidate must advance the panel build without downgrading the provider or core')
    for name in packages.keys() & old_packages.keys():
        if packages[name] != old_packages[name]:
            raise ValueError(f'One package name refers to different archives: {name}')

    files = packages | old_packages
    if args.architecture:
        suffix = f'_{args.architecture}.ipk'
        files = {name: data for name, data in files.items() if name.endswith(suffix)}
    for name in INSTALL_FILES:
        files[name] = read_file(HERE / name, 8 * 1024 * 1024)
    files.update({MANIFEST: manifest, MANIFEST + '.sig': signature,
                  'rollback-' + MANIFEST: old_manifest, 'rollback-' + MANIFEST + '.sig': old_signature})
    instructions = read_file(HERE / 'KEENETIC-OFFLINE.md', 8192).decode('utf-8')
    prefix = f'nfqws2-keenetic-netcraze-build{build}-offline'
    if args.architecture:
        prefix += f'_{args.architecture}'
        architecture_ru = f'Этот архив предназначен для архитектуры Entware `{args.architecture}`.'
        architecture_en = f'This archive is for the `{args.architecture}` Entware architecture.'
    else:
        architecture_ru = 'Архитектуру `aarch64-3.10`, `mips-3.4` или `mipsel-3.4` установщик определит сам.'
        architecture_en = 'The installer selects `aarch64-3.10`, `mips-3.4` or `mipsel-3.4` automatically.'
    files['README.md'] = (instructions.replace('@BUNDLE_STEM@', prefix).replace('@PANEL@', panel)
                         .replace('@CORE@', core).replace('@PREVIOUS_PANEL@', old_panel)
                         .replace('@PREVIOUS_CORE@', old_core).replace('@ARCHITECTURE_RU@', architecture_ru)
                         .replace('@ARCHITECTURE_EN@', architecture_en).encode())
    args.output.mkdir(parents=True, exist_ok=True)
    destination = args.output / (prefix + '.tar.gz')
    write_bundle(destination, prefix, files, private_members=args.architecture is not None)
    with destination.open('rb') as artifact:
        print(f'{hashlib.file_digest(artifact, "sha256").hexdigest()}  {destination.name}')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError) as error:
        raise SystemExit(f'Cannot create offline bundle: {error}') from error
