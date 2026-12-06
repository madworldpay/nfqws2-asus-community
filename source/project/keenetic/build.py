#!/usr/bin/env python3
"""Build an Entware companion to the vendor's core and web server."""
import argparse
import gzip
import hashlib
import importlib.util
import io
import json
from pathlib import Path
import re
import tarfile

HERE = Path(__file__).resolve().parent
PROJECT = HERE.parent
PACKAGE = 'nfqws2-keenetic-community'
CORE_PACKAGE = 'nfqws2-keenetic'
STOCK_VERSION = '1.5.2'
STOCK_COMMIT = '648e65a77e1cb593312048ae07fd5e8c43889838'
PACKAGE_REVISION = 5
# A panel-only rebuild must not relabel the same core at a new version.
CORE_GENERATION = 112
CORE_VERSION = f'{STOCK_VERSION}+community{CORE_GENERATION}-1'
CORE_SHA256 = {
    'aarch64-3.10': '5909d3e13c737c2e58f17127b85e5a84cd5195a1dcdc7a870bcb3372912d89c4',
    'mips-3.4': '5bbe30407e171a12ea2b64168a5f43145a3d5752feebb74510d3500824b97be1',
    'mipsel-3.4': '099af808a5faa0d04bc0d08c8bf0042f42d17241ea8c93431d42864e812aaff5',
}
BRIDGE_STOCK_VERSION = '1.3.3'
BRIDGE_REVISION = 3
BRIDGE_CORE_VERSION = '1.3.3+community108-1'
BRIDGE_CORE_SHA256 = {
    'aarch64-3.10': 'fb7727993b9b8be1ae78ad02a89927f11a1b915bc0f9ce063e728d206945e13f',
    'mips-3.4': '1439875f2fcfc8231c5741f880402e6205053f7a80f1b82de9645590d2cffd11',
    'mipsel-3.4': '1e09b97229d3de0394fed08b9be48d77c3466a5ef4e4a15069ed340207b35af7',
}
WEB_STOCK = 'nfqws-keenetic-web_3.0.24_all_entware.ipk'
WEB_SHA = '767b7003db0057d1d46513dcdd6c8c87dc666732a2f7b8c6d756b15cd7900565'
TARGETS = {
    'aarch64-3.10': ('arm64', '7d8713cddb77a9ceee753b07b392bcdc9c3e8f55c29dc3fe7d49e27a3f78c7ce'),
    'mips-3.4': ('mips', 'd5957e565273c52b68f8218f2de3cbbdaa64913033fb72f8a7ff71a46c54e431'),
    'mipsel-3.4': ('mipsel', '74bb24e3ce9c47e327fb1d243aa770d0a89788aea3f9f44de19829c5d3c49812'),
}
WEB = 'opt/share/nfqws-asus-web'
PUBLIC = 'opt/share/www/nfqws/nfqws-community'
LIB = 'opt/lib/nfqws2-asus'
SHARE = 'opt/share/nfqws2-asus'
SHARED_DIRS = {'opt','opt/usr','opt/usr/bin','opt/etc','opt/etc/nfqws2','opt/etc/nfqws2/lua',
               'opt/lib','opt/libexec','opt/share','opt/share/licenses','opt/share/www','opt/share/www/nfqws'}
CORE_BINARY = 'opt/usr/bin/nfqws2'
CORE_CONFIG = 'opt/etc/nfqws2/'
spec = importlib.util.spec_from_file_location('community_entware', PROJECT/'asus/build.py')
entware = importlib.util.module_from_spec(spec)
spec.loader.exec_module(entware)


def digest(data):
    return hashlib.sha256(data).hexdigest()


# Full artwork and prebuilt compact copies are pinned; final panels retain full artwork.
BRIDGE_ARTWORK = {'export-e9a226cd.png': ('57fe7e7696ee3638b487a11168a88ea05b0d4c2596ca0afce551a41014e9d9a4', '97f6af67990c187d176eb2242726ef1c8f92cdaa2f30d3d5f89e4befa86c9ace'), 'import-937c2946.png': ('892eeb1e98e6764ef69c52af1eef585c7059e9533e945109b02e46d90fe33224', 'c9878f7c2cf407f117aa8bd1aae9b19b3f3b5196a4c6709da6c544481c50e992'), 'rabbit-respect-once.gif': ('72835fe9b34e1ccf1da5b81d00262c8666638f9656380d12953081aa2efd839e', 'aa16c7762c7f9faede115cb4e17b20a02f24596d7833c390fb2e757d83dce349')}

