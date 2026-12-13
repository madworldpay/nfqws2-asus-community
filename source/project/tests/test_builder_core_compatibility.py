"""Verify the ASUS component compatibility contract without building an IPK."""

import importlib.util
import json
from pathlib import Path
import unittest


ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location('asus_builder', ROOT / 'asus/build.py')
BUILDER = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(BUILDER)
LIBRARY = 'opt/lib/nfqws2-asus/'
SHARED = 'opt/share/nfqws2-asus/'
WEB = 'opt/share/nfqws-asus-web/'
FACTORY = 'opt/usr/bin/nfqws2'
BASELINE = SHARED + 'report-baseline.json'
MARKER = SHARED + 'core-compatibility.json'
CONFIG = 'opt/etc/nfqws2/nfqws2.conf.notactive'


def fixture_payload(build):
    paths = (
        FACTORY, SHARED + 'update-release-key.pem',
        'opt/etc/init.d/S51nfqws2', CONFIG,
        LIBRARY + 'args.sh', LIBRARY + 'platform.sh', LIBRARY + 'lifecycle.sh',
        LIBRARY + 'device-profiles-entware.sh', LIBRARY + 'ip-health/runtime.sh',
        LIBRARY + 'ip-health/worker.php', LIBRARY + 'ip-health-sockets/control.sh',
        WEB + 'core-runtime.php', WEB + 'device-profiles-runtime.php',
        WEB + 'ip-health-runtime.php', WEB + 'ip-health-sockets.php',
        WEB + 'update-lifecycle.php', WEB + 'support-report-io.php',
        WEB + 'support-report-platform.php', WEB + 'assets/index.js',
        'opt/etc/nfqws2/lua/zapret-lib.lua', 'opt/etc/nfqws2/lists/user.list.notactive',
        SHARED + 'factory/lua/zapret-lib.lua', SHARED + 'factory/lists/sample.list.gz',
        SHARED + 'defaults/blobs/tls.bin',
    )
    payload = {path: (path.encode('ascii'), 0o644) for path in paths}
    payload[FACTORY] = (b'factory executable', 0o755)
    payload[BASELINE] = (json.dumps({
        'schema_version': 1,
        'package_version': BUILDER.package_version(build),
        'web_version': BUILDER.WEB_VERSION,
        'engine': {'elf_class': 2, 'elf_machine': 183},
        'resources': {},
        'package_lists': {},
        'stock_strategy': {},
    }).encode('ascii'), 0o644)
    return payload


def compatibility(payload):
    prepared = payload.copy()
    BUILDER.add_core_component_payload(prepared)
    assert prepared[BASELINE] == payload[BASELINE]
    return json.loads(prepared[MARKER][0])['compatibility']


class CoreCompatibilityTests(unittest.TestCase):
    def test_build_only_change_keeps_compatibility(self):
        previous = fixture_payload(119)
        next_build = dict(reversed(list(fixture_payload(120).items())))
        next_build[WEB + 'assets/index.js'] = (b'different static panel', 0o644)
        self.assertNotEqual(previous[BASELINE], next_build[BASELINE])
        self.assertEqual(compatibility(previous), compatibility(next_build))

    def test_runtime_changes_require_a_new_compatibility(self):
        previous = fixture_payload(119)
        expected = compatibility(previous)
        for path in (
            FACTORY, CONFIG, LIBRARY + 'args.sh', LIBRARY + 'ip-health/worker.php',
            WEB + 'device-profiles-runtime.php', 'opt/etc/nfqws2/lua/zapret-lib.lua',
            'opt/etc/nfqws2/lists/user.list.notactive', SHARED + 'factory/lua/zapret-lib.lua',
            SHARED + 'factory/lists/sample.list.gz', SHARED + 'defaults/blobs/tls.bin',
        ):
            original, mode = previous[path]
            with self.subTest(path=path, change='content'):
                modified = previous | {path: (original + b' changed', mode)}
                self.assertNotEqual(expected, compatibility(modified))
            with self.subTest(path=path, change='mode'):
                modified = previous | {path: (original, mode ^ 0o100)}
                self.assertNotEqual(expected, compatibility(modified))

        report = json.loads(previous[BASELINE][0])
        report['engine']['elf_machine'] = 40
        modified = previous | {BASELINE: (json.dumps(report).encode('ascii'), 0o644)}
        self.assertNotEqual(expected, compatibility(modified))


if __name__ == '__main__':
    unittest.main()
