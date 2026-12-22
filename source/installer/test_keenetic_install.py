"""Exercise the common installer at its normal entry with isolated firmware and opkg."""
import hashlib
import re
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

import test_install


CORE = "nfqws2-keenetic"
WEB = "nfqws-keenetic-web"
PANEL = "nfqws2-keenetic-community"
ABI = {"mipsel-3.4": "mips", "mips-3.4": "mips", "aarch64-3.10": "aarch64"}
ENTRY = "opt/share/www/nfqws/nfqws-community/index.php"
PAIR = "keenetic-pairs.tsv"
DISCOVERY = [PAIR, PAIR + ".sig"]
RELEASE_URL = "https://github.com/madworldpay/nfqws2-asus-community/releases"
(WEB_VERSION, WEB_HASH), = re.findall(
    r'file="\$\{web\}_([0-9]+\.[0-9]+\.[0-9]+)_all_entware\.ipk"\s+'
    r'keenetic_stock_asset "\$file" ([a-f0-9]{64}) ',
    test_install.INSTALLER.read_text(),
)
WEB_FILE = f"{WEB}_{WEB_VERSION}_all_entware.ipk"
SERVICE = "opt/etc/init.d/S51nfqws2"
CONFIG = "opt/etc/nfqws2/nfqws2.conf"
FACTORY_INDEX = "opt/share/nfqws2-asus/keenetic-core-factory.sha256"
ENGINE = "opt/usr/bin/nfqws2"
PIDFILE = "opt/var/run/nfqws2.pid"
ACTOR = "proc/2456"

OPKG = r"""
import subprocess
args = sys.argv[1:]
if args[:1] == ["--tmp-dir"]:
    assert pathlib.Path(args[1]).is_dir()
    args = args[2:]
action = args[0]
if action == "print-architecture":
    print(state["arches"], end="")
elif action == "status":
    name = args[1]
    if name in state["packages"]:
        print("Package:", name)
        print("Version:", state["packages"][name])
        print("Status:", state.get("status", "install user installed"))
elif action == "compare-versions":
    sys.exit(subprocess.run(["dpkg", "--compare-versions", *args[1:]]).returncode)
elif action == "update":
    emit({"kind":"update"})
elif action == "--noaction" or action == "install":
    import tarfile
    if action == "--noaction":
        assert args[1] == "install"
        files = args[2:]
    else:
        files = args[1:]
    assert files and all(pathlib.Path(f).is_file() for f in files)
    if action == "--noaction":
        for file in map(pathlib.Path, files):
            if file.parent.name != "stock":
                continue
            def contents(path, prepared):
                with tarfile.open(path) as pkg:
                    control = pkg.extractfile("control.tar.gz").read()
                    version = pkg.extractfile("debian-binary").read()
                    with tarfile.open(fileobj=pkg.extractfile("data.tar.gz")) as payload:
                        result = {}
                        for m in payload:
                            key = m.name.removeprefix("./")
                            if prepared:
                                assert (m.uid, m.gid) == (0, 0), m
                            if m.isfile():
                                result[key] = (m.mode, m.mtime, payload.extractfile(m).read())
                            elif prepared:
                                assert not (work/"router"/key).is_dir(), key
                return control, version, result
            assert contents(work/"http"/file.name, False) == contents(file, True)
    emit({"kind": action, "files": [pathlib.Path(f).name for f in files]})
    if action == "install":
        if state["install_error"]:
            sys.exit(1)
        router = work/"router"
        for file in files:
            name, version, arch = pathlib.Path(file).name.split("_", 2)
            state["packages"][name] = version
            with tarfile.open(file) as pkg:
                with tarfile.open(fileobj=pkg.extractfile("data.tar.gz")) as payload:
                    for member in payload:
                        relative = pathlib.PurePosixPath(member.name)
                        if not relative.parts and member.isdir():
                            continue
                        assert relative.parts[0] == "opt" and ".." not in relative.parts
                        if member.isdir():
                            (router/relative).mkdir(parents=True, exist_ok=True)
                        elif member.isfile():
                            target = router/relative
                            target.parent.mkdir(parents=True, exist_ok=True)
                            target.write_bytes(payload.extractfile(member).read())
                            target.chmod(member.mode)
                        else:
                            raise AssertionError(member)
        state_path.write_text(json.dumps(state))
        # Model router service state, without running the fixture's firmware hooks.
        service = router/"opt/etc/init.d/S51nfqws2"
        service.write_bytes((work/"service-status").read_bytes())
        service.chmod(0o755)
else:
    raise AssertionError(args)
"""


