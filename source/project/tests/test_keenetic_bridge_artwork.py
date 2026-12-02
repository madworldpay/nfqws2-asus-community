"""Bridge-only artwork selection; executable/backend/frontend bytes stay untouched."""
import importlib.util
import pathlib
import tempfile
import unittest
from unittest.mock import patch

PROJECT = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('keenetic_build_art_test', PROJECT / 'keenetic/build.py')
build = importlib.util.module_from_spec(spec)
spec.loader.exec_module(build)
NAMES = ('export-e9a226cd.png', 'import-937c2946.png', 'rabbit-respect-once.gif')

class BridgeArtworkTests(unittest.TestCase):
    def source(self):
        files = {build.PUBLIC + '/community/' + n: ((PROJECT / 'webui/web/public/community' / n).read_bytes(), 0o644) for n in NAMES}
        files.update({build.PUBLIC + '/assets/application.js': (b'frontend unchanged', 0o644), build.WEB + '/keenetic-update.php': (b'updater unchanged', 0o644), 'opt/share/licenses/notice': (b'license unchanged', 0o644)})
        return files

    def select(self, files, bridge):
        self.assertTrue(hasattr(build, 'select_bridge_artwork'), 'bridge artwork selector is required')
        return build.select_bridge_artwork(files, bridge)

    def test_only_three_artworks_change_and_input_is_unchanged(self):
        files = self.source(); before = dict(files); selected = self.select(files, True)
        self.assertEqual(files, before)
        self.assertEqual(files.keys(), selected.keys())
        changed = {p for p in files if files[p] != selected[p]}
        self.assertEqual(changed, {build.PUBLIC + '/community/' + n for n in NAMES})
        for name in NAMES:
            path = build.PUBLIC + '/community/' + name
            self.assertEqual(selected[path], ((PROJECT / 'keenetic/bridge-artwork' / name).read_bytes(), files[path][1]))

    def test_final_payload_does_not_read_compact_assets_or_require_original_pins(self):
        files = self.source(); files[build.PUBLIC + '/community/' + NAMES[0]] = (b'future full artwork', 0o644)
        with patch.object(build, 'HERE', pathlib.Path('/nonexistent/compact-assets')):
            self.assertEqual(self.select(files, False), files)

    def test_changed_full_artwork_is_rejected_without_partial_mutation(self):
        for name in NAMES:
            with self.subTest(name=name):
                files = self.source(); files[build.PUBLIC + '/community/' + name] = (b'changed full artwork', 0o644); before = dict(files)
                with self.assertRaisesRegex(ValueError, 'Bridge artwork source mismatch'):
                    self.select(files, True)
                self.assertEqual(files, before)

    def test_missing_corrupt_or_linked_compact_copy_is_rejected(self):
        with tempfile.TemporaryDirectory() as temp:
            root = pathlib.Path(temp); (root / 'bridge-artwork').mkdir()
            for name in NAMES:
                (root / 'bridge-artwork' / name).write_bytes((PROJECT / 'keenetic/bridge-artwork' / name).read_bytes())
            victim = root / 'bridge-artwork' / NAMES[0]
            for variant in ['corrupt', 'missing', 'linked']:
                with self.subTest(variant=variant):
                    victim.unlink(missing_ok=True)
                    if variant == 'corrupt': victim.write_bytes(b'wrong image')
                    if variant == 'linked': victim.symlink_to(PROJECT / 'keenetic/bridge-artwork' / NAMES[0])
                    with patch.object(build, 'HERE', root), self.assertRaisesRegex(ValueError, 'Bridge artwork copy mismatch'):
                        self.select(self.source(), True)

if __name__ == '__main__': unittest.main()