def select_bridge_artwork(files, bridge):
    result = dict(files)
    if not bridge:
        return result
    for name, (source_sha, compact_sha) in BRIDGE_ARTWORK.items():
        path = PUBLIC + '/community/' + name
        original = files.get(path)
        if original is None or digest(original[0]) != source_sha:
            raise ValueError('Bridge artwork source mismatch: ' + name)
        compact = HERE / 'bridge-artwork' / name
        if compact.is_symlink() or not compact.is_file():
            raise ValueError('Bridge artwork copy mismatch: ' + name)
        raw = compact.read_bytes()
        if digest(raw) != compact_sha:
            raise ValueError('Bridge artwork copy mismatch: ' + name)
        result[path] = raw, original[1]
    return result


def document(value):
    return (json.dumps(value, sort_keys=True, separators=(',', ':'))+'\n').encode(), 0o644


def tar_contents(raw):
    files, directories = {}, set()
    with tarfile.open(fileobj=io.BytesIO(raw), mode='r:gz') as archive:
        for member in archive:
            name = member.name.removeprefix('./')
            if member.isdir():
                if name != '.':
                    directories.add(name)
            elif member.isfile() and name not in files:
                files[name] = archive.extractfile(member).read(), member.mode
            else:
                raise ValueError('Unexpected vendor archive member: '+name)
    return files, directories


def vendor_package(path, checksum):
    raw = path.read_bytes()
    if digest(raw) != checksum:
        raise ValueError('Unexpected vendor package: '+path.name)
    outer, directories = tar_contents(raw)
    if directories or set(outer) != {'debian-binary', 'control.tar.gz', 'data.tar.gz'}:
        raise ValueError('Unexpected vendor IPK layout: '+path.name)
    if outer['debian-binary'][0] != b'2.0\n':
        raise ValueError('Unexpected vendor IPK version: '+path.name)
    controls, _ = tar_contents(outer['control.tar.gz'][0])
    files, directories = tar_contents(outer['data.tar.gz'][0])
    return controls, files, directories


def ipk(controls, files, *, omit_directories):
    return entware.compressed_tar({
        'debian-binary': (b'2.0\n', 0o644),
        'control.tar.gz': (entware.compressed_tar(controls), 0o644),
        'data.tar.gz': (entware.compressed_tar(files, omit_directories=omit_directories), 0o644),
    })


def core_package(cache, arch, checksum, engine, binary):
    template = cache/f'{CORE_PACKAGE}_{STOCK_VERSION}_{arch}.ipk'
    controls, files, directories = vendor_package(template, checksum)
    control, mode = controls['control']
    lines = control.splitlines()
    old_version = b'Version: '+STOCK_VERSION.encode()
    for field in (b'Package: '+CORE_PACKAGE.encode(), old_version, b'Architecture: '+arch.encode()):
        if lines.count(field) != 1:
            raise ValueError('Unexpected vendor core metadata: '+field.decode())
    control = control.replace(old_version+b'\n', b'Version: '+CORE_VERSION.encode()+b'\n', 1)
    control = control.replace(b'Description: ', b'Maintainer: NFQWS2 Community\nDescription: ', 1)
    controls = {'control': (control, mode), 'conffiles': controls['conffiles']}

    # Preserve the original service shell and defaults. These compressed Lua
    # paths belong to the engine package as a set and share the engine pin.
    lua = {CORE_CONFIG+name+'.gz': raw for name, raw in engine.items() if name.startswith('lua/')}
    if set(lua) != {path for path in files if path.startswith(CORE_CONFIG+'lua/')}:
        raise ValueError('Engine and vendor core Lua paths differ')
    files[CORE_BINARY] = binary, files[CORE_BINARY][1]
    for path, raw in lua.items():
        compressed, mode = files[path]
        if gzip.decompress(compressed) != raw:
            files[path] = gzip.compress(raw, mtime=0), mode

    # Entware opkg needs the existing parents when directory entries are
    # omitted. Create only missing parents and retain live owner and mode.
    preinst, mode = entware.local('keenetic/core-preinst', True)
    marker = b'@CORE_DIRECTORIES@'
    if preinst.count(marker) != 1 or 'opt' not in directories:
        raise ValueError('Unexpected vendor core directory template')
    subdirs = sorted(directories-{'opt'})
    component = r'[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*'
    if any(re.fullmatch(rf'opt(?:/{component})+', name) is None for name in subdirs):
        raise ValueError('Unexpected vendor core directory path')
    relative_dirs = [name.removeprefix('opt/') for name in subdirs]
    controls['preinst'] = preinst.replace(marker, ' '.join(relative_dirs).encode()), mode
    controls['prerm'] = entware.local('keenetic/core-prerm', True)
    # Replace vendor hooks explicitly. Service restoration is owned by the
    # update transaction, and package removal never prompts to delete data.
    controls['postinst'] = controls['postrm'] = b'#!/bin/sh\nexit 0\n', 0o755
    package = ipk(controls, files, omit_directories=directories)
    if digest(package) != CORE_SHA256[arch]:
        raise ValueError('Published Keenetic core changed: '+arch)
    return files, package