class KeeneticReleasePairTests(unittest.TestCase):
    # Core package hashes from the signed Build 108-3 release.
    core_hashes = {
        "aarch64-3.10": "fb7727993b9b8be1ae78ad02a89927f11a1b915bc0f9ce063e728d206945e13f",
        "mips-3.4": "1439875f2fcfc8231c5741f880402e6205053f7a80f1b82de9645590d2cffd11",
        "mipsel-3.4": "1e09b97229d3de0394fed08b9be48d77c3466a5ef4e4a15069ed340207b35af7",
    }

    def read_pair(self, panel_version, arch, *, core_version="1.3.3+community108-1", hash_override=None):
        script = Path(__file__).with_name("install.sh").read_text()
        start = script.index("keenetic_modern_provider_rules() {")
        end = script.index("\n}\n", script.index("keenetic_read_pair() {", start)) + 2
        parser = script[start:end] + '\nkeenetic_read_pair "$1"'
        # This exercises the row selection after signature verification.
        with tempfile.TemporaryDirectory() as work:
            rows = [
                "\t".join((abi, core_version, hash_override if index == 0 and hash_override else digest,
                           panel_version, str(index + 1) * 64))
                for index, (abi, digest) in enumerate(self.core_hashes.items())
            ]
            (Path(work) / "keenetic-pairs.tsv").write_text("\n".join(rows) + "\n")
            return subprocess.run(["sh", "-c", parser, "keenetic-pair-test", arch],
                                  env={"WORK": work, "PATH": os.defpath},
                                  text=True, capture_output=True, check=False)

    def test_release_channel_keeps_mipsel_separate_from_mips(self):
        script = Path(__file__).with_name("install.sh").read_text()
        start = script.index('keenetic_channel() {')
        channel = script[start:script.index('keenetic_read_pair() {', start)]
        for abi, expected in [('mips-3.4', 'build128'), ('mipsel-3.4', 'latest'), ('aarch64-3.10', 'latest')]:
            result = subprocess.run(['sh','-c',channel+'keenetic_channel "$1"', 'test', abi],
                                    check=True,capture_output=True,text=True)
            self.assertEqual(result.stdout.strip(), expected)
            selected = self.read_pair('1.5.4+b129-5',abi,core_version='1.5.4+community129-1')
            self.assertEqual(selected.returncode == 0, expected=='latest')
            old = self.read_pair('1.5.3+b128-5',abi,core_version='1.5.3+community128-1')
            self.assertEqual(old.returncode,0)

    def test_build109_accepts_existing_core_for_each_abi(self):
        for index, (arch, digest) in enumerate(self.core_hashes.items()):
            with self.subTest(arch=arch):
                result = self.read_pair("1.3.3+b109-3", arch)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout.split(), ["1.3.3+community108-1", digest,
                    "1.3.3+b109-3", str(index + 1) * 64, "109"])

    def test_build109_rejects_unknown_core_even_on_same_number_or_different_abi_row(self):
        for overrides in ({"hash_override": "0" * 64}, {"core_version": "1.3.3+community109-1"}):
            with self.subTest(overrides=overrides):
                result = self.read_pair("1.3.3+b109-3", "mipsel-3.4", **overrides)
                self.assertNotEqual(result.returncode, 0)
                self.assertEqual(result.stdout, "")

    def test_historical_pair_keeps_equal_build_requirement(self):
        original = self.read_pair("1.3.3+b108-3", "aarch64-3.10")
        self.assertEqual(original.returncode, 0, original.stderr)
        self.assertEqual(original.stdout.split()[-1], "108")
        mismatched = self.read_pair("1.3.3+b129-3", "aarch64-3.10")
        self.assertNotEqual(mismatched.returncode, 0)
        self.assertEqual(mismatched.stdout, "")

    def test_modern_provider_and_retained_core(self):
        arch = "mipsel-3.4"
        for provider in ("1.5.2", "1.5.3", "1.6.0"):
            with self.subTest(provider=provider):
                result = self.read_pair(f"{provider}+b113-1", arch,
                                        core_version=f"{provider}+community112-1")
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout.split()[-1], "113")
        for provider in ("1.5.1", "1.05.2", "1.5.02"):
            with self.subTest(provider=provider):
                result = self.read_pair(f"{provider}+b112-4", arch,
                                        core_version=f"{provider}+community112-1")
                self.assertNotEqual(result.returncode, 0)
                self.assertEqual(result.stdout, "")


