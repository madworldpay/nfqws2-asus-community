#!/usr/bin/env python3
"""Build standalone observers for current Linux and legacy ARM kernels."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess

HERE=Path(__file__).resolve().parent
SOURCES=('go.mod','observer.go','conntrack_linux.go')
LEGACY_SOURCE='legacy-observer.c'
LEGACY_FLAGS=('-static','-Os','-std=gnu99','-Wall','-Wextra','-Werror','-s')


def digest(path):
    with path.open('rb') as stream:
        return hashlib.file_digest(stream,'sha256').hexdigest()


def build(go, arm_cc, output):
    output.mkdir(parents=True,exist_ok=True)
    arguments=['-trimpath','-buildmode=exe','-ldflags=-s -w -buildid=']
    targets={
        'aarch64': {'GOARCH':'arm64','GOARM64':'v8.0'},
        'mipsel': {'GOARCH':'mipsle','GOMIPS':'softfloat'},
    }
    version=subprocess.check_output([go,'version'],text=True).strip()
    outputs={}
    for family,architecture in targets.items():
        env=os.environ.copy()
        env.update(GOOS='linux',CGO_ENABLED='0',GOTOOLCHAIN='local',
                   GOPROXY='off',GOSUMDB='off',GOFLAGS='',**architecture)
        binary=output/(family+'-observer')
        subprocess.run([go,'build',*arguments,'-o',str(binary),'.'],cwd=HERE,env=env,check=True)
        outputs[family]={'architecture':'linux/'+architecture['GOARCH'],
                         'parameters':architecture,'binary_sha256':digest(binary)}
    binary=output/'armv7-observer'
    subprocess.run([arm_cc,*LEGACY_FLAGS,'-o',str(binary),LEGACY_SOURCE,'-lrt'],cwd=HERE,check=True)
    outputs['armv7']={'architecture':'linux/arm','implementation':'c',
                     'compiler':subprocess.check_output([arm_cc,'--version'],text=True).splitlines()[0],
                     'parameters':[*LEGACY_FLAGS,'-lrt'],
                     'source_sha256':digest(HERE/LEGACY_SOURCE),
                     'binary_sha256':digest(binary)}
    record={'compiler':version,'arguments':arguments,
            'sources':{name:digest(HERE/name) for name in SOURCES},'outputs':outputs}
    (output/'manifest.json').write_text(json.dumps(record,sort_keys=True,indent=2)+'\n')


if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('--go',required=True,type=Path)
    parser.add_argument('--arm-cc',required=True,type=Path,
                        help='ARM Linux/uClibc compiler supporting Linux 2.6 (e.g. Merlin SDK)')
    parser.add_argument('--output',type=Path,default=HERE/'bin')
    args=parser.parse_args()
    build(str(args.go.resolve()),str(args.arm_cc.absolute()),args.output.resolve())
