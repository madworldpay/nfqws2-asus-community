"""Opt-in SmartDNS profiles must not broaden the current TCP strategy."""
import base64
import hashlib
import json
import re
import subprocess
import unittest

from test_dpi_normalize import PHP, PUBLIC, ROOT


FACTORY = (ROOT / 'core/etc/nfqws2/nfqws2.conf').read_text()
RUNTIME = '/opt/var/lib/nfqws2-asus/smartdns-link'
NAMES = ['video.example.org', 'cdn.example.org']


def location(name, root=RUNTIME):
    return f"--ipset={root}/{hashlib.sha256(name.encode()).hexdigest()}.list"


class SmartDnsLinkPlanTests(unittest.TestCase):
    def plans(self, *cases):
        code = '''
        require $argv[1].'/import-config.php';
        require $argv[1].'/smartdns-link-plan.php';
        $cases=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
        $plans=[];
        foreach($cases as $case){
            $values=array_replace(AsusImportConfig::parse($case['raw']),$case['overrides']??[]);
            $original=$values;
            $plan=NfqwsSmartDnsLinkPlan::arguments($values,$case['domains'],...($case['roots']??[]));
            if($original!==$values)exit(4);
            $plans[]=$plan;
        }
        echo json_encode($plans,JSON_THROW_ON_ERROR);'''
        requests = [{'raw': FACTORY, 'domains': NAMES, **case} for case in cases]
        proc = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC)], input=json.dumps(requests),
                              capture_output=True, text=True, timeout=30)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertEqual(proc.stderr, '')
        return json.loads(proc.stdout)

    def test_exact_profiles_keep_stock_actions_and_exclusions_without_auto(self):
        static = FACTORY.replace('NFQWS_EXTRA_ARGS="$MODE_AUTO"', 'NFQWS_EXTRA_ARGS="$MODE_LIST"')
        auto, manual = self.plans({}, {'raw': static})
        self.assertEqual(auto, manual)
        source = re.search(r'^NFQWS_ARGS="([^"]+)"', FACTORY, re.M)[1]
        actions = ' '.join(word for line in source.splitlines() if not line.lstrip().startswith('#')
                           for word in line.split())
        expected = ' '.join(
            f"{actions} --hostlist-exclude=/opt/etc/nfqws2/lists/exclude.list "
            f"--ipset-exclude=/opt/etc/nfqws2/lists/ipset_exclude.list "
            f"--hostlist-domains=^{name} {location(name)} --ipset-ip=0.0.0.0 --new" for name in NAMES)
        self.assertEqual(auto, expected)

    def test_ip_and_host_allowlists_never_escape_their_own_profile(self):
        extra = ('--hostlist=/opt/etc/nfqws2/lists/first.list --hostlist=/opt/etc/nfqws2/lists/second.list '
                 '--hostlist-exclude-domains=^excluded.example.org,blocked.example.net')
        ip = '--ipset-ip=192.0.2.1 --ipset-exclude-ip=192.0.2.2,2001:db8::/32'
        tcp = '--filter-tcp=443 --hostlist-exclude=/opt/etc/nfqws2/lists/exclude.list --lua-desync=pass'
        custom = '--filter-tcp=443 --hostlist-domains=early.example.org --lua-desync=pass'
        root = '/tmp/plan-test/linked'
        plan, = self.plans({'overrides': {'NFQWS_EXTRA_ARGS': extra, 'NFQWS_ARGS_IPSET': ip,
                                          'NFQWS_ARGS': tcp, 'NFQWS_ARGS_CUSTOM': custom},
                            'domains': NAMES[:1], 'roots': [root]})
        self.assertEqual(plan, (f"{tcp} --hostlist-exclude-domains=^excluded.example.org,blocked.example.net "
                                f"--ipset-exclude-ip=192.0.2.2,2001:db8::/32 --hostlist-domains=^{NAMES[0]} "
                                f"{location(NAMES[0],root)} --ipset-ip=0.0.0.0 --new"))

    def test_typed_packet_ranges_and_four_names(self):
        names = NAMES + ['other.example.org', 'fourth.example.org']
        tcp = ('--filter-l3=ipv4 --filter-tcp=443 --filter-l7=tls --in-range=-s5556 '
               '--out-range=n1<n3 --lua-desync=pass --in-range=x --out-range=n3- --lua-desync=pass')
        plan, = self.plans({'overrides': {'NFQWS_ARGS': tcp}, 'domains': names})
        self.assertEqual(plan.count(tcp), 4)
        self.assertEqual(plan.count('--new'), 4)
        for name in names:
            self.assertIn(f"--hostlist-domains=^{name} {location(name)} --ipset-ip=0.0.0.0 --new", plan)

    def test_native_paths_and_keenetic_mode_exclusions(self):
        root = '/tmp/nfqws2-smartdns-link'
        stock = FACTORY.replace(
            'MODE_ALL="--hostlist-exclude=/opt/etc/nfqws2/lists/exclude.list"',
            'MODE_ALL="--hostlist-exclude=/opt/etc/nfqws2/lists/exclude.list '
            '--ipset-exclude=/opt/etc/nfqws2/lists/ipset_exclude.list"',
        )
        native = stock.replace('/opt/etc/nfqws2/', '/etc/nfqws2/').replace('/opt/var/log/', '/var/log/')
        keenetic_plan, native_plan, crossed = self.plans(
            {'raw': stock, 'roots': [root, 'keenetic-entware']},
            {'raw': native, 'roots': [root, 'openwrt']},
            {'raw': stock, 'roots': [root, 'openwrt']},
        )
        self.assertIsNotNone(keenetic_plan)
        self.assertEqual(native_plan, keenetic_plan.replace('/opt/etc/nfqws2/', '/etc/nfqws2/'))
        self.assertIsNone(crossed)
        for plan, prefix in [(keenetic_plan, '/opt/etc'), (native_plan, '/etc')]:
            self.assertEqual(plan.count('--ipset-exclude='+prefix+'/nfqws2/lists/ipset_exclude.list'),2)
            for name in NAMES:
                self.assertIn(location(name,root),plan)

    def test_full_group_uses_one_template_and_keeps_each_name_paired_with_its_ips(self):
        names = [f'host{i}.example.org' for i in range(32)]
        tcp = '--filter-tcp=443 --filter-l7=tls --lua-desync=pass'
        plan, = self.plans({'overrides': {'NFQWS_ARGS': tcp}, 'domains': names})
        self.assertIsNotNone(plan)
        self.assertEqual(plan.count(tcp), 1)
        self.assertEqual(plan.count('--template=nfqws_smartdns_tcp'), 1)
        self.assertEqual(plan.count('--import=nfqws_smartdns_tcp'), 32)
        self.assertEqual(plan.count('--new'), 33)
        for name in names:
            self.assertIn(f"--import=nfqws_smartdns_tcp --hostlist-domains=^{name} "
                          f"{location(name)} --ipset-ip=0.0.0.0 --new", plan)
        self.assertLess(len(plan), 32768)

    def test_published_domru_v2_custom_and_udp_are_not_repeated(self):
        # Resolve the fixture's packaged aliases, without reading any live settings.
        catalog = ROOT / 'profile-catalog/snapshot/v1'
        manifest = json.loads(base64.b64decode(json.loads((catalog/'catalog.json').read_text())['manifest']))
        digest = next(p['sha256'] for p in manifest['profiles'] if p['id']=='domru-v2')
        payload = (catalog/'files'/f'{digest}.json').read_bytes()
        self.assertEqual(hashlib.sha256(payload).hexdigest(), digest)
        docs = {f['type']: json.loads(base64.b64decode(f['data_base64'])) for f in json.loads(payload)['files']}
        refs = {alias: f"/opt/etc/nfqws2/{item['kind']}/{item['name']}"
                for key in ('files','package_files') for item in docs['resources'][key] for alias in item['aliases']}
        refs['RESOURCE_20'] = '/opt/var/log/nfqws2.log'
        raw = re.sub(r'\bRESOURCE_\d+\b', lambda m: refs[m[0]], docs['strategy']['config'])
        raw = raw.replace('--lua-init=/opt/', '--lua-init=@/opt/')
        plan, = self.plans({'raw': raw, 'domains': NAMES[:1]})
        self.assertTrue(plan.startswith(re.search(r'^NFQWS_ARGS="([^"]+)"', raw, re.M)[1] + ' '))
        self.assertIn('--hostlist-exclude=/opt/etc/nfqws2/lists/menu-exclude.list', plan)
        self.assertIn('--ipset-exclude=/opt/etc/nfqws2/lists/menu-ipset_exclude.list', plan)
        self.assertEqual(plan.count('--new'), 1)
        self.assertEqual(plan.count('--ipset='), 1)
        self.assertEqual(plan.count('--hostlist-domains='), 1)
        self.assertNotIn('--filter-udp=', plan)

    def test_ambiguous_scopes_and_unrecognised_options_disable_only_the_link(self):
        base = '--filter-tcp=443 --lua-desync=pass'
        invalid = [{'NFQWS_ARGS': value} for value in [
            '', '--filter-tcp=443', '--lua-desync=fake', '-filter-tcp=443 --lua-desync=pass',
            '--filter-tcp=0 --lua-desync=pass', '--filter-tcp=65536 --lua-desync=pass',
            '--filter-tcp=443 --lua-desync=luaexec:code=test', '--filter-tcp=443 --lua-desync=not_registered',
        ]]
        invalid.extend({'NFQWS_ARGS': base+' '+suffix} for suffix in [
            '--new', '--new=profile', '--filter-tcp=8443', '--filter-udp=443', '--filter-mark=4',
            '--template=foo', '--import=foo', '--ipset-ip=192.0.2.1', '--ipset=/opt/etc/nfqws2/lists/x.list',
            '--hostlist-domains=wrong.example.org', '--hostlist=/opt/etc/nfqws2/lists/x.list',
            '--hostlist-auto=/opt/etc/nfqws2/lists/y.list', '--hostlist-exclude=/opt/etc/nfqws2/lists/../secret',
            '--hostlist-exclude-domains=!', '--ipset-exclude-ip=192.0.2.1/33', '--lua-init=@/tmp/evil.lua',
            '--filter-l7=unknown', '--out-range=<bad', '--out-range=n2', '--in-range=n<n',
            '--alias', '$(id)', 'bad;word', '\n # --new',
        ])
        invalid.extend({'NFQWS_EXTRA_ARGS': value} for value in [
            '', '--hostlist-exclude=/opt/etc/nfqws2/lists/exclude.list', '--hostlist-domains=!',
            '--hostlist=/tmp/a', '--hostlist=/opt/etc/nfqws2/lists/user.list --new',
        ])
        invalid.extend({section: value} for section in ['NFQWS_BASE_ARGS', 'NFQWS_ARGS_CUSTOM',
                       'NFQWS_ARGS_QUIC', 'NFQWS_ARGS_UDP', 'NFQWS_ARGS_IPSET']
                       for value in ['--ipcache-hostname','--ipcache-hostname=1','--ipcache-h','-ipcache-hostname'])
        invalid.extend([{'NFQWS_ARGS': ['--filter-tcp=443']}, {'NFQWS_BASE_ARGS': '--lua-init=throw()'}])
        results = self.plans(*({'overrides': item} for item in invalid))
        for overrides, result in zip(invalid, results, strict=True):
            with self.subTest(overrides=overrides):
                self.assertIsNone(result)

    def test_invalid_name_or_root_rejects_all_names(self):
        cases = [{'domains': [NAMES[0], value]} for value in [
            NAMES[0], '', None, 1, [], '*.example.org', '^foo.test', 'Example.org', 'example.org.',
            '192.0.2.1', '2001:db8::1', 'example.org,extra.org', 'a'*64+'.org', 'localhost', 'x.org --new',
        ]]
        cases.extend([{'domains': []}, {'domains': [f'host{i}.example.org' for i in range(33)]}])
        cases.extend({'roots': [path]} for path in [
            'relative', '/tmp', '/tmp/a/..', '/tmp/a --new', '/opt/other', RUNTIME+'/', '/tmp/secret;false',
        ])
        self.assertEqual(self.plans(*cases), [None]*len(cases))


if __name__ == '__main__':
    unittest.main()