class KeeneticConsumedStageTests(unittest.TestCase):
    def test_consumed_signed_offer_compares_only_the_selected_package_pair(self):
        php = os.environ.get("NFQWS_TEST_PHP") or shutil.which("php")
        self.assertIsNotNone(php, "PHP is required for the embedded installer regression")
        installer = test_install.INSTALLER.read_text()
        start = installer.index("function sameSelectedPair(")
        end = installer.index("function consumedLegacyOffer(", start)
        helper = installer[start:end]
        pair = {
            "core": "1.6.2+community151-1",
            "panel": "1.6.2+b153-5",
            "core_order": [151, 1],
            "panel_order": [153, 5],
            "archives": {"a" * 64 + ".ipk": "a" * 64,
                         "b" * 64 + ".ipk": "b" * 64},
            "manifest_hash": "1" * 64,
            "signature_hash": "2" * 64,
        }
        other_metadata = dict(pair, manifest_hash="3" * 64, signature_hash="4" * 64)
        other_archives = dict(other_metadata, archives={
            "a" * 64 + ".ipk": "a" * 64, "c" * 64 + ".ipk": "c" * 64})
        other_version = dict(other_metadata, panel="1.6.2+b152-5", panel_order=[152, 5])
        encoded = json.dumps([pair, other_metadata, other_archives, other_version])
        script = "<?php\n" + helper + "\n$p=json_decode(" + repr(encoded) + ",true);\n"
        script += "echo json_encode([sameSelectedPair($p[0],$p[1]),sameSelectedPair($p[0],$p[2]),sameSelectedPair($p[0],$p[3])]);"
        result = subprocess.run([php, "-n"], input=script, text=True,
                                capture_output=True, check=True, timeout=15)
        self.assertEqual(json.loads(result.stdout), [True, False, False])


