"""Prevent compatibility overlays from replacing the tested updater in the final IPK."""
from pathlib import Path
import runpy
import unittest


class InstalledUpdateTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.root = Path(__file__).resolve().parents[1]
        cls.build = runpy.run_path(str(cls.root/'keenetic/build.py'))

    def test_validate_final_archive_and_refuse_stale_handler(self):
        b = self.build
        layout = (b'fixture', 0o644)
        files = {b['LIB']+'/keenetic-resource-layout.php': layout}
        for leaf in ('keenetic-pair-snapshot.php', 'update-snapshot-limits.php', 'update-rollback.php',
                     'update-store.php', 'update-checkpoint.php', 'update-manual-restore-guard.php'):
            files[b['WEB']+'/'+leaf] = ((self.root/'webui/web/public'/leaf).read_bytes(), 0o644)
        def verify():
            raw = b['ipk']({'control': (b'Package: test\n', 0o644)}, files, omit_directories=set())
            b['verify_update_payload'](raw, layout)
        verify()
        target = b['WEB']+'/keenetic-pair-snapshot.php'
        files[target] = (b'<?php /* obsolete */', 0o644)
        with self.assertRaisesRegex(ValueError, 'keenetic-pair-snapshot'):
            verify()
        del files[target]
        with self.assertRaisesRegex(ValueError, 'keenetic-pair-snapshot'):
            verify()

    def test_layout_uses_current_version_and_all_six_config_defaults(self):
        b = self.build
        template = (self.root/'keenetic/resource-layout.php').read_bytes()
        names = ['nfqws2.conf'] + ['lists/'+item+'.list' for item in
                                    ('user', 'auto', 'exclude', 'ipset', 'ipset_exclude')]
        stock = {b['CORE_CONFIG']+n: (n.encode(), 0o644) for n in names}
        version = '1.6.1+b140-2'
        layout = b['render_layout'](template, stock, version)
        self.assertIn(version.encode(), layout)
        self.assertNotIn(b'@PAIR_SIDECARS@', layout)
        for name in names:
            self.assertIn(b['digest'](name.encode()).encode(), layout)
        with self.assertRaises(ValueError):
            b['render_layout'](template, stock, "bad'version")
        with self.assertRaises(ValueError):
            b['render_layout'](layout, stock, version)
        with self.assertRaises(KeyError):
            b['render_layout'](template, {}, version)

