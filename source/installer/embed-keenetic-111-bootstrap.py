#!/usr/bin/env python3
"""Refresh the trusted Keenetic 111 bootstrap embedded in the universal installer."""

import re
from pathlib import Path


installer = Path(__file__).resolve().parent
project = installer.parent / "project"
public = project / "webui/web/public"
dependencies = re.compile(rb"""require(?:_once)?\s+__DIR__\s*\.\s*['"]/([a-z0-9._-]+\.php)['"]""")
sources = {}


def take(name, path=None):
    if name in sources:
        return
    content = (path or public / name).read_bytes()
    sources[name] = content
    for dependency in dependencies.findall(content):
        take(dependency.decode("ascii"))


take("pair-bootstrap-sources.php", project / "keenetic/pair-bootstrap-sources.php")
take("keenetic-111-bootstrap.php", installer / "keenetic-111-bootstrap.php")
sources["platform-profile.json"] = b'{"schema_version":1,"platform":"keenetic-entware"}\n'

begin = b"# BEGIN GENERATED KEENETIC 111 BOOTSTRAP\n"
end = b"# END GENERATED KEENETIC 111 BOOTSTRAP\n"
body = [b"keenetic_emit_111_bootstrap() {\n", b'    mkdir -m 700 "$WORK/bootstrap-111" || return 1\n']
for index, (name, content) in enumerate(sorted(sources.items()), 1):
    target = b'"$WORK/bootstrap-111/' + name.encode("ascii") + b'"'
    delimiter = f"NFQWS_111_SOURCE_{index}".encode("ascii")
    if not content.endswith(b"\n") or delimiter in content.splitlines():
        raise ValueError(f"{name} cannot be embedded as-is")
    body.extend([b"    cat > " + target + b" <<'" + delimiter + b"' || return 1\n",
                 content, delimiter + b"\n"])
body.append(b"}\n")

script = installer / "install.sh"
original = script.read_bytes()
before, found_start, remainder = original.partition(begin)
_, found_end, after = remainder.partition(end)
if found_start != begin or found_end != end:
    raise ValueError("Missing or incomplete Keenetic 111 bootstrap markers")
script.write_bytes(before + begin + b"".join(body) + end + after)
