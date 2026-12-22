"""Package the optional native media observer for supported kernel ABIs."""
import hashlib
import json
from pathlib import Path
import struct

ROOT=Path(__file__).resolve().parents[1]
FAMILIES={
    'aarch64-3.10':'aarch64', 'aarch64_cortex-a53':'aarch64',
    'armv7-3.2':'armv7', 'mipsel-3.4':'mipsel',
}
ELF={
    'aarch64':(2,183,'linux/arm64'),
    'armv7':(1,40,'linux/arm'),
    'mipsel':(1,8,'linux/mipsle'),
}


def replace_once(data, before, after):
    if data.count(before)!=1:
        raise ValueError('Legacy ARM media observer template changed')
    return data.replace(before,after,1)


def legacy_arm_files(runtime, lua):
    # Merlin 2.6 uses a shared, non-sticky /tmp and a protected devtmpfs.
    # Use its memory-backed /dev/shm for both the observer and its control
    # pointer. Other platforms keep the normal runtime directory layout.
    runtime=replace_once(runtime,b'for parent in /var/run /run /tmp/run; do',
                         b'for parent in /var/run /run /tmp/run /dev/shm; do')
    runtime=replace_once(runtime,b'            *) continue;;',b'''            /dev/shm)
                [ "$(LC_ALL=C ls -dn /dev | awk 'NR==1 {print $1":"$3}')" = drwxr-xr-x:0 ] || continue
                awk '$2=="/dev" || $2=="/dev/shm" {kind=$3} END{exit !(kind=="tmpfs" || kind=="devtmpfs" || kind=="ramfs")}' /proc/mounts || continue;;
            *) continue;;''')
    runtime=replace_once(runtime,b'    elif [ -n "${RUN_DIR:-}" ]; then\n        directory=$RUN_DIR\n',b'')
    entry=b'      /tmp/run/nfqws2-orchestrator-media.'+b'[A-Za-z0-9]'*6
    extra=b'      /dev/shm/nfqws2-orchestrator-media.'+b'[A-Za-z0-9]'*6
    runtime=replace_once(runtime,entry+b') ;;',entry+b'|'+bytes((92,10))+extra+b') ;;')
    lua=replace_once(lua,b"not path:match('^/tmp/run/'..suffix) then return end",
                    b"not path:match('^/tmp/run/'..suffix) and not path:match('^/dev/shm/'..suffix) then return end")
    return runtime,lua


def payload(arch, library, executable):
    family=FAMILIES.get(arch)
    if family is None:
        return {}
    source=ROOT/'asus/orchestrator-media'
    manifest=json.loads((source/'bin/manifest.json').read_text())
    names=('go.mod','observer.go','conntrack_linux.go')
    expected={name:hashlib.sha256((source/name).read_bytes()).hexdigest() for name in names}
    entry=manifest.get('outputs',{}).get(family,{})
    binary=(source/'bin'/(family+'-observer')).read_bytes()
    elf_class,machine,architecture=ELF[family]
    if manifest.get('sources')!=expected or entry.get('architecture')!=architecture or entry.get('binary_sha256')!=hashlib.sha256(binary).hexdigest():
        raise ValueError('Media observer source or binary hash mismatch')
    if family=='armv7':
        legacy_sha=hashlib.sha256((source/'legacy-observer.c').read_bytes()).hexdigest()
        if entry.get('implementation')!='c' or entry.get('source_sha256')!=legacy_sha:
            raise ValueError('Legacy ARM media observer source hash mismatch')
    if binary[:6]!=b'\x7fELF'+bytes((elf_class,1)) or struct.unpack_from('<HH',binary,16)!=(2,machine):
        raise ValueError('Incorrect media observer executable ABI')
    if elf_class==2:
        offset=struct.unpack_from('<Q',binary,32)[0]
        size,count=struct.unpack_from('<HH',binary,54)
        header_size=56
    else:
        offset=struct.unpack_from('<I',binary,28)[0]
        size,count=struct.unpack_from('<HH',binary,42)
        header_size=32
    if size!=header_size or count>32 or offset+size*count>len(binary):
        raise ValueError('Invalid media observer program header')
    for index in range(count):
        if struct.unpack_from('<I',binary,offset+index*size)[0] in (2,3):
            raise ValueError('Media observer requires a dynamic loader')
    runtime=(source/'runtime.sh').read_bytes()
    lua=(ROOT/'asus/lua/community-orchestrator-media.lua').read_bytes()
    if family=='armv7':
        runtime,lua=legacy_arm_files(runtime,lua)
    return {
        executable:(binary,0o755),
        library+'/runtime.sh':(runtime,0o644),
        library+'/observer.lua':(lua,0o644),
    }
