"""Render and check both public error tables from the panel catalog. No network."""
import argparse
import json
from pathlib import Path
import re

project = Path(__file__).resolve().parents[1]
src = project / "webui/web/src"
root = project.parents[1]
catalog = json.loads((src / "utils/errorCatalog.json").read_text())


def table(lang):
    strings = json.loads((src / "translations" / (lang + ".json")).read_text())
    lines = ["| Раздел | Код | Что делать |" if lang == "ru" else "| Section | Code | Next step |", "|---|---|---|"]
    for group in catalog.values():
        for code, path in sorted(group["codes"].items()):
            value = strings
            for part in path.split("."):
                value = value[part]
            if not isinstance(value, str) or not value.strip() or "{{" in value or not re.fullmatch("[a-z][a-z0-9_]{0,63}", code):
                raise ValueError((lang, code, path))
            text = " ".join(value.splitlines()).replace("|", r"\|")
            lines.append(f"| {group['title'][lang]} | `{code}` | {text} |")
    return "\n".join(lines)


def verify_installers():
    combined = (project.parent / "installer/install.sh").read_text()
    if combined != (root / "install.sh").read_text():
        raise ValueError("published and installer source files diverged")
    native = (project / "openwrt/install-entry.sh").read_text()
    if native not in combined:
        raise ValueError("stale OpenWrt entry")
    offline = (project.parent / "installer/keenetic-offline-install.sh").read_text()
    found = set(re.findall(r"\[(install_[a-z_]+)\]", combined + offline))
    if found != set(catalog["install"]["codes"]):
        raise ValueError("installer code mismatch", found)


# Guard only explicit producer sites. Dynamic messages and worker logs are
# intentionally not treated as public error identifiers.
def check_emitted_codes():
    public = project / "webui/web/public"
    families = {
        "update": "*update*", "revert": "*rollback*", "dns": "smartdns*",
        "health": "ip-health*", "mtproto": "*mtproto*", "ark": "ark*", "share": "*share*",
    }
    emitted = re.compile(
        r'''(?:throw new (?:RuntimeException|DomainException|InvalidArgumentException|LogicException)\(\s*'''
        r'''|['"](?:error|code)['"]\s*=>\s*|->fail\(\s*)['"]([a-z][a-z0-9_]{0,63})['"]'''
    )
    for family, glob in families.items():
        seen = set()
        for path in public.glob(glob + ".php"):
            seen.update(emitted.findall(path.read_text()))
        if not seen:
            raise ValueError("unscanned error producer", family)
        missing = seen - ({"ready"} if family == "dns" else set()) - set(catalog[family]["codes"])
        if missing:
            raise ValueError("missing service codes", family, sorted(missing))

    # Diagnostics results report protocol/time and normal availability, too.
    # "service_" is a prefix. Scan its actual action names below.
    statuses = {"ready", "none", "elapsed", "http", "service_"}
    all_codes = {code for section in catalog.values() for code in section["codes"]}
    for path in public.glob("*.php"):
        missing = set(emitted.findall(path.read_text())) - statuses - all_codes
        if missing:
            raise ValueError("unregistered PHP code", path.name, sorted(missing))
    runtime = (public / "strategy-picker-runtime.php").read_text()
    for action in re.findall(r"->service\('([a-z]+)'\)", runtime):
        if "service_" + action + "_failed" not in catalog["jobs"]["codes"]:
            raise ValueError("missing service action", action)

    # Live DNS workers emit bare identifiers on stdout. Their callers rely on
    # that protocol, so check these without adding human-readable prefixes.
    for path in (project / "asus/smartdns").glob("live-*.sh"):
        names = re.findall(r"\b\w+_fail\s+['\"]?([a-z][a-z_]{2,64})", path.read_text())
        absent = set(names) - set(catalog["dns"]["codes"])
        if absent:
            raise ValueError("unknown DNS worker code", path.name, sorted(absent))

    installer = project.parent / "installer"
    scripts = [installer / "install.sh", installer / "keenetic-offline-install.sh",
               project / "openwrt/install-entry.sh", src / "utils/mtproto-install.sh"]
    calls = re.compile(r'''(?<![A-Za-z0-9_])(?:fail|nfqws_native_fail|worker_fail) (?:['"])([^'"\n]+)''')
    for script in scripts:
        content = script.read_text()
        # Generated bundles are checked against the entry points separately.
        content = re.sub(r"^# BEGIN GENERATED [^\n]+\n.*?^# END GENERATED [^\n]+\n", "", content, flags=re.M | re.S)
        messages = calls.findall(content)
        if not messages:
            raise ValueError("no diagnostic sites", script.name)
        scope = "mtproto" if script == scripts[-1] else "install"
        for message in messages:
            match = re.match(r"^\[([a-z_]+)\] ", message)
            if not match or match[1] not in catalog[scope]["codes"]:
                raise ValueError("unregistered failure", script.name, message[:48])
        if scope == "mtproto":
            for en, ru in re.findall(r"\bfail '([^']+)' '([^']+)'", content):
                if en.split()[0] != ru.split()[0]:
                    raise ValueError("translated installer codes differ", en.split()[0])


def sync(write=False):
    verify_installers()
    check_emitted_codes()
    for lang, suffix in (("ru", ""), ("en", ".en")):
        name = "CANDIDATE" + suffix + ".md"
        document = (project.parent / "documentation" / name).read_text()
        start = document.index("<!-- error-catalog -->") + len("<!-- error-catalog -->")
        end = document.index("<!-- /error-catalog -->", start)
        expected = document[:start] + "\n" + table(lang) + "\n" + document[end:]
        for path in (root / name, project.parent / "documentation" / name):
            if write:
                path.write_text(expected)
            elif path.read_text() != expected:
                raise ValueError("outdated error table", path.name)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--write", action="store_true")
    parser.add_argument("--code", help="Look up an exact code from an offline report")
    parser.add_argument("--lang", choices=["ru", "en"], default="ru")
    options = parser.parse_args()
    if options.code is not None:
        token = options.code.strip().lower()
        tagged = re.fullmatch(r"\[([a-z0-9_]+)\]", token)
        if tagged:
            token = tagged[1]
        results = [line for line in table(options.lang).splitlines()[2:]
                   if f"`{token}`" in line.split("|")[2]]
        if not results:
            phrases = json.loads((src / "translations" / (options.lang + ".json")).read_text())
            print(phrases["diagnosis"]["unknown"])
            raise SystemExit(1)
        print("\n".join(results))
        raise SystemExit(0)
    sync(options.write)
    print("PASS error catalog RU/EN and installer messages")
