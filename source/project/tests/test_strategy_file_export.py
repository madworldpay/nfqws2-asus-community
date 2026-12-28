"""Authenticated, local-only file transfer from the real panel entry point."""
import base64
import hashlib
import json
from pathlib import Path
import unittest

import test_auth_api as auth
import test_share_router_http as router


class StrategyFileTests(unittest.TestCase):
    login = auth.PasswordApiTests.login
    request = router.ShareRouterTests.request

    def setUp(self):
        router.ShareRouterTests.setUp(self)
        self.root = self.base / 'resources'
        self.config = self.root / 'nfqws2.conf'
        for name in ('lists', 'blobs', 'lua'):
            (self.root / name).mkdir()
        self.config.write_text('NFQWS_ARGS="--filter-tcp=443"\nROUTER_SECRET="NOT_IN_EXPORT"\n')
        self.profile = {
            'schema_version': 1,
            'performance': {'cache': True, 'cache_size': 4096},
            'upstreams': [{'id': 'demo', 'address': '192.0.2.1', 'default': True,
                           'port': 53, 'protocol': 'udp', 'tls_name': '', 'label': '',
                           'url': '', 'bootstrap': [], 'domains': []}],
            'records': [{'name': 'demo.example', 'addresses': ['192.0.2.8'],
                         'include_subdomains': True, 'checked_at': None}],
        }
        # The provider-only blob must travel as bytes, even though its hash
        # matches the exporting provider's manifest.
        self.blob = b'\x00\x01portable\xff'
        pin = {'blob/local.bin': {'bytes': len(self.blob), 'sha256': hashlib.sha256(self.blob).hexdigest()}}
        api = self.base / 'share-api.php'
        source = api.read_text().replace('/opt/etc/nfqws2/nfqws2.conf', str(self.config))
        source = source.replace('new AsusShareResources(__DIR__ . "/resources",fileowner(__DIR__))',
                                '''new AsusShareResources(__DIR__ . "/resources",fileowner(__DIR__),
                                json_decode('%s', true))''' % json.dumps(pin))
        source = source.replace('new AsusShareDns(__DIR__ . "/missing-smartdns.conf",fileowner(__DIR__))',
                                '''new AsusShareDns(__DIR__ . "/legacy.conf", fileowner(__DIR__),
                                ['managed'=>fn()=>json_decode(file_get_contents(__DIR__.'/profiles.json'),true)])''')
        api.write_text(source)
        self.profiles = self.base / 'profiles.json'
        self.profiles.write_text('{}')
        self.post = {'cmd': 'strategyexport', 'csrf_token': self.login()}

    def export(self, **params):
        status, response = self.request(self.post | params)
        self.assertEqual(status, 200, response.get('error'))
        self.assertEqual(set(response), {'submission_id', 'files', 'version'})
        self.assertEqual(response['version'], 4)
        self.assertFalse((self.base / 'sent-share.json').exists())
        result = {}
        for file in response['files']:
            data = base64.b64decode(file['data_base64'], validate=True)
            self.assertEqual(hashlib.sha256(data).hexdigest(), file['sha256'])
            self.assertEqual(len(data), file['byte_length'])
            self.assertNotIn(b'NOT_IN_EXPORT', data)
            result[file['type']] = json.loads(data)
        return result

    def test_auth_csrf_origin_and_strict_inputs(self):
        self.assertEqual(self.request(self.post, 'anonymous')[0], 401)
        self.assertEqual(self.request(self.post | {'csrf_token': 'bad'})[0], 403)
        for extra in ({'link_installation': '1'}, {'smartdns': '0'}, {'config': 'x'}, {'selection': '{}'}):
            self.assertEqual(self.request(self.post | extra)[0], 400)
        self.origin = 'https://other.invalid'
        self.assertEqual(self.request(self.post)[0], 403)

    def test_saved_strategy_without_dependencies(self):
        self.assertEqual(list(self.export()), ['strategy'])

    def test_explicit_destination_exclusions_survive_local_file_export(self):
        for separator in ('=', ' '):
            self.config.write_text(
                'NFQWS_ARGS="--filter-tcp=443 --ipset-ip=192.0.2.0/24"\n'
                'NFQWS_ARGS_QUIC="--filter-udp=443 --ipset-exclude-ip' + separator +
                '192.0.2.123/32,2001:db8::1/128"\n'
                'ASUS_CLIENTS4="192.168.10.123/32"\n')
            strategy = self.export()['strategy']
            self.assertIn('--ipset-exclude-ip' + separator + '192.0.2.123/32,2001:db8::1/128', strategy['config'])
            self.assertIn('--ipset-ip=192.0.2.0/24', strategy['config'])
            self.assertNotIn('192.168.10.123', json.dumps(strategy))

    def test_only_referenced_files_no_learning_no_logs_even_in_large_directory(self):
        self.config.write_text(
            'NFQWS_ARGS="--filter-tcp=443 --hostlist=/opt/etc/nfqws2/lists/use.list '
            '--hostlist-auto=/opt/etc/nfqws2/lists/auto.list '
            '--hostlist-auto-debug=/opt/var/log/nfqws2.log"\n'
            'NFQWS_BASE_ARGS="--blob=sample:@/opt/etc/nfqws2/blobs/local.bin"\n')
        for n in range(140):
            (self.root / f'lists/other-{n}.list').write_text('private.invalid\n')
        (self.root / 'lists/auto.list').write_text('learned.invalid\n')
        (self.root / 'lists/use.list').write_text('example.org\n')
        (self.root / 'blobs/local.bin').write_bytes(self.blob)
        bundle = self.export()
        self.assertEqual(list(bundle), ['strategy', 'resources'])
        resources = bundle['resources']
        self.assertTrue(resources['audit']['complete'])
        self.assertEqual(resources['package_files'], [])
        self.assertEqual({row['name']: base64.b64decode(row['data_base64']) for row in resources['files']},
                         {'auto.list': b'', 'use.list': b'example.org\n', 'local.bin': self.blob})

    def test_nonstandard_learning_list_never_includes_history(self):
        for sep in ('=', ' '):
            self.config.write_text('NFQWS_ARGS="--filter-tcp=443 --hostlist-auto' + sep +
                                   '/opt/etc/nfqws2/lists/custom.list"\n')
            (self.root / 'lists/custom.list').write_text('private.invalid\n')
            item, = self.export()['resources']['files']
            self.assertEqual((item['name'], item['data_base64']), ('custom.list', ''))

    def test_missing_and_linked_resources_cannot_produce_a_broken_download(self):
        self.config.write_text('NFQWS_ARGS="--filter-tcp=443 --hostlist=/etc/nfqws2/lists/missing.list"\n')
        path = self.root / 'lists/missing.list'
        for linked in (False, True):
            if linked:
                path.symlink_to(self.config)
            code, reply = self.request(self.post)
            self.assertGreaterEqual(code, 400)
            self.assertNotIn('files', reply)

    def test_preview_has_only_source_and_digest_and_detects_a_changed_choice(self):
        self.profiles.write_text(json.dumps({'draft':self.profile}))
        status, preview = self.request(self.post | {'cmd':'strategyexportinfo'})
        self.assertEqual(status, 200)
        self.assertEqual(set(preview), {'origin','sha256'})
        self.assertEqual(preview['origin'], 'draft')
        params = dict(smartdns='1',dns_source='draft',dns_sha256=preview['sha256'])
        self.assertIn('dns',self.export(**params))
        code, reply = self.request(self.post | params | {'dns_sha256':'0'*64})
        self.assertEqual((code,reply),(409,{'error':'source_changed'}))
        self.profiles.write_text(json.dumps({'active':self.profile}))
        code, reply = self.request(self.post | params)
        self.assertEqual((code,reply),(409,{'error':'source_changed'}))

    def test_dns_explicit_only_one_complete_active_profile_then_draft(self):
        draft = json.loads(json.dumps(self.profile))
        draft['upstreams'][0]['address'] = '192.0.2.2'
        for managed, expected in (({'active': self.profile, 'draft': draft}, 'active'), ({'draft': draft}, 'draft')):
            self.profiles.write_text(json.dumps(managed))
            self.assertEqual(list(self.export()), ['strategy'])
            bundle = self.export(smartdns='1')
            self.assertEqual(list(bundle), ['strategy', 'dns'])
            row, = bundle['dns']['sources']
            self.assertEqual(row['origin'], expected)
            self.assertEqual(row['profile'], managed[expected])
            self.assertEqual(json.loads(self.profiles.read_text()), managed)

    def test_refuse_missing_or_unsafe_dns_instead_of_substituting_a_draft(self):
        unsafe = json.loads(json.dumps(self.profile))
        unsafe['upstreams'][0].update(protocol='doh', port=443, url='https://192.0.2.1/dns-query?token=NOT_IN_EXPORT')
        for managed in ({}, {'active': unsafe, 'draft': self.profile}):
            self.profiles.write_text(json.dumps(managed))
            status, reply = self.request(self.post | {'smartdns': '1'})
            self.assertGreaterEqual(status, 400)
            self.assertEqual(reply, {'error': 'invalid_dns_resource'})
            self.assertEqual(list(self.export()), ['strategy'])
