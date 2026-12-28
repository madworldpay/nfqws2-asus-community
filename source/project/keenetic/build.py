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
import runpy
import tarfile

HERE = Path(__file__).resolve().parent
PROJECT = HERE.parent
PACKAGE = 'nfqws2-keenetic-community'
CORE_PACKAGE = 'nfqws2-keenetic'
STOCK_VERSION = '1.6.2'
STOCK_COMMIT = '65bf522639ab2bf7e295cdbac47b59177ba92805'
PACKAGE_REVISION = 6
# A panel-only rebuild must not relabel the same core at a new version.
CORE_GENERATION = 137
CORE_VERSION = f'{STOCK_VERSION}+community{CORE_GENERATION}-1'
CORE_SHA256 = {
    'aarch64-3.10': 'e538ce638bcb0e994c3a8f4ae8b84ac7084007e2ceeeec4d1d82888f95447bd1',
    'mips-3.4': '6063e49c4cb797b5a2c6c27c7989e6296e9f2d804a16443d51a04ff2ee6f306c',
    'mipsel-3.4': '9fc0b80cf438960866919eba831a40c19deb63b2042c7fb28037539ced5fc5d1',
}
STRATEGY_CORE_GENERATION = 158
STRATEGY_CORE_VERSION = f'{STOCK_VERSION}+community{STRATEGY_CORE_GENERATION}-1'
STRATEGY_CORE_SHA256 = {
    'aarch64-3.10': 'fe1184b90daf3289bb96c1f527bc7bd962c6f0402b91f0c9155e557bd2455009',
    'mipsel-3.4': '21cc8edb4263855a5885cbbd3f3301b76bd9db14a35d07d5c83c9ded5c196beb',
}
BRIDGE_STOCK_VERSION = '1.3.3'
BRIDGE_REVISION = 3
BRIDGE_CORE_VERSION = '1.3.3+community108-1'
BRIDGE_CORE_SHA256 = {
    'aarch64-3.10': 'fb7727993b9b8be1ae78ad02a89927f11a1b915bc0f9ce063e728d206945e13f',
    'mips-3.4': '1439875f2fcfc8231c5741f880402e6205053f7a80f1b82de9645590d2cffd11',
    'mipsel-3.4': '1e09b97229d3de0394fed08b9be48d77c3466a5ef4e4a15069ed340207b35af7',
}
WEB_STOCK = 'nfqws-keenetic-web_3.1.4_all_entware.ipk'
WEB_SHA = 'c5d5148d5e3ed3ec87027f57e1124d49dd08eb5ceef84af0a258dabc2dae5c07'
TARGETS = {
    'aarch64-3.10': ('arm64', '09ae2a2e5c42017691d918b006575698b8f3dc7488ae3b196e385a384525ae2f'),
    'mips-3.4': ('mips', 'fb03144104dc50d56809852387d19149e10f994589cd8beb927558a85be3fbce'),
    'mipsel-3.4': ('mipsel', '668604190f08e0ffef9a140cdb047172117d0edda426b1cd410869cd41d0efd3'),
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


def link_service(raw, *, local_strategy_picker=False):
    if digest(raw) != 'edefcbf228e6d10d76af43cb773a7a58c5732725406db522383ff2017b2e1854':
        raise ValueError('Unexpected upstream Keenetic startup script')
    service = raw.decode()
    helpers = (HERE/'smartdns-link-startup.sh').read_text()
    replacements = [
        ('\n. "$CONFFILE"\n', '\n'+helpers+
         '\nCOMMUNITY_CONFIG_HASH=$(/opt/bin/busybox sha256sum < "$CONFFILE") || COMMUNITY_CONFIG_HASH=\n'
         'COMMUNITY_CONFIG_HASH=${COMMUNITY_CONFIG_HASH%% *}\n. "$CONFFILE"\n'),
        ('  echo "$args $NFQWS_ARGS $NFQWS_EXTRA_ARGS"\n',
         '  echo "$args ${COMMUNITY_LINK_ARGS:-} $NFQWS_ARGS $NFQWS_EXTRA_ARGS"\n'),
        ('  if ! $NFQWS_BIN --daemon --pidfile=$PIDFILE "$identity" $(_startup_args); then\n'
         "    echo 'NFQWS2 daemon exited with an error, firewall rules not installed' >&2\n"
         '    return 1\n  fi\n',
         '  community_link_prepare "$identity"\n'
         '  if ! $NFQWS_BIN --daemon --pidfile=$PIDFILE "$identity" $(_startup_args); then\n'
         '    if [ -z "$COMMUNITY_LINK_TOKEN" ] || is_running; then\n'
         "      echo 'NFQWS2 daemon exited with an error, firewall rules not installed' >&2\n"
         '      return 1\n    fi\n'
         '    community_link_retire\n    COMMUNITY_LINK_ARGS=\n    COMMUNITY_LINK_TOKEN=\n'
         '    $NFQWS_BIN --daemon --pidfile=$PIDFILE "$identity" $(_startup_args) || return 1\n  fi\n'),
        ("  echo 'Started NFQWS2 service'\n", "  community_link_start\n  echo 'Started NFQWS2 service'\n"),
        ('stop() {\n  firewall_stop\n', 'stop() {\n  firewall_stop\n  community_link_retire\n'),
    ]
    for before, after in replacements:
        if service.count(before) != 1:
            raise ValueError('Keenetic startup hook point changed')
        service = service.replace(before, after, 1)
    if local_strategy_picker:
        service = confirm_firewall(strategy_service(service))
    return service.encode()



def confirm_firewall(service):
    """Retry only while KeeneticOS is rebuilding the original service's rules."""
    first = service.index('firewall_iptables() (')
    stop = service.index('start_firewall() {', first)
    current = service[first:stop]
    if digest(current.encode()) != '1468b08f93c6af61fa802ac35a170fe06ba641b7005fcb3b21a6242ff14770ef':
        raise ValueError('Keenetic firewall entry points changed')
    guard = (HERE / 'firewall-confirm.sh').read_text(encoding='utf-8')
    service = service[:first] + guard + '\n' + service[stop:]
    for before, after in (
        ('  if firewall_iptables && firewall_ip6tables; then', '  # A delayed IPv6 start can overlap another IPv4 table reset.\n  if firewall_iptables && firewall_ip6tables &&\n      { community_jumps_ready iptables || firewall_iptables; }; then'),
        ('    firewall_iptables\n    ;;', '    firewall_iptables "${2:-}"\n    ;;'),
        ('    firewall_ip6tables\n    ;;', '    firewall_ip6tables "${2:-}"\n    ;;'),
    ):
        if service.count(before) != 1:
            raise ValueError('Unrecognized Keenetic firewall dispatch')
        service = service.replace(before, after, 1)
    return service


def strategy_service(service):
    """Integrate the common live planner with the pinned stock service."""
    def patch(before, after):
        nonlocal service
        if service.count(before) != 1:
            raise ValueError('Keenetic strategy hook point changed')
        service = service.replace(before, after, 1)

    # The shared strategy editor emits complete profiles separated by --new.
    # The stock argument assembler already handles them in each of these three
    # strategy blocks. Retain the guards on global and shared-only arguments.
    for key in ('NFQWS_ARGS', 'NFQWS_ARGS_QUIC', 'NFQWS_ARGS_UDP'):
        patch(f'  case "${key}" in\n'
              '    *--new*)\n'
              f'      echo "Using --new in {key} is not allowed. Use NFQWS_ARGS_CUSTOM instead"\n'
              '      return 1\n      ;;\n  esac\n', '')

    patch('COMMUNITY_CONFIG_HASH=$(/opt/bin/busybox sha256sum < "$CONFFILE") || COMMUNITY_CONFIG_HASH=\n',
          'case "$1" in start|restart)\n'
          '  if [ -f /opt/share/nfqws-asus-web/strategy-picker-runtime.php ]; then\n'
          '    /opt/bin/php-cgi -n -d register_argc_argv=1 -q -f /opt/share/nfqws-asus-web/strategy-picker-runtime.php -- boot || exit $?\n'
          '  fi;;\nesac\n'
          'ORCHESTRATOR_MEDIA_BUSYBOX=/opt/bin/busybox\n'
          '[ ! -f /opt/lib/nfqws2-asus/orchestrator-media/runtime.sh ] || . /opt/lib/nfqws2-asus/orchestrator-media/runtime.sh\n'
          'COMMUNITY_CONFIG_HASH=$(/opt/bin/busybox sha256sum < "$CONFFILE") || COMMUNITY_CONFIG_HASH=\n')
    match = re.search(r'^_startup_args\(\) \{.*?^\}', service, re.M | re.S)
    if not match:
        raise ValueError('Keenetic startup arguments missing')
    before = match.group()
    final = '  echo "$args ${COMMUNITY_LINK_ARGS:-} $NFQWS_ARGS $NFQWS_EXTRA_ARGS"'
    if before.count(final) != 1:
        raise ValueError('Keenetic final argument line changed')
    startup = before.replace(final, '  args="$args ${COMMUNITY_LINK_ARGS:-} $NFQWS_ARGS $NFQWS_EXTRA_ARGS"\n  echo "$args"')
    startup = entware.public_payload.instrument_strategy_startup(startup,
        '  local args="--qnum=$NFQUEUE_NUM $fastpath_workaround $NFQWS_BASE_ARGS"')
    # The private planner may select verified current factory Lua for an
    # orchestrator run on migrated routers. Ordinary starts keep the user's
    # resolved arguments and the original unpacked Lua files exactly as saved.
    base = '  local args="--qnum=$NFQUEUE_NUM $fastpath_workaround $NFQWS_BASE_ARGS ${ASUS_ORCHESTRATOR_BASE_ARGS:-}"'
    if startup.count(base)!=1:
        raise ValueError('Keenetic orchestrator launch arguments changed')
    startup = (HERE/'orchestrator-stock.sh').read_text()+'\n'+startup.replace(base,
        '  local base_args="$NFQWS_BASE_ARGS" orchestrator_args="${ASUS_ORCHESTRATOR_BASE_ARGS:-}"\n'
        '  case "$orchestrator_args" in\n'
        '    "use-factory-stock "*)\n'
        '      orchestrator_args=${orchestrator_args#use-factory-stock }\n'
        '      base_args=$(nfqws_keenetic_factory_lua_args "$base_args") || return 1;;\n'
        '  esac\n'
        '  local args="--qnum=$NFQUEUE_NUM $fastpath_workaround $base_args $orchestrator_args"',1)
    patch(before, startup)

    patch('  community_link_prepare "$identity"\n',
          '  nfqws_orchestrator_load /opt/bin/php-cgi /opt/lib/nfqws2-asus/orchestrator-cli.php "$CONFFILE" || nfqws_orchestrator_clear\n'
          '  if [ -n "$ASUS_ORCHESTRATOR_PROFILE_ARGS" ] &&\n'
          '     ! (set -f; "$NFQWS_BIN" --dry-run "$identity" $(_startup_args)) >/dev/null 2>&1; then\n'
          '    nfqws_orchestrator_clear\n  fi\n'
          '  community_link_prepare "$identity"\n'
          '  if command -v asus_orchestrator_media_prepare >/dev/null 2>&1; then asus_orchestrator_media_prepare "$identity" || :; fi\n')
    old = ('  if ! $NFQWS_BIN --daemon --pidfile=$PIDFILE "$identity" $(_startup_args); then\n'
           '    if [ -z "$COMMUNITY_LINK_TOKEN" ] || is_running; then\n'
           "      echo 'NFQWS2 daemon exited with an error, firewall rules not installed' >&2\n"
           '      return 1\n    fi\n'
           '    community_link_retire\n    COMMUNITY_LINK_ARGS=\n    COMMUNITY_LINK_TOKEN=\n'
           '    $NFQWS_BIN --daemon --pidfile=$PIDFILE "$identity" $(_startup_args) || return 1\n  fi\n')
    new = ('  if ! (set -f; "$NFQWS_BIN" --daemon --pidfile="$PIDFILE" "$identity" $(_startup_args)); then\n'
           '    is_running && return 1\n'
           '    local launched=0\n'
           '    if [ -n "$ASUS_ORCHESTRATOR_PROFILE_ARGS" ]; then\n'
           '      if command -v asus_orchestrator_media_stop >/dev/null 2>&1; then asus_orchestrator_media_stop || :; fi\n'
           '      nfqws_orchestrator_clear\n'
           '      if (set -f; "$NFQWS_BIN" --daemon --pidfile="$PIDFILE" "$identity" $(_startup_args)); then launched=1; fi\n'
           '    fi\n'
           '    if [ "$launched" = 0 ]; then\n'
           '      if [ -z "$COMMUNITY_LINK_TOKEN" ] || is_running; then\n'
           "        echo 'NFQWS2 daemon exited with an error, firewall rules not installed' >&2\n"
           '        return 1\n      fi\n'
           '      community_link_retire\n      COMMUNITY_LINK_ARGS=\n      COMMUNITY_LINK_TOKEN=\n'
           '      (set -f; "$NFQWS_BIN" --daemon --pidfile="$PIDFILE" "$identity" $(_startup_args)) || return 1\n'
           '    fi\n  fi\n')
    patch(old,new)
    patch('  community_link_start\n', '  community_link_start\n'
          '  if command -v asus_orchestrator_media_start >/dev/null 2>&1; then asus_orchestrator_media_start || :; fi\n')
    patch('stop() {\n  firewall_stop\n  community_link_retire\n',
          'stop() {\n  firewall_stop\n  community_link_retire\n'
          '  if command -v asus_orchestrator_media_stop >/dev/null 2>&1; then asus_orchestrator_media_stop || :; fi\n')
    # The ordinary stock stop removes its pidfile before the engine has
    # actually exited. The repeated picker must not launch against that queue.
    patch('  kill -15 "$PID_SAVED" || return 1\n  rm -f "$PIDFILE" || return 1\n',
          '  kill -15 "$PID_SAVED" || return 1\n'
          '  local attempt\n'
          '  for attempt in 1 2 3 4 5 6 7 8 9 10; do\n'
          '    is_running || break\n    sleep 1\n  done\n'
          '  is_running && return 1\n'
          '  rm -f "$PIDFILE" || return 1\n')
    return service


def make_core_package(cache, arch, checksum, engine, binary, *, local_strategy_picker=False):
    template = cache/f'{CORE_PACKAGE}_{STOCK_VERSION}_{arch}.ipk'
    controls, files, directories = vendor_package(template, checksum)
    control, mode = controls['control']
    lines = control.splitlines()
    old_version = b'Version: '+STOCK_VERSION.encode()
    for field in (b'Package: '+CORE_PACKAGE.encode(), old_version, b'Architecture: '+arch.encode()):
        if lines.count(field) != 1:
            raise ValueError('Unexpected vendor core metadata: '+field.decode())
    core_version = STRATEGY_CORE_VERSION if local_strategy_picker else CORE_VERSION
    control = control.replace(old_version+b'\n', b'Version: '+core_version.encode()+b'\n', 1)
    control = control.replace(b'Description: ', b'Maintainer: NFQWS2 Community\nDescription: ', 1)
    controls = {'control': (control, mode), 'conffiles': controls['conffiles']}

    # Keep the upstream service and defaults, with a bounded optional link hook.
    init = 'opt/etc/init.d/S51nfqws2'
    files[init] = link_service(files[init][0],local_strategy_picker=local_strategy_picker), files[init][1]
    if local_strategy_picker:
        hook = 'opt/etc/ndm/netfilter.d/100-nfqws2.sh'
        if digest(files[hook][0]) != '067bdfdbaec9ca701ed1f629a2c27e20872d1a300bc3c93513cbf960cbd77401':
            raise ValueError('Keenetic NDM hook changed')
        files[hook] = (HERE / 'firewall-ndm.sh').read_bytes(), files[hook][1]

    # Compressed Lua paths belong to the engine package as a set.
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
    return files, package


def core_package(cache, arch, checksum, engine, binary, *, local_strategy_picker=False):
    files, package = make_core_package(cache, arch, checksum, engine, binary,local_strategy_picker=local_strategy_picker)
    expected = STRATEGY_CORE_SHA256 if local_strategy_picker else CORE_SHA256
    if digest(package) != expected.get(arch):
        raise ValueError('Pinned Keenetic core changed: '+arch)
    return files, package


def add_keenetic_orchestrator_stock(files):
    """Adapt the private planner without changing the other platform packages."""
    path=WEB+'/orchestrator-runtime.php'
    raw, mode=files[path]
    before=b"        foreach($catalog['stock']as $name=>$digest)if(hash('sha256',self::packageBytes(NfqwsPlatform::settings()['config'].'/lua/'.$name,262144))!==$digest)throw new RuntimeException('incompatible_lua');"
    after=(b"        require_once __DIR__.'/keenetic-orchestrator-stock.php';\n"
           b"        if(NfqwsKeeneticOrchestratorStock::needsFactory($catalog['stock'],static fn(string $path):string=>hash('sha256',self::packageBytes($path,262144))))\n"
           b"            $result['base']='use-factory-stock '.$result['base'];")
    if raw.count(before)!=1:
        raise ValueError('Keenetic orchestrator Lua verification hook changed')
    raw=raw.replace(before,after,1)
    before_lua=b"        if(!hash_equals(hash('sha256',self::packageBytes(self::luaFile(),262144)),hash('sha256',self::packageBytes(self::factoryLua(),262144))))throw new RuntimeException('incompatible_lua');"
    current_lua_sha=digest(entware.local('asus/lua/community-orchestrator.lua')[0]).encode()
    after_lua=(b"        $orchestratorLua=NfqwsKeeneticOrchestratorStock::orchestratorLua(self::luaFile(),self::factoryLua(),'"
               +current_lua_sha+b"',static fn(string $path):string=>hash('sha256',self::packageBytes($path,262144)));\n"
               b"        if($orchestratorLua!==self::luaFile())$result['base']=str_replace('--lua-init=@'.self::luaFile(),'--lua-init=@'.$orchestratorLua,$result['base']);")
    if raw.count(before_lua)!=1:
        raise ValueError('Keenetic orchestrator helper verification hook changed')
    files[path]=raw.replace(before_lua,after_lua,1),mode
    files[WEB+'/keenetic-orchestrator-stock.php']=entware.local('keenetic/orchestrator-stock.php')


def add_keenetic_dns_context(files):
    """Use the native KeeneticOS resolver when recording DPI test conditions."""
    path = WEB+'/dpi-dns-context.php'
    raw, mode = files[path]
    before = b"            $platform=$deps['platform']??NfqwsPlatform::current();if(!in_array($platform,['asus-entware','openwrt'],true))throw new RuntimeException('dns_context_unknown');"
    after = (b"            $platform=$deps['platform']??NfqwsPlatform::current();\n"
             b"            if($platform==='keenetic-entware'){\n"
             b"                require_once __DIR__.'/dpi-runtime.php';\n"
             b"                require_once __DIR__.'/keenetic-smartdns.php';\n"
             b"                require_once __DIR__.'/keenetic-dpi-dns-context.php';\n"
             b"                return NfqwsKeeneticDpiDnsContext::observe($deps);\n"
             b"            }\n"
             b"            if(!in_array($platform,['asus-entware','openwrt'],true))throw new RuntimeException('dns_context_unknown');")
    if raw.count(before) != 1:
        raise ValueError('Keenetic DNS context hook changed')
    files[path] = raw.replace(before, after, 1), mode
    files[WEB+'/keenetic-dpi-dns-context.php'] = entware.local('keenetic/dpi-dns-context.php')


def add_keenetic_mips_package_status(files, arch):
    """Use the stable local opkg database on memory-constrained MIPS devices."""
    if arch not in ('mips-3.4', 'mipsel-3.4'):
        return
    path = WEB+'/entware-package.php'
    raw, mode = files[path]
    before = b"        $result = NfqwsPlatform::run(['/opt/bin/opkg', 'status', $name], 5);"
    after = (b"        require_once __DIR__.'/keenetic-package-status.php';\n"
             b"        $installed=NfqwsKeeneticPackageStatus::installed($name);\n"
             b"        if($installed!==null)return $installed;\n"+before)
    if raw.count(before) != 1:
        raise ValueError('Keenetic MIPS package lookup hook changed')
    files[path] = raw.replace(before, after, 1), mode
    files[WEB+'/keenetic-package-status.php'] = entware.local('keenetic/entware-package-status.php')


def panel(dist, *, local_strategy_picker=False):
    files = entware.web_payload(dist,local_strategy_picker=local_strategy_picker)
    if b'<base href="/nfqws-community/">' not in files[WEB+'/index.html'][0]:
        raise ValueError('Build the frontend with --base=/nfqws-community/')
    result = {}
    for path, value in files.items():
        name = path.removeprefix(WEB+'/')
        # Internal PHP and trust records live outside the stock document root.
        if (name.endswith('.php') or name == entware.public_payload.STRATEGY_PICKER_BUILD
                or name.startswith(('vendor-idna/', 'zapret2-pack/'))):
            result[path] = value
        elif not name.startswith('vendor-'):
            result[PUBLIC+'/'+name] = value
    # Keep a neutral title before loading the name reported by the firmware.
    index = PUBLIC+'/index.html'
    page, mode = result[index]
    if b'NFQWS2 ASUS' not in page or page.count(b'</head>') != 1:
        raise ValueError('Missing panel title')
    page = page.replace(b'NFQWS2 ASUS', 'NFQWS2 · Keenetic / Netcraze'.encode())
    page = page.replace(b'<html ', b'<html data-router-brand="Keenetic / Netcraze" ', 1)
    page = page.replace(b'</head>', b'<script src="/nfqws-community/brand.php"></script></head>')
    result[index] = page, mode
    result[PUBLIC+'/index.php'] = (HERE/'web-entry.php').read_bytes(), 0o644
    result[PUBLIC+'/brand.php'] = (HERE/'brand.php').read_bytes(), 0o644
    result[WEB+'/keenetic-stock.php'] = (HERE/'stock.php').read_bytes(), 0o644
    result[WEB+'/keenetic-smartdns.php'] = (HERE/'smartdns.php').read_bytes(), 0o644
    add_keenetic_dns_context(result)
    result.update(entware.mtproto_payload(keenetic=True))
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
    result[LIB+'/smartdns/link-cli.php'] = entware.local('asus/smartdns/link-cli.php')
    if local_strategy_picker:
        result[LIB+'/orchestrator-cli.php'] = entware.local('asus/orchestrator-cli.php')
    supervisor, mode = entware.local('asus/smartdns/link-supervisor.sh', True)
    result[LIB+'/smartdns/link-supervisor.sh'] = supervisor.replace(
        b'/opt/libexec/nfqws2-asus/busybox', b'/opt/bin/busybox'), mode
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


def verify_update_payload(package, expected_layout):
    """Check the final archive after all compatibility overrides, before writing it."""
    outer, _ = tar_contents(package)
    files, _ = tar_contents(outer['data.tar.gz'][0])
    checks = {LIB+'/keenetic-resource-layout.php': expected_layout}
    for leaf in ('keenetic-pair-snapshot.php', 'update-snapshot-limits.php', 'update-rollback.php',
                 'update-store.php', 'update-checkpoint.php', 'update-manual-restore-guard.php'):
        checks[WEB+'/'+leaf] = entware.local('webui/web/public/'+leaf)
    for name, value in checks.items():
        if files.get(name) != value:
            raise ValueError('Stale or missing update code in panel IPK: '+name)


def render_layout(template, stock, version):
    """Bind the legacy opkg handoff to this core's six conffiles."""
    marker = b'// @PAIR_SIDECARS@'
    if template.count(marker) != 1 or not re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+\+b[0-9]+-[0-9]+', version):
        raise ValueError('Unexpected pair postinstall template or version')
    names = ['nfqws2.conf'] + ['lists/'+item+'.list' for item in
                               ('user', 'auto', 'exclude', 'ipset', 'ipset_exclude')]
    factory = {}
    for name in names:
        data, mode = stock[CORE_CONFIG + name]
        factory['etc/nfqws2/'+name] = dict(size=len(data), mode=mode, sha256=digest(data))
    proof = json.dumps(factory, separators=(',', ':'))
    call = f"layoutPairSidecars($opt, '{version}', json_decode('{proof}', true, 8, JSON_THROW_ON_ERROR));"
    return template.replace(marker, call.encode())


def build(args):
    _, vendor_web, _=vendor_package(args.cache/WEB_STOCK, WEB_SHA)
    local_strategy_picker=getattr(args,'strategy_tools_beta',False)
    if args.bridge and local_strategy_picker: raise ValueError('Strategy tools require the current core')
    common=select_bridge_artwork(panel(args.dist,local_strategy_picker=local_strategy_picker), args.bridge)
    detector=json.loads((PROJECT/'openwrt/dpi-assets.json').read_bytes())
    number=(PROJECT/'BUILD_NUMBER').read_text().strip()
    if not number.isdecimal() or int(number)<1:
        raise ValueError('Invalid community build number')
    generation=STRATEGY_CORE_GENERATION if local_strategy_picker else CORE_GENERATION
    if not args.bridge and int(number) < generation:
        raise ValueError('Panel build predates its Keenetic core')
    core_version=BRIDGE_CORE_VERSION if args.bridge else (STRATEGY_CORE_VERSION if local_strategy_picker else CORE_VERSION)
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
            stock, core=core_package(args.cache, arch, checksum, engine, binary,local_strategy_picker=local_strategy_picker)
        if stock.keys()&vendor_web.keys():
            raise ValueError('Core payload collides with the vendor web package')
        files=dict(common)
        add_keenetic_mips_package_status(files, arch)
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
        local_lua=['local-guarded-ts.lua', 'local-tls13-stun.lua', 'local-flowseal-compat.lua']
        if local_strategy_picker: local_lua.append('community-orchestrator.lua')
        for name in local_lua:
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
        entware.public_payload.add_strategy_package_inputs(files, WEB, SHARE, SHARE+'/factory/lua', number,local_strategy_picker=local_strategy_picker)
        if local_strategy_picker:
            entware.public_payload.add_orchestrator_pool(files, WEB, SHARE, SHARE+'/factory/lua', number)
            add_keenetic_orchestrator_stock(files)
            files.update(entware.public_payload.strategy_automation_payload('keenetic-entware'))
            media=runpy.run_path(str(HERE.parent/'webui/orchestrator_media.py'))['payload']
            files.update(media(arch,LIB+'/orchestrator-media','opt/libexec/nfqws2-asus/orchestrator-media'))
            files['opt/etc/init.d/S98nfqws-community-automation']=entware.local('keenetic/strategy-automation-init.sh',True)
        if not args.bridge:
            files[LIB+'/keenetic-pair-bootstrap.php'] = entware.local('keenetic/pair-bootstrap.php')
            files[SHARE+'/smartdns-link-core.sha256'] = (
                (digest(stock['opt/etc/init.d/S51nfqws2'][0])+'\n').encode(), 0o644)
            key = LIB+'/keenetic-resource-layout.php'
            raw, mode = files[key]
            files[key] = render_layout(raw, stock, version), mode
        if set(files)&(stock.keys()|vendor_web.keys()):
            raise ValueError('Community payload collides with a stock package')
        control=('Package: '+PACKAGE+'\nVersion: '+version+'\nArchitecture: '+arch+'\n'
            'Maintainer: NFQWS2 Community\nLicense: MIT\nSection: net\n'
            'Depends: '+CORE_PACKAGE+' (= '+core_version+'), nfqws-keenetic-web (>= 3.0.24), busybox, flock, php8-cgi, php8-mod-session, php8-mod-openssl, ca-bundle\n'
            'Conflicts: nfqws2-asus, nfqws-asus-web\n'
            'Description: Community panel for the stock KeeneticOS nfqws2 service\n').encode()
        controls={'control':(control,0o644),'preinst':entware.local('keenetic/preinst',True),
                  'postinst':entware.local('keenetic/postinst',True)}
        if local_strategy_picker:
            controls['prerm']=entware.local('keenetic/panel-prerm',True)
        package=ipk(controls, files, omit_directories=SHARED_DIRS)
        if not args.bridge:
            verify_update_payload(package, files[LIB+'/keenetic-resource-layout.php'])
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
    parser.add_argument('--strategy-tools-beta',action='store_true',help='Include the beta strategy picker and orchestrator')
    parser.add_argument('--bridge', action='store_true',
                        help='Build only the companion panel compatible with the Build 110 core')
    build(parser.parse_args())
