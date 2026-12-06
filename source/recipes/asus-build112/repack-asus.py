#!/usr/bin/env python3
import argparse
import base64
import copy
import gzip
import hashlib
import io
import json
import re
import subprocess
import tarfile
from pathlib import Path

BUILD = "1.3.2-asus6+b112"
WEB = "opt/share/nfqws-asus-web/"
ASSETS = WEB + "assets/"
DEST_API = WEB + "update-api.php"
DEST_INDEX = WEB + "index.html"
DATA = "data.tar.gz"
KEY_SHA256 = "89b1125a19c9cedc6601051c93a51366dcffc64fda8537372760b9954145e138"
PROVEN_SEEDS = {
    "aarch64-3.10": "5aee385bf516591fce60673b009c15fddbd147e282200ac02525af9a0e73f203",
    "armv7": "3fad4d015319f232b402184d11316ce8b3f04363f65329fe760fd59596319544",
}
PROVEN_API = "eabaf3bd1c7513a8e015160d0465695b2b7574a5e71efe0f85186e83f19f9bb8"
PROVEN_INDEX = "4ec01bca392fbf4ac159d2f2a6a64ce740b623842abb7091ef9ca029d90514b5"
ATTRS = ("uid", "gid", "uname", "gname", "mode", "type", "linkname", "mtime", "pax_headers")


def sha(content):
    return hashlib.sha256(content).hexdigest()


def content(archive, member):
    return archive.extractfile(member).read()


def official_package_pins(seed, key):
    der = subprocess.check_output(
        ["openssl", "pkey", "-pubin", "-in", str(key), "-outform", "DER"]
    )
    assert sha(der) == KEY_SHA256
    raw = (seed / "release.json").read_bytes()
    encoded = (seed / "release.sig").read_bytes().strip()
    signature = base64.b64decode(encoded, validate=True)
    assert len(signature) == 384 and base64.b64encode(signature) == encoded
    subprocess.run(
        ["openssl", "dgst", "-sha256", "-verify", str(key), "-signature", "/dev/stdin",
         str(seed / "release.json")],
        input=signature, check=True, stdout=subprocess.DEVNULL,
    )
    envelope = json.loads((seed / "public.json").read_bytes())
    assert base64.b64decode(envelope["manifest"], validate=True) == raw
    assert bytes(envelope["signature"], "ascii") == encoded
    manifest = json.loads(raw)
    assert manifest["build"] == 112 and manifest["package_version"] == BUILD
    pins = {}
    for package in manifest["packages"]:
        family = package["family"]
        filename = f"nfqws2-asus_{BUILD}_{family}.ipk"
        assert family not in pins and package["filename"] == filename
        assert package["sha256"] == PROVEN_SEEDS[family]
        path = seed / filename
        assert path.stat().st_size == package["size"] and sha(path.read_bytes()) == package["sha256"]
        pins[family] = path
    assert pins.keys() == PROVEN_SEEDS.keys()
    return pins


def frontend(source, dist):
    index = (dist / "index.html").read_bytes()
    assert sha(index) == PROVEN_INDEX
    assert b"/assets/index.BHK_RuXn.js" in index and b"/assets/index.Bd_PdaBZ.css" in index
    api = (source / "webui/web/public/update-api.php").read_bytes()
    assert sha(api) == PROVEN_API and (dist / "update-api.php").read_bytes() == api
    assets = {}
    for path in sorted((dist / "assets").iterdir()):
        assert not path.is_symlink() and path.is_file()
        assert re.fullmatch(r"[A-Za-z0-9_.-]+\.(?:css|js)", path.name)
        assets[ASSETS + path.name] = path.read_bytes()
    assert len(assets) == 11
    return {DEST_INDEX: index, DEST_API: api}, assets


def add(archive, template, name, body):
    member = copy.copy(template)
    member.name, member.size = name, len(body)
    archive.addfile(member, io.BytesIO(body))