def panel(dist):
    files = entware.web_payload(dist)
    if b'<base href="/nfqws-community/">' not in files[WEB+'/index.html'][0]:
        raise ValueError('Build the frontend with --base=/nfqws-community/')
    result = {}
    for path, value in files.items():
        name = path.removeprefix(WEB+'/')
        # Internal PHP and trust records live outside the stock document root.
        if name.endswith('.php') or name.startswith(('vendor-idna/', 'zapret2-pack/')):
            result[path] = value
        elif not name.startswith('vendor-'):
            result[PUBLIC+'/'+name] = value
        if name in ('strategy-picker/index.html','strategy-picker/picker.css','strategy-picker/picker.js'):
            result[path] = value
    # Keep a neutral title before loading the name reported by the firmware.
    for name in ('index.html', 'strategy-picker/index.html'):
        path = PUBLIC+'/'+name
        page, mode = result[path]
        if b'NFQWS2 ASUS' not in page or page.count(b'</head>') != 1:
            raise ValueError('Missing panel title: '+name)
        page = page.replace(b'NFQWS2 ASUS', 'NFQWS2 · Keenetic / Netcraze'.encode())
        page = page.replace(b'<html ', b'<html data-router-brand="Keenetic / Netcraze" ', 1)
        # The picker is served both as a file and through index.php?strategy-picker=1.
        page = page.replace(b'</head>', b'<script src="/nfqws-community/brand.php"></script></head>')
        if name.startswith('strategy-picker/'):
            page = page.replace(b'<a href="../">', b'<a href="../" data-panel-home>', 1)
            result[WEB+'/'+name] = page, mode
        result[path] = page, mode
    result[PUBLIC+'/index.php'] = (HERE/'web-entry.php').read_bytes(), 0o644
    result[PUBLIC+'/brand.php'] = (HERE/'brand.php').read_bytes(), 0o644
    result[WEB+'/keenetic-stock.php'] = (HERE/'stock.php').read_bytes(), 0o644
    result[WEB+'/keenetic-smartdns.php'] = (HERE/'smartdns.php').read_bytes(), 0o644
    result[LIB+'/keenetic-pair-service.sh'] = entware.local('keenetic/pair-service.sh', True)
    result[WEB+'/platform-profile.json'] = (b'{"schema_version":1,"platform":"keenetic-entware"}\n', 0o644)
    manifest = json.loads(files[WEB+'/manifest.json'][0])
    manifest.update(name='NFQWS2 · Keenetic / Netcraze', short_name='NFQWS2', start_url='/nfqws-community/')
    for icon in manifest['icons']:
        icon['src'] = icon['src'].lstrip('/')
    result[PUBLIC+'/manifest.json'] = document(manifest)
    for brand in ('Keenetic', 'Netcraze'):
        result[PUBLIC+'/manifest-'+brand.lower()+'.json'] = document({**manifest, 'name': 'NFQWS2 · '+brand})
    for name in ('library','paths','queues','plan','transaction'):
        leaf='device-profiles-'+name+'.php'
        result[WEB+'/'+leaf] = entware.local('experimental/device-profiles/'+leaf)
    result[LIB+'/config.php'] = entware.local('openwrt/config.php')
    result[LIB+'/import-config.php'] = entware.local('webui/web/public/import-config.php')
    result[LIB+'/diagnostics.sh'] = entware.local('asus/diagnostics.sh')
    result[LIB+'/keenetic-diagnostics.sh'] = entware.local('keenetic/diagnostics.sh', True)
    result[LIB+'/keenetic-resource-layout.php'] = entware.local('keenetic/resource-layout.php')
    result[LIB+'/keenetic-update-worker.php'] = entware.local('keenetic/update-worker.php')
    result[SHARE+'/update-release-key.pem'] = entware.local('updates/trusted-release-key.pem')
    worker, _ = entware.local('asus/smartdns/worker.sh')
    result[LIB+'/smartdns/worker.sh'] = worker.replace(b'bb=/opt/libexec/nfqws2-asus/busybox', b'bb=/opt/bin/busybox'), 0o755
    result[LIB+'/smartdns/worker.php'] = entware.local('asus/smartdns/worker.php')
    result['opt/etc/init.d/S49nfqws-community-smartdns'] = entware.local('keenetic/smartdns-init.sh', True)
    for name in ('guard.sh','probe.sh','drop.sh','stop.sh','worker.php','cli.php'):
        result[LIB+'/dpi/'+name] = entware.local('asus/dpi/'+name)
    result[LIB+'/dpi/paths.sh'] = entware.local('keenetic/dpi-paths.sh')
    for path in sorted((PROJECT/'support').glob('*.json')):
        result[SHARE+'/'+path.name] = path.read_bytes(), 0o644
    result[SHARE+'/profile-catalog-public.pem'] = entware.local('asus/profile-catalog-public.pem')
    result.update({SHARE+'/'+name: value for name, value in entware.packaged_catalog.payload(PROJECT).items()})
    result[SHARE+'/defaults/nfqws2.conf'] = entware.local('core/etc/nfqws2/nfqws2.conf')
    entware.licenses(result, PACKAGE)
    for name in ('LICENSE','THIRD-PARTY-NOTICES.txt'):
        result['opt/share/licenses/'+PACKAGE+'/'+name] = entware.local(name)
    modules = PROJECT/'webui/web/node_modules'
    notices = [str(p.relative_to(modules))+'\n'+p.read_text(errors='replace') for p in sorted(modules.rglob('*'))
               if p.is_file() and p.name.lower().split('.')[0] in ('license','licence','notice','copying')]
    if not notices:
        raise ValueError('Missing frontend licenses')
    result['opt/share/licenses/'+PACKAGE+'/frontend-notices.txt'] = '\n\n'.join(notices).encode(), 0o644
    return result