class KeeneticInstallTests(unittest.TestCase):
    def setUp(self):
        configured_release = os.environ.get("NFQWS_TEST_KEENETIC_RELEASE")
        release = Path(configured_release) if configured_release else test_install.ROOT
        self.release = release
        manifest = release/"release-prepared"/PAIR
        if not configured_release and not manifest.is_file():
            self.skipTest("Set NFQWS_TEST_KEENETIC_RELEASE to a prepared signed release")
        self.assertTrue(manifest.is_file(), manifest)
        self.versions = {}
        for row in manifest.read_text().splitlines():
            abi, core_version, _, panel_version, _ = row.split("\t")
            self.versions[abi] = core_version, panel_version
        self.assertEqual(set(self.versions), set(ABI))
        self.version = self.versions["mipsel-3.4"][1]
        self.build = self.version.split("+b", 1)[1].split("-", 1)[0]

        # The three-row format is required by old verifiers. A retained ABI
        # consumes both the manifest and the packages from its last release.
        self.retained = {}
        if int(self.build) > 128:
            legacy = Path(os.environ.get("NFQWS_TEST_KEENETIC_RETAINED", release/"build128"))
            previous = legacy/PAIR
            for row in previous.read_text().splitlines():
                abi, core_version, _, panel_version, _ = row.split("\t")
                if abi == "mips-3.4":
                    self.assertIn("+b128-", panel_version)
                    self.retained[abi] = legacy
                    self.versions[abi] = core_version, panel_version
            self.assertIn("mips-3.4", self.retained)
            self.assertGreater(int(self.build), 128)

        f = self.fixture = test_install.InstallerTests()
        f.setUp()
        self.addCleanup(f.doCleanups)
        f.state.update(model="KN-1711", packages={})
        for asus_file in (SERVICE, "opt/etc/init.d/S81nfqws-asus-web", "opt/lib/opkg/info/nfqws2-asus.list"):
            (f.router/asus_file).unlink()
        self.set_abi("mipsel-3.4")
        files = [manifest, manifest.with_name(PAIR + ".sig"), release/"cache"/WEB_FILE]
        for abi in ABI:
            core_file, _, panel_file = self.names(abi)
            folder = self.retained.get(abi, release/"keenetic")
            files.extend((folder/core_file, folder/panel_file))
        self.assertEqual(hashlib.sha256((release/"cache"/WEB_FILE).read_bytes()).hexdigest(), WEB_HASH)
        for file in files:
            self.assertTrue(file.is_file(), file)
            (f.http/file.name).symlink_to(file.resolve())
        for old in self.retained.values():
            for asset in DISCOVERY:
                self.assertTrue((old/asset).is_file())
                (f.http/("build128-"+asset)).symlink_to((old/asset).resolve())
        f.tool("ndmc", 'assert sys.argv[1:] == ["-c", "show version"]; print(" hw_id:", state["model"])')
        body = test_install.INSTALLER.read_text()
        # Redirect hardware probes, as in the ASUS tests. Preserve the real dispatcher.
        body = body.replace("/bin/ndmc", str(f.bin/"ndmc"))
        body = body.replace("/etc/openwrt_release", str(f.router/"openwrt_release"))
        body = body.replace("$(id -u)", "0")
        f.tool("opkg", OPKG, f.router/"opt/bin/opkg")
        f.tool("curl", r'''
import shutil
args = sys.argv[1:]
url = args[-1]
assert "-k" not in args and "--insecure" not in args
assert args[args.index("--proto")+1] == "=https"
assert args[args.index("--proto-redir")+1] == "=https"
name = url.rsplit("/", 1)[1]
emit({"kind":"download","file":name,"url":url})
if "/download/build128/" in url and name in ("keenetic-pairs.tsv", "keenetic-pairs.tsv.sig"):
    name = "build128-"+name
shutil.copyfile(work/"http"/name, args[args.index("-o")+1])
''')
        for folder in ("opt/lib/php8", "opt/share"):
            (f.router/folder).mkdir(parents=True)
        for directory in (f.router/"opt").rglob("*"):
            if directory.is_dir():
                directory.chmod(0o755)
        (f.router/"opt").chmod(0o755)
        for module in ("openssl", "session"):
            (f.router/f"opt/lib/php8/{module}.so").touch()
        f.tool("php-cgi", 'print("ready")', f.router/"opt/bin/php-cgi")
        f.tool("ip", """
if sys.argv[1:] == ["-4", "route", "show", "default"]:
    print("default via 192.0.2.1 dev eth-fixture metric 10")
else:
    assert sys.argv[1:] == ["-f", "inet6", "addr", "show", "dev", "eth-fixture"]
""")
        # BusyBox stat reports the simulated root-owned Entware files.
        f.tool("busybox", """
assert sys.argv[1:3] == ["stat", "-t"]
p = pathlib.Path(sys.argv[3])
s = p.stat()
print(p, s.st_size, s.st_blocks, f"{s.st_mode:x}", 0, 0, s.st_dev, s.st_ino, s.st_nlink)
""", f.router/"opt/bin/busybox")
        body = body.replace("for path in /opt /opt/etc", "for path in " + str(f.router/"opt") + " /opt/etc")
        f.tool("service-status", """
import shutil
router = work/"router"
actor = router/"proc/2456"
pidfile = router/"opt/var/run/nfqws2.pid"
action = sys.argv[1]
if action == "status":
    print("Service NFQWS2 is running" if pidfile.is_file() else "Service NFQWS2 is stopped")
elif action == "stop":
    pidfile.unlink()
    shutil.rmtree(actor)
    emit({"kind":"service","action":action})
elif action == "start":
    actor.mkdir()
    (actor/"exe").symlink_to(router/"opt/usr/bin/nfqws2")
    (actor/"stat").write_text("2456 (nfqws2) S " + "0 " * 18 + "200\\n")
    pidfile.write_text("2456\\n")
    emit({"kind":"service","action":action})
else:
    raise AssertionError(action)
""", f.work/"service-status")
        f.installer = f.work/"common-entry.sh"
        f.installer.write_text(body)

    def names(self, abi):
        core_version, panel_version = self.versions[abi]
        return [f"{CORE}_{core_version}_{abi}.ipk", WEB_FILE, f"{PANEL}_{panel_version}_{abi}.ipk"]

    def install_service_boundary(self):
        f = self.fixture
        path = f.router/SERVICE
        shutil.copyfile(f.work/"service-status", path)
        path.chmod(0o755)

    def set_abi(self, abi):
        self.fixture.state.update(cpu=ABI[abi], arches=f"arch all 100\narch {abi} 150\n")

    def assert_downloads(self, abi):
        core, web, panel = self.names(abi)
        build = "128" if abi in self.retained else self.build
        prefix = f"{RELEASE_URL}/download/build{build}"
        channel = prefix if abi in self.retained else f"{RELEASE_URL}/latest/download"
        expected = [f"{channel}/{name}" for name in DISCOVERY]
        expected += [f"{prefix}/{core}",
                     f"https://github.com/nfqws/nfqws-keenetic-web/releases/download/v{WEB_VERSION}/{web}",
                     f"{prefix}/{panel}"]
        self.assertEqual([v["url"] for v in self.fixture.events], expected)

    def test_package_selection_on_all_three_architectures_is_read_only(self):
        f = self.fixture
        (f.router/"openwrt_release").touch()
        for abi in ABI:
            with self.subTest(abi=abi):
                self.set_abi(abi)
                f.state["model"] = "NC-1812" if abi == "aarch64-3.10" else "KN-1711"
                f.log.unlink(missing_ok=True)
                r = f.execute("--check")
                self.assertEqual(r.returncode, 0, r.stdout+r.stderr)
                self.assertIn(f.state["model"], r.stdout)
                self.assert_downloads(abi)

    def assert_factory_install(self, abi, result):
        f = self.fixture
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        expected_build = "128" if abi in self.retained else self.build
        self.assertIn(f"Пакеты Build {expected_build} установлены", result.stdout)
        self.assertTrue((f.router/ENTRY).is_file())
        core_version, panel_version = self.versions[abi]
        state = json.loads(f.state_path.read_text())
        self.assertEqual(state["packages"], {CORE: core_version, WEB: WEB_VERSION, PANEL: panel_version})
        config = (f.router/CONFIG).read_text()
        self.assertIn('ISP_INTERFACE="eth-fixture"', config)
        self.assertIn("IPV6_ENABLED=0", config)
        self.assertEqual(list((f.router/"proc").glob("[0-9]*")), [])
        self.assertTrue(all(row["kind"] != "service" for row in f.events))

    def assert_clean_network_install(self, abi, model):
        f = self.fixture
        self.set_abi(abi)
        f.state["model"] = model
        self.assert_factory_install(abi, f.execute())
        self.assertEqual([row["files"] for row in f.events if row["kind"] == "install"], [self.names(abi)])

    def test_clean_arm64_install_from_signed_release(self):
        self.assert_clean_network_install("aarch64-3.10", "NC-1812")

    def test_clean_big_endian_mips_install_from_signed_release(self):
        self.assert_clean_network_install("mips-3.4", "KN-1910")

    def test_clean_install_uses_usb_asset_then_repeated_install_is_a_noop(self):
        f = self.fixture
        names = self.names("mipsel-3.4")
        usb = f.router/"opt/packages"
        usb.mkdir()
        shutil.copyfile(f.http/names[-1], usb/names[-1])
        self.assert_factory_install("mipsel-3.4", f.execute())
        self.assertEqual([v["file"] for v in f.events if v["kind"] == "download"], DISCOVERY + names[:2])
        self.assertEqual([v["files"] for v in f.events if v["kind"] in ("--noaction", "install")], [names, names])
        f.state = json.loads(f.state_path.read_text())
        f.log.unlink()
        r = f.execute()
        self.assertEqual(r.returncode, 0, r.stdout+r.stderr)
        self.assertIn("уже установлен", r.stdout)
        self.assertEqual([v["file"] for v in f.events], DISCOVERY)

    def test_keeneticos_prefers_vendor_feed_but_accepts_the_registered_base_abi(self):
        f = self.fixture
        for abi in ABI:
            self.set_abi(abi)
            f.state["model"] = "NC-1812" if abi == "aarch64-3.10" else "KN-1711"
            for priority in (200, 150):
                with self.subTest(abi=abi, priority=priority):
                    f.state["arches"] = f"arch all 100\narch {abi} 150\narch {abi}_kn {priority}\n"
                    f.log.unlink(missing_ok=True)
                    result = f.execute("--check")
                    self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                    self.assert_downloads(abi)

    def test_vendor_feed_needs_its_base_abi_to_accept_an_ipk(self):
        f = self.fixture
        for arches in (
            "arch mipsel-3.4_kn 200\n",
            "arch mipsel-3.4 0\narch mipsel-3.4_kn 200\n",
            "arch mipsel-3.4 150\narch mips-3.4_kn 200\n",
            "arch mipsel-3.4 150\narch mipsel-3.4_kn 200\narch unsupported 200\n",
        ):
            with self.subTest(arches=arches):
                f.state["arches"] = "arch all 100\n" + arches
                result = f.execute("--check")
                self.assertNotEqual(result.returncode, 0)
                self.assertFalse(f.events)

    def test_existing_stock_packages_and_newer_web_are_retained(self):
        f = self.fixture
        f.state["packages"] = {CORE: self.versions["mipsel-3.4"][0], WEB: "3.0.25"}
        (f.router/CONFIG).write_text("retained owner configuration\n")
        (f.router/CONFIG).chmod(0o644)
        self.install_service_boundary()
        r = f.execute()
        self.assertEqual(r.returncode, 0, r.stdout+r.stderr)
        self.assertEqual([v["files"] for v in f.events if v["kind"] == "install"], [[self.names("mipsel-3.4")[-1]]])
        self.assertEqual((f.router/CONFIG).read_text(), "retained owner configuration\n")
        self.assertEqual(json.loads(f.state_path.read_text())["packages"][WEB], "3.0.25")

    def stage_signed_pair(self, release, abi):
        f = self.fixture
        manifest = release/"release-prepared"/PAIR
        row, = [line.split("\t") for line in manifest.read_text().splitlines() if line.startswith(abi+"\t")]
        _, core, _, panel, _ = row
        packages = [f"{CORE}_{core}_{abi}.ipk", f"{PANEL}_{panel}_{abi}.ipk"]
        for source in [manifest, manifest.with_name(PAIR+".sig"), *(release/"keenetic"/name for name in packages)]:
            self.assertTrue(source.is_file(), source)
            target = f.http/source.name
            target.unlink(missing_ok=True)
            target.symlink_to(source.resolve())
        return {CORE: core, PANEL: panel, WEB: WEB_VERSION}

    def prepare_community_upgrade(self, abi, model, force_core_upgrade=False):
        f = self.fixture
        previous = os.environ.get("NFQWS_TEST_KEENETIC_PREVIOUS_RELEASE")
        if previous:
            self.set_abi(abi)
            f.state["model"] = model
            previous_packages = self.stage_signed_pair(Path(previous), abi)
            r = f.execute()
            self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
            self.assertEqual(json.loads(f.state_path.read_text())["packages"], previous_packages)
        else:
            # Simulate older inventory over a signed package's real resources when
            # the previous signed release is unavailable on the test machine.
            self.assert_clean_network_install(abi, model)
            previous_packages = {CORE: "1.3.3+community1-1", PANEL: "1.3.3+b1-5", WEB: WEB_VERSION}
        f.state = json.loads(f.state_path.read_text())
        if force_core_upgrade and previous_packages[CORE] == self.versions[abi][0]:
            previous_packages[CORE] = "1.3.3+community1-1"
        f.state["packages"] = previous_packages
        self.stage_signed_pair(self.release, abi)
        f.log.unlink(missing_ok=True)
        return previous_packages

    def assert_expanded_factory_upgrade(self, abi, model):
        f = self.fixture
        previous = self.prepare_community_upgrade(abi, model)
        self.assertEqual(len((f.router/FACTORY_INDEX).read_text().splitlines()), 21)
        old_files = {
            CONFIG: (f.router/CONFIG).read_bytes() + b"\n# owner configuration\n",
            "opt/etc/nfqws2/lists/user.list": b"owner.example\n",
            "opt/etc/nfqws2/lists/auto.list": b"auto.example\n",
            "opt/etc/nfqws2/lists/exclude.list": b"exclude.example\n",
            "opt/etc/nfqws2/lists/ipset.list": b"192.0.2.0/24\n",
            "opt/etc/nfqws2/lists/ipset_exclude.list": b"198.51.100.0/24\n",
            "opt/etc/nfqws2/lists/custom-user.list": b"custom.example\n",
            "opt/etc/nfqws-asus-web/device-profiles-lab/active.json": b'{"fixture":"active groups"}\n',
            "opt/etc/nfqws-asus-web/device-profiles-lab/draft.json": b'{"fixture":"pending edits"}\n',
            "opt/etc/nfqws-asus-web/device-profiles-lab/library/owner-strategy.json": b'{"fixture":"custom strategy"}\n',
            "opt/etc/nfqws-asus-web/smartdns/draft.json": b'{"fixture":"smartdns draft"}\n',
        }
        for relative, contents in old_files.items():
            path = f.router/relative
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(contents)
            path.chmod(0o644)
        actor = f.router/ACTOR
        actor.mkdir()
        (actor/"exe").symlink_to(f.router/ENGINE)
        (actor/"stat").write_text("2456 (nfqws2) S " + "0 " * 18 + "100\n")
        pidfile = f.router/PIDFILE
        pidfile.parent.mkdir(parents=True, exist_ok=True)
        pidfile.write_text("2456\n")

        core, _, panel = self.names(abi)
        core_version, panel_version = self.versions[abi]
        core_changes = previous[CORE] != core_version
        packages = [core, panel] if core_changes else [panel]
        r = f.execute("--check")
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.assertEqual([row["file"] for row in f.events], DISCOVERY + [core, panel])
        self.assertEqual(json.loads(f.state_path.read_text())["packages"], previous)
        f.log.unlink()
        r = f.execute()
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.assertIn(f"Пакеты Build {self.build} установлены", r.stdout)
        self.assertEqual([row["files"] for row in f.events if row["kind"] in ("--noaction", "install")], [packages, packages])
        self.assertEqual([row["action"] for row in f.events if row["kind"] == "service"], ["stop", "start"] if core_changes else [])
        self.assertEqual(pidfile.read_text(), "2456\n")
        self.assertEqual(json.loads(f.state_path.read_text())["packages"], {CORE: core_version, PANEL: panel_version, WEB: WEB_VERSION})
        for relative, contents in old_files.items():
            self.assertEqual((f.router/relative).read_bytes(), contents, relative)
        f.state = json.loads(f.state_path.read_text())
        f.log.unlink()
        r = f.execute()
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.assertIn("уже установлен", r.stdout)
        self.assertEqual([row["file"] for row in f.events], DISCOVERY)

    def test_expanded_factory_arm64_upgrade_preserves_owner_files(self):
        self.assert_expanded_factory_upgrade("aarch64-3.10", "NC-1812")

    def test_expanded_factory_mipsel_upgrade_preserves_owner_files(self):
        self.assert_expanded_factory_upgrade("mipsel-3.4", "KN-1711")

    def assert_factory_refused(self):
        f = self.fixture
        f.log.unlink(missing_ok=True)
        result = f.execute()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("Не удалось подтвердить штатные Lua и файлы ядра", result.stdout + result.stderr)
        self.assertFalse(any(row["kind"] in ("install", "service") for row in f.events))
        self.assertEqual(json.loads(f.state_path.read_text())["packages"], f.state["packages"])

    def test_expanded_factory_rejects_changed_resources_and_incomplete_index(self):
        f = self.fixture
        self.prepare_community_upgrade("mipsel-3.4", "KN-1711", force_core_upgrade=True)
        index = f.router/FACTORY_INDEX
        original = index.read_text()
        rows = original.splitlines()
        self.assertEqual(len(rows), 21)
        blob = f.router/"opt/etc/nfqws2/blobs/quic_initial2.bin"
        contents = blob.read_bytes()
        blob.write_bytes(b"owner-modified blob")
        self.assert_factory_refused()
        self.assertEqual(blob.read_bytes(), b"owner-modified blob")
        blob.write_bytes(contents)

        # A duplicate or unknown path must not replace a required index entry.
        target = next(row for row in rows if row.endswith("blobs/quic_initial2.bin"))
        for replacement in (rows[0], target.replace("blobs/quic_initial2.bin", "lists/user.list"), "bad_hash  blobs/quic_initial2.bin"):
            with self.subTest(replacement=replacement):
                index.write_text(original.replace(target, replacement))
                self.assert_factory_refused()
        index.write_text(original)
        blob.unlink()
        blob.symlink_to(f.owner_file)
        self.assert_factory_refused()
        self.assertTrue(blob.is_symlink())

    def test_legacy_factory_layout_refuses_a_collision_and_can_upgrade(self):
        f = self.fixture
        self.prepare_community_upgrade("mipsel-3.4", "KN-1711", force_core_upgrade=True)
        index = f.router/FACTORY_INDEX
        legacy = []
        for row in index.read_text().splitlines():
            relative = row.split()[1]
            if relative.startswith("lua/") or relative in ("blobs/quic_initial.bin", "blobs/tls_clienthello.bin"):
                legacy.append(row)
            else:
                (f.router/"opt/etc/nfqws2"/relative).unlink()
        self.assertEqual(len(legacy), 8)
        index.write_text("\n".join(legacy)+"\n")
        collision = f.router/"opt/etc/nfqws2/blobs/quic_initial2.bin"
        collision.write_bytes(b"existing user blob")
        self.assert_factory_refused()
        self.assertEqual(collision.read_bytes(), b"existing user blob")
        collision.unlink()
        f.log.unlink()
        result = f.execute()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn(f"Пакеты Build {self.build} установлены", result.stdout)
        self.assertTrue(collision.is_file())

    def test_newer_conflicting_broken_or_ambiguous_targets_stop_before_download(self):
        f = self.fixture
        newer_panel = self.version.replace(f"+b{self.build}-", f"+b{int(self.build) + 1}-")
        major, minor, patch = (int(value) for value in self.versions["mipsel-3.4"][0].split("+", 1)[0].split("."))
        newer_core = f"{major}.{minor}.{patch + 1}"
        for changes, downloads in [
            ({"packages": {CORE: newer_core}}, DISCOVERY),
            ({"packages": {PANEL: newer_panel}}, DISCOVERY),
            ({"packages": {"nfqws2-asus": "1"}}, DISCOVERY),
            ({"packages": {PANEL: self.version}, "status": "install user unpacked"}, DISCOVERY),
            ({"arches": "arch mipsel-3.4 110\narch mips-3.4 110\n"}, []),
            ({"model": "unidentified"}, []),
        ]:
            with self.subTest(changes=changes):
                original = f.state.copy()
                f.state.update(changes)
                f.log.unlink(missing_ok=True)
                r = f.execute()
                self.assertNotEqual(r.returncode, 0)
                self.assertEqual([v["file"] for v in f.events], downloads)
                f.state = original

    def test_changed_package_bytes_never_reach_opkg(self):
        f = self.fixture
        name = self.names("mipsel-3.4")[-1]
        path = f.http/name
        path.unlink()
        path.write_bytes(b"wrong")
        r = f.execute()
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("Контрольная сумма", r.stderr)
        self.assertTrue(all(v["kind"] == "download" for v in f.events))

    def test_damaged_release_signature_stops_before_any_ipk_download(self):
        f = self.fixture
        path = f.http/(PAIR + ".sig")
        signature = path.read_bytes()
        self.assertEqual(len(signature), 384)
        path.unlink()
        path.write_bytes(signature[:-1] + bytes([signature[-1] ^ 1]))
        r = f.execute("--check")
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("подпись выпуска", r.stderr)
        self.assertEqual([v["file"] for v in f.events], DISCOVERY)

    def test_stock_repack_failure_preserves_installed_packages(self):
        f = self.fixture
        f.tool("tar", 'args=sys.argv[1:]\nif "-tzf" in args: sys.exit(1)\nos.execv("/usr/bin/tar", ["tar", *args])')
        r = f.execute()
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("подготовить штатный пакет", r.stderr)
        self.assertFalse(any(v["kind"] in ("--noaction", "install") for v in f.events))

    def test_failed_native_upgrade_restores_the_unchanged_running_core(self):
        f = self.fixture
        f.state.update(packages={CORE: "1.3.3", WEB: "3.0.25"}, install_error=True)
        original_files = {CONFIG: b'ISP_INTERFACE="old-lan"\n', ENGINE: b"old engine fixture"}
        for relative, contents in original_files.items():
            p = f.router/relative
            p.parent.mkdir(parents=True, exist_ok=True)
            p.write_bytes(contents)
            p.chmod(0o644)
        self.install_service_boundary()
        original_files[SERVICE] = (f.router/SERVICE).read_bytes()
        old_actor = f.router/ACTOR
        old_actor.mkdir()
        (old_actor/"exe").symlink_to(f.router/ENGINE)
        (old_actor/"stat").write_text("2456 (nfqws2) S " + "0 " * 18 + "100\n")
        pidfile = f.router/PIDFILE
        pidfile.parent.mkdir(parents=True)
        pidfile.write_text("2456\n")

        r = f.execute()
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("opkg сообщил об ошибке", r.stdout + r.stderr)
        self.assertIn("Запущена прежняя служба NFQWS2", r.stdout)
        self.assertEqual([row["action"] for row in f.events if row["kind"] == "service"], ["stop", "start"])
        self.assertEqual((old_actor/"stat").read_text().split()[-1], "200")
        self.assertEqual(pidfile.read_text(), "2456\n")
        self.assertEqual(json.loads(f.state_path.read_text())["packages"], f.state["packages"])
        for relative, contents in original_files.items():
            self.assertEqual((f.router/relative).read_bytes(), contents)
        self.assertFalse((f.router/ENTRY).exists())

    def test_failed_native_transaction_reports_failure(self):
        f = self.fixture
        f.state["install_error"] = True
        r = f.execute()
        self.assertNotEqual(r.returncode, 0)
        self.assertNotIn("Готово", r.stdout)
        self.assertIn("opkg сообщил об ошибке", r.stdout + r.stderr)
        self.assertEqual([row["files"] for row in f.events if row["kind"] == "install"], [self.names("mipsel-3.4")])
        self.assertFalse((f.router/ENTRY).exists())


if __name__ == "__main__":
    unittest.main()