def data_archive(before, replacements, assets):
    out = io.BytesIO()
    names = before.getnames()
    assert len(names) == len(set(names))
    template = before.getmember(DEST_INDEX)
    assert template.isfile() and template.uid == template.gid == 0 and template.mode == 0o644
    assert b"/assets/index.BYUEVUwa.js" in content(before, template)
    assert before.getmember(WEB + "assets").isdir()
    pending_assets = dict(assets)
    with gzip.GzipFile(fileobj=out, filename="", mode="wb", mtime=0) as zipped:
        with tarfile.open(fileobj=zipped, mode="w|", format=tarfile.USTAR_FORMAT) as after:
            for entry in before:
                if entry.name in replacements:
                    add(after, entry, entry.name, replacements[entry.name])
                elif entry.name.startswith(ASSETS):
                    assert entry.isfile()
                    if entry.name in pending_assets:
                        add(after, entry, entry.name, pending_assets.pop(entry.name))
                else:
                    after.addfile(entry, before.extractfile(entry) if entry.isfile() else None)
            for name, body in pending_assets.items():
                add(after, template, name, body)
    return out.getvalue()


def compare_entries(old, new, exceptions, old_assets=False):
    preserve = lambda name: name not in exceptions and (not old_assets or not name.startswith(ASSETS))
    old_kept = [name for name in old.getnames() if preserve(name)]
    new_kept = [name for name in new.getnames() if preserve(name)]
    assert old_kept == new_kept
    for name in old_kept:
        before, after = old.getmember(name), new.getmember(name)
        assert all(getattr(before, field) == getattr(after, field) for field in ("size", *ATTRS)), name
        if before.isfile():
            assert content(old, before) == content(new, after), name
    for name in exceptions:
        before, after = old.getmember(name), new.getmember(name)
        assert all(getattr(before, field) == getattr(after, field) for field in ATTRS), name
    return len(old_kept)


def repack(seed, output, replacements, assets):
    with tarfile.open(seed) as before:
        with tarfile.open(fileobj=io.BytesIO(content(before, DATA))) as old_data:
            payload = data_archive(old_data, replacements, assets)
        with output.open("xb") as file, gzip.GzipFile(fileobj=file, filename="", mode="wb", mtime=0) as zipped:
            with tarfile.open(fileobj=zipped, mode="w|", format=tarfile.USTAR_FORMAT) as after:
                for entry in before:
                    if entry.name == DATA:
                        add(after, entry, DATA, payload)
                    else:
                        after.addfile(entry, before.extractfile(entry) if entry.isfile() else None)
    with tarfile.open(seed) as before, tarfile.open(output) as after:
        compare_entries(before, after, {DATA})
        with tarfile.open(fileobj=io.BytesIO(content(before, DATA))) as old_data:
            with tarfile.open(fileobj=io.BytesIO(content(after, DATA))) as new_data:
                # The ASUS package already contains its platform-specific, authenticated
                # group dispatcher and integrity index. Leave those seed members intact.
                count = compare_entries(old_data, new_data, set(replacements), old_assets=True)
                assert {name for name in new_data.getnames() if name.startswith(ASSETS)} == set(assets)
                for name, expected in (replacements | assets).items():
                    assert content(new_data, name) == expected
    return count


def main():
    p = argparse.ArgumentParser(description="Repack exact ASUS Build 112 with the integrated UI and API guard")
    p.add_argument("--seed", type=Path, required=True, help="directory with signed original ASUS release assets")
    p.add_argument("--source", type=Path, required=True, help="canonical source/project")
    p.add_argument("--dist", type=Path, required=True, help="integrated production Vite output")
    p.add_argument("--out", type=Path, required=True, help="existing output directory")
    args = p.parse_args()
    keys = official_package_pins(args.seed, args.source / "updates/trusted-release-key.pem")
    replacements, assets = frontend(args.source, args.dist)
    report = {}
    with (args.out / "SHA256SUMS").open("x") as sums:
        for family, seed in sorted(keys.items()):
            target = args.out / seed.name
            stable = repack(seed, target, replacements, assets)
            digest = sha(target.read_bytes())
            sums.write(f"{digest}  {target.name}\n")
            print(f"{digest}  {target.name}")
            report[family] = {"filename": target.name, "size": target.stat().st_size,
                              "sha256": digest, "verified_unchanged_data_members": stable}
    report["replacements"] = {name: sha(body) for name, body in (replacements | assets).items()}
    (args.out / "overlay-proof.json").write_text(json.dumps(report, sort_keys=True, indent=2) + "\n")


if __name__ == "__main__":
    main()
