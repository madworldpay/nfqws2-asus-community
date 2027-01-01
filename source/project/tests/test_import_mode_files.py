"""Profile imports, the picker and a user mode change must agree on the active lists."""
import base64
import hashlib
import json
import re
import subprocess
import unittest
from pathlib import Path
from test_dpi_normalize import PHP, PUBLIC, ROOT


def profiles():
    base = ROOT / 'profile-catalog/snapshot/v1'
    catalog = json.loads((base / 'catalog.json').read_bytes())
    for item in json.loads(base64.b64decode(catalog['manifest']))['profiles']:
        entry = (base / 'files' / (item['sha256'] + '.json')).read_bytes()
        if hashlib.sha256(entry).hexdigest() != item['sha256']:
            raise AssertionError('Profile changed since signing')
        documents = json.loads(entry)['files']
        yield item['id'], [
            json.loads(base64.b64decode(f['data_base64']))
            for f in documents if f['type'] == 'strategy'
        ][0]


class ModeFileTests(unittest.TestCase):
    def php(self, code, params):
        result = subprocess.run(
            [PHP, '-n', '-r', "require $argv[1].'/strategy-picker-core.php';"
             "$v=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);" + code,
             str(PUBLIC)], input=json.dumps(params), text=True, capture_output=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr + result.stdout[:200])
        return json.loads(result.stdout)

    def test_published_modes_have_no_duplicate_exclusion_files(self):
        for name, strategy in profiles():
            with self.subTest(profile=name):
                config = strategy.get('config', '')
                for value in re.findall(r'^MODE_(?:AUTO|LIST|ALL)="([^"]*)"', config, re.M):
                    for section in re.split(r'(?<!\S)--new(?!\S)', value):
                        files = [a for a in section.split() if a.startswith(('--hostlist-exclude=', '--ipset-exclude='))]
                        self.assertEqual(len(files), len(set(files)))

    def test_repeated_import_preserves_other_options_in_all_platforms(self):
        for platform in ('asus-entware', 'keenetic-entware', 'openwrt'):
            base = ('/etc' if platform == 'openwrt' else '/opt/etc') + '/nfqws2/lists/'
            first = '--hostlist-exclude=' + base + 'menu-exclude.list'
            second = '--ipset-exclude=' + base + 'menu-ipset_exclude.list'
            another = '--hostlist-exclude=' + base + 'local.list'
            clean = ' '.join(['--hostlist=' + base + 'menu-user.list', first, second,
                              '--hostlist-auto=' + base + 'auto.list', another])
            values = {'MODE_AUTO': clean + ' ' + first + ' ' + second,
                      'MODE_LIST': '--hostlist=' + base + 'menu-user.list',
                      'MODE_ALL': first + ' ' + second,
                      'NFQWS_EXTRA_ARGS': clean + ' ' + first + ' ' + second}
            result = self.php(r"""
                $cfg=AsusImportConfig::replace("ISP_INTERFACE=wan\n", $v);
                $again=AsusImportConfig::replace($cfg, $v);
                echo json_encode([$cfg===$again,AsusImportConfig::parse($cfg),
                    NfqwsStrategyPickerMode::read($cfg), substr_count($cfg,'ISP_INTERFACE=wan')]);
            """, values)
            self.assertTrue(result[0])
            self.assertEqual(result[1]['MODE_AUTO'], clean)
            self.assertEqual(result[1]['NFQWS_EXTRA_ARGS'], clean)
            self.assertEqual(result[2:], ['auto', 1])

    def test_keep_separate_rules_and_unrelated_options(self):
        one = '--hostlist-exclude=/opt/etc/nfqws2/lists/menu-exclude.list'
        other = '--ipset-exclude=/opt/etc/nfqws2/lists/menu-exclude.list'
        arg = ' '.join([one, other, one, '--new', one, '--hostlist-domains=a.example', one])
        data = self.php(r"""
            $cfg=AsusImportConfig::replace('', ['NFQWS_EXTRA_ARGS'=>$v['extra'],'NFQWS_ARGS'=>$v['args']]);
            echo json_encode(AsusImportConfig::parse($cfg));
        """, {'extra':arg, 'args':arg})
        self.assertEqual(data['NFQWS_EXTRA_ARGS'], ' '.join([one, other, '--new', one, '--hostlist-domains=a.example']))
        self.assertEqual(data['NFQWS_ARGS'], data['NFQWS_EXTRA_ARGS'])

    def test_file_options_are_unique_per_role_rule_and_assignment(self):
        for path in ('RESOURCE_1', '/opt/etc/nfqws2/lists/a.list', '/etc/nfqws2/lists/b.list.gz'):
            options = ['--hostlist', '--ipset', '--hostlist-exclude', '--ipset-exclude']
            first = [' '.join((key, path)) if idx % 2 else key + '=' + path
                     for idx, key in enumerate(options)]
            second = [key + '=' + path if idx % 2 else ' '.join((key, path))
                      for idx, key in enumerate(options)]
            rule = first + ['--hostlist-auto=' + path] * 2 + ['--filter-tcp=443']
            original = ' '.join(rule + second + ['--new'] + first + first)
            expected = ' '.join(rule + ['--new'] + first)
            parsed, stable = self.php(r"""
                $changes=array_fill_keys(array_merge(AsusImportConfig::BLOCKS,AsusImportConfig::SHARED), $v);
                $cfg=AsusImportConfig::replace('', $changes);
                $values=AsusImportConfig::parse($cfg);
                echo json_encode([$values,AsusImportConfig::replace($cfg,$values)===$cfg]);
            """, original)
            self.assertTrue(stable)
            self.assertEqual(len(parsed), 10)
            for k, value in parsed.items():
                self.assertEqual(value, expected, k)

    def test_do_not_rewrite_unrelated_or_ambiguous_values(self):
        one = '--hostlist=RESOURCE_1'
        for value in (one + '  ' + one + '2', one + ' --new\n' + one,
                      one + ' # ' + one, one + ' "--new" ' + one,
                      '--hostlist=/tmp/a --hostlist=/tmp/a', '--hostlist --new ' + one):
            self.assertEqual(self.php(r"""
                echo json_encode(AsusImportConfig::normalizeModeFiles(['NFQWS_ARGS'=>$v])['NFQWS_ARGS']);
            """, value), value)

    def test_bad_values_are_still_rejected(self):
        exclusion = '--hostlist-exclude=/opt/etc/nfqws2/lists/menu-exclude.list'
        for value in [exclusion + ' ' + exclusion + '\0', (exclusion + ' ') * 2000]:
            error = self.php(r"""
                try { AsusImportConfig::replace('', ['MODE_AUTO'=>$v]); echo 'null'; }
                catch (RuntimeException $e) { echo json_encode($e->getMessage()); }
            """, value)
            self.assertEqual(error, 'unsafe_import')

    def test_picker_preserves_local_mode_and_does_not_duplicate_exclusions(self):
        one = '--hostlist-exclude=/opt/etc/nfqws2/lists/exclude.list'
        original = 'MODE_AUTO="--hostlist-auto=/opt/etc/nfqws2/lists/auto.list ' + one + '"\nNFQWS_EXTRA_ARGS="$MODE_AUTO"\n'
        r = self.php(r"""
            $entry=AsusImportConfig::parse($v['source']);
            $entry['NFQWS_EXTRA_ARGS'].=' '.$v['one'];
            $cfg=NfqwsStrategyPickerConfig::candidate($v['source'],$entry);
            echo json_encode([NfqwsStrategyPickerMode::read($cfg),AsusImportConfig::parse($cfg)]);
        """, {'source':original,'one':one})
        self.assertEqual(r[0],'auto')
        self.assertEqual(r[1]['NFQWS_EXTRA_ARGS'].count(one),1)