def build(args):
    _, vendor_web, _=vendor_package(args.cache/WEB_STOCK, WEB_SHA)
    common=select_bridge_artwork(panel(args.dist), args.bridge)
    detector=json.loads((PROJECT/'openwrt/dpi-assets.json').read_bytes())
    number=(PROJECT/'BUILD_NUMBER').read_text().strip()
    if not number.isdecimal() or int(number)<1:
        raise ValueError('Invalid community build number')
    if not args.bridge and int(number) < CORE_GENERATION:
        raise ValueError('Panel build predates its Keenetic core')
    core_version=BRIDGE_CORE_VERSION if args.bridge else CORE_VERSION
    version=(f'{BRIDGE_STOCK_VERSION}+b{number}-{BRIDGE_REVISION}' if args.bridge
             else f'{STOCK_VERSION}+b{number}-{PACKAGE_REVISION}')
    engine_spec=importlib.util.spec_from_file_location('nfqws_engine_release', PROJECT/'core/engine_release.py')
    engine_release=importlib.util.module_from_spec(engine_spec)
    engine_spec.loader.exec_module(engine_release)
    engine=engine_release.read(args.cache)
    args.output.mkdir(parents=True,exist_ok=True)
    for arch in args.arch or TARGETS:
        family, checksum=TARGETS[arch]
        binary=engine['engine/'+family]
        artifact=detector['artifacts'][family]
        machine=int.from_bytes(binary[18:20], 'little' if binary[5]==1 else 'big')
        if binary[:4]!=b'\x7fELF' or [binary[4],binary[5],machine]!=[artifact['elf_class'],artifact['elf_data'],artifact['elf_machine']]:
            raise ValueError('Unexpected target ELF: '+arch)
        if args.bridge:
            retained=args.cache/f'{CORE_PACKAGE}_{BRIDGE_CORE_VERSION}_{arch}.ipk'
            _, stock, _=vendor_package(retained, BRIDGE_CORE_SHA256[arch])
            if stock[CORE_BINARY][0] != binary:
                raise ValueError('Retained Keenetic engine differs: '+arch)
            core=None
        else:
            stock, core=core_package(args.cache, arch, checksum, engine, binary)
        if stock.keys()&vendor_web.keys():
            raise ValueError('Core payload collides with the vendor web package')
        files=dict(common)
        index = PUBLIC+'/index.html'
        page, mode = files[index]
        files[index] = page.replace(b'<html ', f'<html data-entware-arch="{arch}" '.encode(), 1), mode
        # Factories are separate from the operator's active config and lists.
        files[SHARE+'/defaults/nfqws2.conf']=stock[CORE_CONFIG+'nfqws2.conf'][0],0o600
        resources={}
        core_factory=[]
        for path, (raw, _) in stock.items():
            rel=path.removeprefix(CORE_CONFIG)
            if rel.startswith('lua/') and rel.endswith('.lua.gz'):
                core_factory.append((rel, digest(raw)))
                key=rel[:-3];raw=gzip.decompress(raw);dest=SHARE+'/factory/'+key
            elif rel.startswith('blobs/'):
                core_factory.append((rel, digest(raw)))
                key='blob/'+Path(rel).name;dest=SHARE+'/defaults/'+rel
            else:
                continue
            files[dest]=raw,0o644
            resources[key]={'bytes':len(raw),'sha256':digest(raw)}
        factory_index=''.join(f'{checksum}  {path}\n' for path,checksum in sorted(core_factory))
        files[SHARE+'/keenetic-core-factory.sha256']=factory_index.encode(),0o644
        for name in ('local-guarded-ts.lua', 'local-tls13-stun.lua', 'local-flowseal-compat.lua'):
            raw, _ = entware.local('asus/lua/'+name)
            key = 'lua/'+name
            files[SHARE+'/factory/'+key] = raw, 0o644
            resources[key] = {'bytes':len(raw), 'sha256':digest(raw)}
        entware.blob_bundle.add_bundle(files, SHARE, SHARE+'/defaults')
        lists=entware.blob_bundle.add_module_resources(files, SHARE+'/factory/lists', SHARE+'/defaults/blobs')
        for path,(raw,_) in files.items():
            if path.startswith(SHARE+'/defaults/blobs/'):
                resources['blob/'+Path(path).name]={'bytes':len(raw),'sha256':digest(raw)}
        provenance = dict(engine_release.PROVENANCE)
        if not args.bridge:
            provenance.update(default_resources_provider=f'{CORE_PACKAGE} {STOCK_VERSION}',
                              default_resources_provider_commit=STOCK_COMMIT)
        files[SHARE+'/report-baseline.json']=document({'schema_version':1,'package_version':version,
            'web_version':entware.WEB_VERSION,'resources':resources,'package_lists':lists,
            'engine':{**provenance,'sha256':digest(binary),'elf_class':binary[4],'elf_machine':machine}})
        files[SHARE+'/keenetic-dpi-artifact.json']=document({'schema_version':1,'arch':arch,'engine':family,
            'version':detector['version'],'artifact':artifact})
        files.update(entware.dpi_terminal_payload(family))
        entware.public_payload.add_synthesis_seeds(files, WEB, SHARE, SHARE+'/factory/lua', number)
        if not args.bridge:
            files[LIB+'/keenetic-pair-bootstrap.php'] = entware.local('keenetic/pair-bootstrap.php')
        if set(files)&(stock.keys()|vendor_web.keys()):
            raise ValueError('Community payload collides with a stock package')
        control=('Package: '+PACKAGE+'\nVersion: '+version+'\nArchitecture: '+arch+'\n'
            'Maintainer: NFQWS2 Community\nLicense: MIT\nSection: net\n'
            'Depends: '+CORE_PACKAGE+' (= '+core_version+'), nfqws-keenetic-web (>= 3.0.24), busybox, flock, php8-cgi, php8-mod-session, php8-mod-openssl, ca-bundle\n'
            'Conflicts: nfqws2-asus, nfqws-asus-web\n'
            'Description: Community panel for the stock KeeneticOS nfqws2 service\n').encode()
        controls={'control':(control,0o644),'preinst':entware.local('keenetic/preinst',True),
                  'postinst':entware.local('keenetic/postinst',True)}
        package=ipk(controls, files, omit_directories=SHARED_DIRS)
        outputs=[(f'{PACKAGE}_{version}_{arch}.ipk',package)]
        if core is not None:
            outputs.insert(0,(f'{CORE_PACKAGE}_{core_version}_{arch}.ipk',core))
        for name, content in outputs:
            with (args.output/name).open('xb') as f:
                f.write(content)
            print(f'{digest(content)}  {name}')


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    for arg in ('cache','dist','output'):
        parser.add_argument('--'+arg,required=True,type=Path)
    parser.add_argument('--arch',action='append',choices=TARGETS)
    parser.add_argument('--bridge', action='store_true',
                        help='Build only the companion panel compatible with the Build 110 core')
    build(parser.parse_args())
