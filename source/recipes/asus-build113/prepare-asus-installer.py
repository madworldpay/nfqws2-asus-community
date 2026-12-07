"""Refresh exactly the ASUS block of a frozen universal installer in an isolated view."""
import argparse
import base64
import gzip
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile

BEGIN = b"# BEGIN GENERATED ASUS RECOVERY INSTALLER\n"
END = b"# END GENERATED ASUS RECOVERY INSTALLER\n"
ARCHIVE = rb"const NFQWS_ASUS_INSTALL_FILES = '([A-Za-z0-9+/=]+)';"
APP = "app/smartdns-connect.php"

def block(raw):
    base, begin, remainder = raw.partition(BEGIN)
    value, end, tail = remainder.partition(END)
    assert begin == BEGIN and end == END
    return base, value, tail

def files(raw):
    match = re.search(ARCHIVE, raw)
    return json.loads(gzip.decompress(base64.b64decode(match[1],validate=True)))

def render(project, installer, php):
    with tempfile.TemporaryDirectory(prefix="asus-installer-view-", dir=installer.parent) as temp:
        source = Path(temp)/"source"
        mirror = source/"project"
        asus = mirror/"asus"
        public = mirror/"webui/web/public"
        asus.mkdir(parents=True)
        public.mkdir(parents=True)
        (source/"installer").mkdir()
        for name in ("update", "install-main.php", "install-worker.php", "install-extract.php"):
            (asus/name).symlink_to((project/"asus"/name).resolve(strict=True))
        generator = asus/"install-bundle.py"
        shutil.copyfile(project/"asus/install-bundle.py",generator)
        (mirror/"updates").symlink_to((project/"updates").resolve(strict=True))
        for path in (project/"webui/web/public").glob("*.php"):
            target = public/path.name
            if path.name == "smartdns-connect.php":
                target.write_bytes(php)
            else:
                target.symlink_to(path.resolve(strict=True))
        target = source/"installer/install.sh"
        shutil.copyfile(installer,target)
        subprocess.run([sys.executable,"-B",generator,"--embed",target],check=True)
        return target.read_bytes()

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--project",type=Path,required=True)
    parser.add_argument("--base-installer",type=Path,required=True)
    parser.add_argument("--asus-php",type=Path,required=True)
    parser.add_argument("--output",type=Path,required=True)
    args = parser.parse_args()
    base = args.base_installer.resolve(strict=True)
    php = args.asus_php.read_bytes()
    # Put only the temporary build view beside the private output.
    args.output.parent.mkdir(exist_ok=True,parents=True)
    with tempfile.TemporaryDirectory(prefix="base-installer-",dir=args.output.parent) as temp:
        local = Path(temp)/"install.sh"
        original = base.read_bytes()
        local.write_bytes(original)
        rebuilt = render(args.project,local,php)
        repeated = render(args.project,local,php)
    assert rebuilt == repeated
    old_head, old_asus, old_tail = block(original)
    new_head, new_asus, new_tail = block(rebuilt)
    assert (old_head,old_tail) == (new_head,new_tail), "a non-ASUS installer section changed"
    old_files, new_files = files(old_asus), files(new_asus)
    assert set(old_files) == set(new_files)
    changes = {name for name in old_files if old_files[name] != new_files[name]}
    assert changes == {APP} or (not changes and rebuilt == original)
    assert old_files[APP]["mode"] == new_files[APP]["mode"]
    assert base64.b64decode(new_files[APP]["data"],validate=True) == php
    subprocess.run(["/bin/sh","-n"],input=rebuilt,check=True)
    with args.output.open("xb") as file:
        file.write(rebuilt)
    args.output.chmod(0o700)
    print("Reproducible installer: all non-ASUS bytes unchanged; only the declared ASUS PHP member changed")

if __name__ == "__main__":
    main()
