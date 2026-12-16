"""Transfer checked package references without installing scripts from the document."""
import hashlib
import json
import unittest

import test_import_plan as fixture
from test_import_document import envelope, wire

# Size/SHA of factory bytes extracted from the signed 128 and 130 packages.
LIBRARIES = {
    'zapret-lib.lua': (
        (95823, '79046853613128d8fcba19921a90ec91187f877ead6b893b155c1d7f7804e74e'),
        (96738, 'e5a0e83ca363f8df8ff8e7460fa1dc5e3b4a930932be1048593a9465fffbd944'),
    ),
    'zapret-antidpi.lua': (
        (51859, 'ff6165a12d37915a98caef6462fe5bdd0138e567e447d1f65e33b5bb4e398424'),
        (55907, '89f7185d50f9313fd0678ee71edfee96b1d5a88925226067824ee0396f2d9bee'),
    ),
    'zapret-auto.lua': (
        (21642, '030eb5e592438f47bc22d8f425f000f193649f80078aaebeb4e2f91622e9f4c6'),
        (23098, 'a098ed59ca27285f2e2676d78af8b9348e61a118e4629978f006d0cd1aff9e61'),
    ),
    'zapret-obfs.lua': (
        (21390, 'a6a3808d1dd21977aeae34603289b46e09dd8ebc4aef31ba6544224faaa2444b'),
        (21530, 'aeceea3b375b93a2744fa93e746a45c7637e4dd9596f50cb12e56fb3c534c19a'),
    ),
}


def sample(names, generation=0):
    strategy, resources = map(json.loads, fixture.documents())
    strategy['blocks'][0]['value'] = '--filter-tcp=443'
    strategy['dependencies'] = []
    resources.update(schema_version=2, files=[], package_files=[])
    audit = resources['audit']
    audit['references'] = []
    local = []
    args = []
    for i, name in enumerate(names, 1):
        alias = f'RESOURCE_{i}'
        args.append('--lua-init=' + alias)
        strategy['dependencies'].append(dict(id=alias, kind='file', included=True))
        ident = hashlib.sha256(b'lua\0' + name.encode()).hexdigest()[:32]
        size, digest = LIBRARIES[name][generation]
        resources['package_files'].append(dict(id=ident, kind='lua', name=name, byte_length=size,
                                              sha256=digest, aliases=[alias]))
        audit['references'].append(dict(id=f'dependency_{i}', aliases=[alias],
                                        resource_id=ident, state='included'))
        size, digest = LIBRARIES[name][1]
        local.append(dict(id=ident, kind='lua', name=name, bundled_name=name, byte_length=size,
                          sha256=digest, state='available', bundled_resource=True, bundled_lua=True))
    strategy['shared']['NFQWS_BASE_ARGS'] = ' '.join(args)
    return strategy, resources, local


def prepare(strategy, resources, local, wrapped=True, selected_blocks=None):
    if wrapped:
        bundle = envelope(strategy)
        bundle['submission_id'] = '23f78ef6-e121-415b-bcab-688cf4b4d140'
        bundle['files'].append(wire('resources', resources))
        docs = [json.dumps(bundle)]
    else:
        docs = [json.dumps(strategy), json.dumps(resources)]
    choices = fixture.selection(
        blocks=strategy['blocks'] if selected_blocks is None else selected_blocks,
        files=[], trusted_lua=False, allow_incomplete=False,
        shared=[dict(key=k, value=v) for k, v in strategy['shared'].items()])
    return fixture.ImportPlanTests().call(choices, docs, dict(files=local, scan_truncated=False, skipped=0))


class ImportStockLua(unittest.TestCase):
    def assert_blocked(self, result):
        self.assertFalse(result.get('ready'), result)
        if 'error' not in result:
            self.assertIn('package_resource_unavailable', [v['code'] for v in result['problems']])

    def test_exact_reference_upgrade_is_read_only(self):
        for names in [[name] for name in LIBRARIES] + [list(LIBRARIES)]:
            for wrapped in (True, False):
                with self.subTest(names=names, wrapped=wrapped):
                    old = prepare(*sample(names), wrapped)
                    new = prepare(*sample(names, generation=1), wrapped)
                    self.assertTrue(old.get('ready'), old)
                    self.assertTrue(new.get('ready'), new)
                    self.assertEqual(old['files'], [])
                    self.assertEqual(old['config'], new['config'])
                    self.assertEqual(old['fingerprints'], new['fingerprints'])
                    self.assertNotEqual(old['input_sha256'], new['input_sha256'])
                    self.assertNotEqual(old['digest'], new['digest'])
                    for name in names:
                        path = '/opt/etc/nfqws2/lua/' + name
                        self.assertIn('@'+path, old['config'])
                        self.assertEqual(old['fingerprints']['files'][path], LIBRARIES[name][1][1])

    def test_unverified_source_is_rejected(self):
        for field, value in [('name','other.lua'), ('kind','blobs'), ('byte_length', 1),
                             ('sha256','0'*64), ('id','9'*32), ('data_base64','YWJj')]:
            with self.subTest(field=field):
                s,r,local = sample(['zapret-lib.lua'])
                r['package_files'][0][field] = value
                if field == 'id':
                    r['audit']['references'][0]['resource_id'] = value
                self.assert_blocked(prepare(s,r,local))

    def test_wrong_receiver_is_rejected(self):
        for field, value in [('bundled_lua',False), ('bundled_resource',False), ('id','0'*32),
                             ('byte_length',1), ('sha256','0'*64), ('state','unavailable'),
                             ('name','renamed.lua'), ('bundled_name','unexpected.lua')]:
            with self.subTest(field=field):
                s,r,local = sample(['zapret-auto.lua'])
                local[0][field] = value
                self.assert_blocked(prepare(s,r,local))

    def test_mixed_generation_does_not_upgrade(self):
        s,r,local = sample(list(LIBRARIES))
        r['package_files'][1].update(byte_length=local[1]['byte_length'], sha256=local[1]['sha256'])
        self.assert_blocked(prepare(s,r,local))

    def test_unused_block_does_not_change_selected_generation(self):
        strategy, resources, local = sample(['zapret-lib.lua', 'zapret-antidpi.lua'])
        strategy['shared']['NFQWS_BASE_ARGS'] = '--lua-init=RESOURCE_1'
        strategy['blocks'].append({'key': 'NFQWS_ARGS_UDP', 'value': '--filter-udp=443 --lua-init=RESOURCE_2'})
        resources['package_files'][1].update(byte_length=local[1]['byte_length'], sha256=local[1]['sha256'])
        result = prepare(strategy, resources, local, selected_blocks=strategy['blocks'][:1])
        self.assertTrue(result.get('ready'), result)
        self.assertIn('zapret-lib.lua', result['config'])
        self.assertNotIn('zapret-antidpi.lua', result['config'])
        self.assert_blocked(prepare(strategy, resources, local))

    def test_libraries_cannot_replace_each_other(self):
        strategy, resources, local = sample(['zapret-lib.lua', 'zapret-obfs.lua'])
        original, other = resources['package_files']
        original.update(byte_length=other['byte_length'], sha256=other['sha256'])
        self.assert_blocked(prepare(strategy, resources, local))
