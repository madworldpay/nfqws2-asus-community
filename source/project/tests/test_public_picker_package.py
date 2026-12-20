"""Exercise the shared picker packaging boundary without installing packages."""

import base64
import hashlib
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

from frontend_fixture import copy_public


ROOT = Path(__file__).resolve().parents[1]
PUBLIC = ROOT / 'webui/web/public'
MODE_FILE = 'strategy-picker-build'
RECOVERY_FILES = ('strategy-picker-api.php', 'strategy-picker-runtime.php')
RESOURCES = 'zapret2-pack/resources.json'
WEB_ROOT = 'test/web'
SHARED_ROOT = 'test/share'
LUA_ROOT = f'{SHARED_ROOT}/factory/lua'


def load_module(name, relative_path):
    spec = importlib.util.spec_from_file_location(name, ROOT / relative_path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


public_payload = load_module('picker_public_payload', 'webui/public_payload.py')


class PublicPickerPackageTests(unittest.TestCase):
    def setUp(self):
        scratch = tempfile.TemporaryDirectory()
        self.addCleanup(scratch.cleanup)
        self.root = Path(scratch.name)

    def small_frontend(self):
        assets = {
            'strategy-picker/index.html': b'picker page',
            'strategy-picker/picker.css': b'/* picker style */',
            'strategy-picker/picker.js': b'// picker script',
            'strategy-picker/metrics.js': b'// picker metrics',
            'strategy-picker-api.php': b'<?php // write fence',
            'strategy-picker-runtime.php': b'<?php // boot restore',
            RESOURCES: b'{}',
        }
        public = self.root / 'web/public'
        dist = self.root / 'web/dist'
        for root in (public, dist):
            for name, data in assets.items():
                path = root / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(data)
        (dist / 'index.html').write_bytes(b'compiled panel')
        return public, dist, assets

    def test_public_default_omits_picker_page_but_keeps_recovery_and_import(self):
        public, dist, assets = self.small_frontend()

        public_files = public_payload.payload(public, dist, {})
        self.assertEqual(public_files[MODE_FILE], (b'public\n', 0o644))
        self.assertFalse(any(path.startswith('strategy-picker/') for path in public_files))
        for name in (*RECOVERY_FILES, RESOURCES):
            self.assertEqual(public_files[name], (assets[name], 0o644))
        self.assertEqual(public_files['index.html'], (b'compiled panel', 0o644))

        local_files = public_payload.payload(public, dist, {}, local_strategy_picker=True)
        self.assertEqual(local_files[MODE_FILE], (b'local\n', 0o644))
        for name, data in assets.items():
            self.assertEqual(local_files[name], (data, 0o644))
        self.assertTrue((public / 'strategy-picker/index.html').is_file())
        self.assertTrue((dist / 'strategy-picker/index.html').is_file())

    def test_public_filter_does_not_hide_untrusted_dist_content(self):
        public, dist, assets = self.small_frontend()
        picker = dist / 'strategy-picker/picker.js'
        picker.write_bytes(b'cached older or modified script')
        with self.assertRaisesRegex(RuntimeError, 'missing or changed asset'):
            public_payload.payload(public, dist, {})
        picker.unlink()
        with self.assertRaisesRegex(RuntimeError, 'missing or changed asset'):
            public_payload.payload(public, dist, {})
        picker.symlink_to(public / 'strategy-picker/picker.js')
        with self.assertRaisesRegex(RuntimeError, 'linked output'):
            public_payload.payload(public, dist, {})
        picker.unlink()
        picker.write_bytes(assets['strategy-picker/picker.js'])

        for name in ('strategy-picker/unexpected.html', MODE_FILE):
            with self.subTest(name=name):
                injected = dist / name
                injected.write_bytes(b'local\n')
                with self.assertRaises(RuntimeError):
                    public_payload.payload(public, dist, {})
                injected.unlink()

    def package_factory_fixture(self):
        files = {f'{WEB_ROOT}/{RESOURCES}': ((PUBLIC / RESOURCES).read_bytes(), 0o644)}
        for name in public_payload.LEGACY_STOCK_LUA.values():
            files[f'{LUA_ROOT}/{name}'] = (f'-- Проверенная Lua {name}\n'.encode(), 0o644)
        return files

    def test_public_package_binds_exact_runtime_lua_without_seed_inputs(self):
        files = self.package_factory_fixture()
        original_rows = json.loads(files[f'{WEB_ROOT}/{RESOURCES}'][0])

        public_payload.add_strategy_package_inputs(files, WEB_ROOT, SHARED_ROOT, LUA_ROOT, 115)

        raw, mode = files[f'{WEB_ROOT}/{RESOURCES}']
        self.assertEqual(mode, 0o644)
        for ident, name in public_payload.LEGACY_STOCK_LUA.items():
            data, _ = files[f'{LUA_ROOT}/{name}']
            original_rows[ident].update(
                sha256=hashlib.sha256(data).hexdigest(),
                byte_length=len(data),
                encoding='utf8',
                data_base64=base64.b64encode(data).decode('ascii'),
            )
        self.assertEqual(json.loads(raw), original_rows)
        self.assertNotIn(f'{WEB_ROOT}/{public_payload.SYNTHESIS_SEEDS}', files)

    def test_local_package_builds_private_seeds_with_same_import_resources(self):
        public_files = self.package_factory_fixture()
        local_files = public_files.copy()
        local_files.update({
            f'{WEB_ROOT}/zapret2-pack/catalog.json': (b'{"entries":[]}', 0o644),
            f'{WEB_ROOT}/zapret2-pack/collections.json': (
                b'{"resources":{},"templates":{},"entries":[]}', 0o644),
            f'{WEB_ROOT}/zapret2-pack/samples.json': (b'{}', 0o644),
            f'{SHARED_ROOT}/profile-catalog/v1/catalog.json': (
                json.dumps({'manifest': base64.b64encode(b'{"profiles":[]}').decode('ascii')}).encode(),
                0o644,
            ),
        })

        public_payload.add_strategy_package_inputs(public_files, WEB_ROOT, SHARED_ROOT, LUA_ROOT, 115)
        public_payload.add_strategy_package_inputs(
            local_files, WEB_ROOT, SHARED_ROOT, LUA_ROOT, 115, local_strategy_picker=True)

        self.assertEqual(local_files[f'{WEB_ROOT}/{RESOURCES}'], public_files[f'{WEB_ROOT}/{RESOURCES}'])
        seed_data, mode = local_files[f'{WEB_ROOT}/{public_payload.SYNTHESIS_SEEDS}']
        self.assertEqual(mode, 0o644)
        self.assertEqual(json.loads(seed_data), {'schema_version': 1, 'http': [], 'tls': [], 'quic': []})

    def test_public_platform_payloads_do_not_publish_static_picker_path(self):
        dist = copy_public(self.root / 'dist')
        (dist / 'index.html').write_text(
            '<html lang="ru"><head><base href="/nfqws-community/">'
            '<title>NFQWS2 ASUS</title></head><body></body></html>', encoding='utf-8')

        for family, build, private_root in (
            ('asus', 'web_payload', 'opt/share/nfqws-asus-web'),
            ('openwrt', 'web_payload', 'usr/share/nfqws2-web'),
            ('keenetic', 'panel', 'opt/share/nfqws-asus-web'),
        ):
            with self.subTest(platform=family):
                builder = load_module(f'picker_packaging_{family}', f'{family}/build.py')
                if family == 'openwrt' and not (ROOT / 'webui/web/node_modules').is_dir():
                    self.skipTest('OpenWrt frontend license collection requires installed node_modules')
                files = getattr(builder, build)(dist)
                self.assertEqual(files[f'{private_root}/{MODE_FILE}'], (b'public\n', 0o644))
                self.assertFalse(any('/strategy-picker/' in name for name in files))
                for name in (*RECOVERY_FILES, RESOURCES):
                    self.assertIn(f'{private_root}/{name}', files)
                if family == 'keenetic':
                    self.assertNotIn(f'{builder.PUBLIC}/{MODE_FILE}', files)

    def test_orchestrator_pool_is_independent_of_duplicate_blob_insertion_order(self):
        module = load_module('orchestrator_pool', 'webui/orchestrator_pool.py')
        files = {}
        resources = {}
        for i, name in enumerate(sorted(module.STOCK), 1):
            raw = b'-- ' + name.encode()
            files[f'{LUA_ROOT}/{name}'] = (raw, 0o644)
            resources[str(i)] = {'kind': 'lua', 'name': name, 'sha256': module.digest(raw)}
        blob = b'fixture blob'
        resources['4'] = {'kind': 'blobs', 'sha256': module.digest(blob)}
        files[f'{SHARED_ROOT}/defaults/blobs/z.bin'] = (blob, 0o644)
        files[f'{SHARED_ROOT}/defaults/blobs/a.bin'] = (blob, 0o644)
        pack = f'{WEB_ROOT}/zapret2-pack/'
        documents = {
            'resources.json': resources,
            'catalog.json': {'entries': [{'id': 'example', 'title': 'Fixture',
                'attribution': 'fixture', 'source_url': 'https://example.com'}]},
            'tcp.json': {'example': {'config':
                'NFQWS_ARGS_CUSTOM="--filter-tcp=443 --lua-desync=fake:blob=payload"\n'
                'NFQWS_BASE_ARGS="--lua-init=@RESOURCE_1 --lua-init=@RESOURCE_2 '
                '--lua-init=@RESOURCE_3 --blob=payload:@RESOURCE_4"\n',
                'resources': ['1', '2', '3', '4']}},
        }
        template = documents['tcp.json']['example']
        for collection, selector in (('http80.json', '--filter-tcp=80'), ('udp.json', '--filter-udp=443')):
            documents[collection] = {'example': {**template, 'config': template['config'].replace('--filter-tcp=443', selector)}}
        files.update({pack + name: (json.dumps(value).encode(), 0o644)
                      for name, value in documents.items()})
        result = module.compile_pool(files, WEB_ROOT, SHARED_ROOT, 151, LUA_ROOT)
        reversed_files = dict(reversed(list(files.items())))
        self.assertEqual(result, module.compile_pool(reversed_files, WEB_ROOT, SHARED_ROOT, 151, LUA_ROOT))
        tls = json.loads(result)['pools']['tls']
        selected = next(row for row in tls if row['source_id'] == 'example')
        self.assertEqual(list(selected['blobs'].values()), [f'@/{SHARED_ROOT}/defaults/blobs/a.bin'])

    def test_beta_platform_payloads_include_both_tool_pages(self):
        dist = copy_public(self.root / 'dist')
        (dist / 'index.html').write_text(
            '<html lang="ru"><head><base href="/nfqws-community/">'
            '<title>NFQWS2 ASUS</title></head><body></body></html>', encoding='utf-8')
        for family, build, private_root in (
            ('asus','web_payload','opt/share/nfqws-asus-web'),
            ('openwrt','web_payload','usr/share/nfqws2-web'),
            ('keenetic','panel','opt/share/nfqws-asus-web'),
        ):
            with self.subTest(platform=family):
                builder=load_module(f'beta_picker_packaging_{family}',f'{family}/build.py')
                if family in ('openwrt','keenetic') and not (ROOT/'webui/web/node_modules').is_dir():
                    self.skipTest('Frontend dependency licenses are required')
                files=getattr(builder,build)(dist,local_strategy_picker=True)
                self.assertEqual(files[f'{private_root}/{MODE_FILE}'],(b'local\n',0o644))
                self.assertIn(f'{private_root}/orchestrator-runtime.php',files)
                public_root=builder.PUBLIC if family=='keenetic' else private_root
                for relative in ('strategy-picker/index.html','strategy-picker/picker.js',
                                 'orchestrator/index.html','orchestrator/orchestrator.js'):
                    self.assertIn(f'{public_root}/{relative}',files)
                    if family=='keenetic':self.assertNotIn(f'{private_root}/{relative}',files)


if __name__ == '__main__':
    unittest.main()
