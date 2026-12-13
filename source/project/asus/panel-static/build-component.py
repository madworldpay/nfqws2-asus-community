#!/usr/bin/env python3
"""Build a static-panel component for an existing ASUS AArch64 IPK."""
import argparse
import hashlib
from html.parser import HTMLParser
import io
import json
from pathlib import Path
import re
import stat
import tarfile
from urllib.parse import urlsplit

from route import ASSET_LEAF


WEB = 'opt/share/nfqws-asus-web/'
PIN = 'opt/share/nfqws2-asus/panel-backend.sha256'
ARCHITECTURE = 'aarch64-3.10'
INDEX_LIMIT = 16384
ASSET_LIMIT = 8388608
FILE_LIMIT = 128


def digest(data):
    return hashlib.sha256(data).hexdigest()


def member_bytes(archive, member, limit):
    if not member.isfile() or not 1 <= member.size <= limit:
        raise ValueError(f'Invalid regular file {member.name}')
    with archive.extractfile(member) as source:
        data = source.read()
    if len(data) != member.size:
        raise ValueError(f'Truncated file {member.name}')
    return data


def local_bytes(path, limit):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or not 1 <= info.st_size <= limit:
        raise ValueError(f'Invalid regular file {path}')
    with path.open('rb') as source:
        data = source.read(limit + 1)
    if len(data) != info.st_size:
        raise ValueError(f'File changed during read: {path}')
    return data


class IndexAssets(HTMLParser):
    def __init__(self):
        super().__init__()
        self.names = set()

    def handle_starttag(self, tag, attrs):
        for attr, value in attrs:
            if attr not in ('href', 'src') or value is None:
                continue
            url = urlsplit(value)
            path = url.path.removeprefix('./').removeprefix('/')
            if not url.scheme and not url.netloc and path.startswith('assets/'):
                self.names.add(path.removeprefix('assets/'))


def dist_files(dist, factory, revision):
    assets = dist/'assets'
    for path in (dist, assets):
        if not stat.S_ISDIR(path.lstat().st_mode):
            raise ValueError(f'Invalid directory {path}')
    index = local_bytes(dist/'index.html', INDEX_LIMIT).decode('utf-8')
    if revision is not None:
        root = re.search(r'<html(?=[\s>])[^>]*>', index, re.I)
        if root is None or 'data-panel-revision' in root[0].lower():
            raise ValueError('Expected an HTML root without a panel revision')
        index = index[:root.end()-1] + f' data-panel-revision="{revision}"' + index[root.end()-1:]
    files = {'index.html': index.encode('utf-8')}
    for path in assets.iterdir():
        name = path.name
        if len(files) >= FILE_LIMIT or re.fullmatch(ASSET_LEAF, name) is None:
            raise ValueError(f'Invalid compiled asset name or asset count: {name}')
        raw = local_bytes(path, ASSET_LIMIT)
        if name in factory and raw != factory[name]:
            raise ValueError(f'Compiled asset conflicts with the base package: {name}')
        files[name] = raw
    html = IndexAssets()
    html.feed(index)
    html.close()
    if (len(files['index.html']) > INDEX_LIMIT or not html.names
            or not html.names.issubset(files)):
        raise ValueError('Invalid index size or missing compiled entry assets')
    return files


def component(package, dist=None, revision=None):
    with tarfile.open(fileobj=io.BytesIO(package), mode='r:gz') as archive:
        members = archive.getmembers()
        if sorted(row.name for row in members) != ['control.tar.gz', 'data.tar.gz', 'debian-binary']:
            raise ValueError('Invalid ASUS package layout')
        control = member_bytes(archive, archive.getmember('control.tar.gz'), 1048576)
        data = member_bytes(archive, archive.getmember('data.tar.gz'), 67108864)

    with tarfile.open(fileobj=io.BytesIO(control), mode='r:gz') as archive:
        control = member_bytes(archive, archive.getmember('control'), 16384).decode('utf-8')
    version = re.search(r'^Version: [0-9]+\.[0-9]+\.[0-9]+-asus[0-9]+\+b([1-9][0-9]{0,9})$', control, re.M)
    if ('Package: nfqws2-asus' not in control.splitlines()
            or f'Architecture: {ARCHITECTURE}' not in control.splitlines() or version is None):
        raise ValueError('Expected an ASUS AArch64 package')

    files = {}
    with tarfile.open(fileobj=io.BytesIO(data), mode='r:gz') as archive:
        members = archive.getmembers()
        by_name = {row.name: row for row in members}
        if len(by_name) != len(members) or PIN not in by_name or WEB+'index.html' not in by_name:
            raise ValueError('Missing or ambiguous panel files')
        pin = member_bytes(archive, by_name[PIN], 65).decode('ascii').removesuffix('\n')
        if not re.fullmatch(r'[a-f0-9]{64}', pin):
            raise ValueError('Invalid backend fingerprint')
        files['index.html'] = member_bytes(archive, by_name[WEB+'index.html'], INDEX_LIMIT)
        for path, row in by_name.items():
            if not path.startswith(WEB+'assets/'):
                continue
            name = path.removeprefix(WEB+'assets/')
            if not re.fullmatch(ASSET_LEAF, name) or len(files) >= FILE_LIMIT:
                raise ValueError('Invalid bundled asset name or asset count')
            files[name] = member_bytes(archive, row, ASSET_LIMIT)

    if len(files) < 2:
        raise ValueError('Missing panel assets')
    if revision is not None and (dist is None or not re.fullmatch(
            rf'{version[1]}-(?:[2-9]|[1-9][0-9]{{1,8}})', revision)):
        raise ValueError(f'Expected a named revision of Build {version[1]} and a compiled dist')
    if dist is not None:
        files = dist_files(dist, files, revision)
    manifest = {
        'schema': 1,
        'arch': ARCHITECTURE,
        'build': int(version[1]),
        'package_sha256': digest(package),
        'compatible_payload': pin,
        'files': {name: {'sha256': digest(raw), 'size': len(raw)} for name, raw in files.items()},
    }
    return (json.dumps(manifest, separators=(',', ':'), sort_keys=True)+'\n').encode('ascii'), files


def write_component(output, manifest, files):
    output.mkdir(mode=0o700)
    payload = output/'payload'
    payload.mkdir(mode=0o700)
    entries = {output/'manifest.json': manifest, **{payload/name: raw for name, raw in files.items()}}
    for path, body in entries.items():
        with path.open('xb') as destination:
            destination.write(body)
        path.chmod(0o600)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('ipk', type=Path)
    parser.add_argument('output', type=Path)
    parser.add_argument('--dist', type=Path, help='Compiled frontend to use with the existing base IPK')
    parser.add_argument('--revision', help='Display label such as 116-2 for a compiled frontend')
    args = parser.parse_args()
    raw, payload = component(args.ipk.read_bytes(), args.dist, args.revision)
    write_component(args.output, raw, payload)
    print(digest(raw))
