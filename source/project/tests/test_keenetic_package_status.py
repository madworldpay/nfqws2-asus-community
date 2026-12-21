"""MIPS package identity comes from the same stable installed opkg database."""
import json
import os
from pathlib import Path
import runpy
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, PUBLIC


ROOT = PUBLIC.parents[2]
HELPER = ROOT / 'keenetic/entware-package-status.php'
PANEL = 'nfqws2-keenetic-community'
RECORD = ('Package: ' + PANEL + '\nVersion: 1.6.2+b153-5\n'
          'Status: install user installed\nArchitecture: mipsel-3.4\n\n')


class KeeneticPackageStatusTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.opt = Path(self.tmp.name)
        self.database = self.opt / 'lib/opkg/status'
        self.database.parent.mkdir(parents=True, mode=0o755)
        (self.opt / 'lib').chmod(0o755)
        self.database.parent.chmod(0o755)
        self.write(RECORD)

    def write(self, text):
        self.database.write_text(text)
        self.database.chmod(0o644)

    def installed(self, name=PANEL):
        code = """require $argv[1].'/platform.php';require $argv[1].'/entware-package.php';
        require $argv[2];echo json_encode(NfqwsKeeneticPackageStatus::installed($argv[3],$argv[4],(int)$argv[5]));"""
        result = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC), str(HELPER), name,
                                 str(self.opt), str(os.getuid())], capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, '')
        return json.loads(result.stdout)

    def test_selects_an_exact_installed_mips_package(self):
        self.write('Package: other\nVersion: 1.0\nStatus: hold user installed\nArchitecture: all\n\n' + RECORD)
        self.assertEqual(self.installed(), {'version': '1.6.2+b153-5', 'architecture': 'mipsel-3.4'})
        self.assertEqual(self.installed('other'), {'version': '1.0', 'architecture': 'all'})
        self.assertIsNone(self.installed('missing'))

    def test_rejects_noninstalled_or_duplicate_records(self):
        self.write(RECORD.replace('install user installed', 'install user unpacked'))
        self.assertIsNone(self.installed())
        self.write(RECORD + RECORD)
        self.assertIsNone(self.installed())

    def test_rejects_unsafe_writable_or_linked_database(self):
        self.database.chmod(0o666)
        self.assertIsNone(self.installed())
        self.database.chmod(0o644)
        linked = self.database.with_name('other-status')
        os.link(self.database, linked)
        self.assertIsNone(self.installed())
        linked.unlink()
        self.database.rename(linked)
        self.database.symlink_to(linked)
        self.assertIsNone(self.installed())

    def test_rejects_incomplete_database_and_invalid_package_name(self):
        self.write(RECORD.rstrip('\n'))
        self.assertIsNone(self.installed())
        self.write(RECORD)
        self.assertIsNone(self.installed('../invalid'))

    def test_mips_package_uses_local_lookup_with_opkg_fallback(self):
        build = runpy.run_path(str(ROOT / 'keenetic/build.py'))
        path = build['WEB'] + '/entware-package.php'
        original = (PUBLIC / 'entware-package.php').read_bytes(), 0o644
        files = {path: original}
        build['add_keenetic_mips_package_status'](files, 'aarch64-3.10')
        self.assertEqual(files, {path: original})
        build['add_keenetic_mips_package_status'](files, 'mipsel-3.4')
        payload = files[path][0]
        self.assertIn(b'NfqwsKeeneticPackageStatus::installed($name)', payload)
        self.assertIn(b"NfqwsPlatform::run(['/opt/bin/opkg', 'status', $name], 5)", payload)
        self.assertEqual(files[build['WEB'] + '/keenetic-package-status.php'], (HELPER.read_bytes(), 0o644))


if __name__ == '__main__':
    unittest.main()
