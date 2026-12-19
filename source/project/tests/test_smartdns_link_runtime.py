"""Timed observations accept only fresh addresses of the requested DNS family."""
import json
import os
from pathlib import Path
import tempfile
import subprocess
import unittest

from test_dpi_normalize import PHP, PUBLIC


class SmartDnsLinkRuntimeTests(unittest.TestCase):
    def leases(self, answer, family='A', started=10.25):
        script = '''
require $argv[1].'/smartdns-link-runtime.php';
$fixture=json_decode(stream_get_contents(STDIN),true,20,JSON_THROW_ON_ERROR);
echo json_encode(NfqwsSmartDnsLinkRuntime::responseLeases(
    $fixture['answer'],$fixture['family'],$fixture['start']
),JSON_THROW_ON_ERROR);
'''
        result = subprocess.run(
            [PHP, '-n', '-r', script, str(PUBLIC)],
            input=json.dumps({'answer': answer, 'family': family, 'start': started}),
            capture_output=True, text=True, check=True, timeout=5,
        )
        self.assertEqual(result.stderr, '')
        return json.loads(result.stdout)

    @staticmethod
    def answer(addresses, ttls):
        return {'ok': True, 'truncated': False, 'rcode': 0,
                'answers': addresses, 'answer_ttl_s': ttls}

    def test_deadlines_are_based_on_query_start_with_a_bounded_lifetime(self):
        value = self.leases(self.answer(['8.8.8.8', '1.1.1.1', '8.8.8.8'], [15, 700, 4]))
        self.assertEqual(value, {'8.8.8.8': 14.25, '1.1.1.1': 310.25})

    def test_selects_global_address_of_requested_family(self):
        value = self.leases(self.answer([
            '127.0.0.1', '192.168.10.1', '169.254.169.254', '8.8.8.8', '2606:4700:4700::1111',
        ], [60]*5))
        self.assertEqual(value, {'8.8.8.8': 70.25})
        value = self.leases(self.answer([
            '::1', '::ffff:8.8.8.8', 'fe80::1', '2606:4700:4700::1111',
        ], [60]*4), 'AAAA')
        self.assertEqual(value, {'2606:4700:4700::1111': 70.25})

    def test_ambiguous_ttl_never_grants_a_lifetime(self):
        self.assertEqual(self.leases(self.answer(['8.8.8.8'], [0])), {'8.8.8.8': 10.25})
        for ttls in [None, [], ['5'], [2**31], [-1], [1, 2]]:
            with self.subTest(ttls=ttls):
                self.assertIsNone(self.leases(self.answer(['8.8.8.8'], ttls)))

    def test_authoritative_empty_answer_differs_from_failed_query(self):
        self.assertEqual(self.leases({'ok': False, 'truncated': False, 'answers': [],
                                     'reason': 'no_address', 'rcode': 0}), [])
        self.assertIsNone(self.leases({'ok': False, 'truncated': False, 'answers': [],
                                      'reason': 'timeout', 'rcode': -1}))
        self.assertIsNone(self.leases({'ok': False, 'truncated': True, 'answers': [],
                                      'reason': 'truncated', 'rcode': 0}))

    def run_php(self, script, fixture):
        code = "require $argv[1].'/smartdns-link-runtime.php';" + script
        result = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC)], input=json.dumps(fixture),
                                capture_output=True, text=True, check=True, timeout=10)
        self.assertEqual(result.stderr, '')
        return json.loads(result.stdout)

    def test_oldest_due_probes_cannot_be_starved_by_short_lived_names(self):
        script = """
$r=new ReflectionClass(NfqwsSmartDnsLinkRuntime::class);$worker=$r->newInstanceWithoutConstructor();
$due=$r->getProperty('due');$batch=$r->getMethod('dueQueries');
$fixture=json_decode(stream_get_contents(STDIN),true);$session=['names'=>$fixture,'ipv6'=>true];
$seen=[];$memory=[];$now=100.0;
for($i=0;$i<16;$i++){
    $due->setValue($worker,$memory);$queries=$batch->invoke($worker,$session,$now);
    foreach($queries as [$name,$type]){$seen[]="$name/$type";$memory[$name][$type]=$now+0.5;}
    $now+=0.75;
}
echo json_encode($seen);
"""
        names = [f'host{i:02}.example.org' for i in range(32)]
        seen = self.run_php(script, names)
        self.assertEqual(len(seen), 64)
        self.assertEqual(set(seen), {f'{name}/{kind}' for name in names for kind in ('A','AAAA')})

    def test_full_group_session_can_hold_long_valid_names(self):
        script = """
$r=new ReflectionClass(NfqwsSmartDnsLinkRuntime::class);$worker=$r->newInstanceWithoutConstructor();
$f=json_decode(stream_get_contents(STDIN),true);$r->getProperty('root')->setValue($worker,$f['root']);
$r->getProperty('owner')->setValue($worker,$f['owner']);
$session=['version'=>1,'boot'=>trim(file_get_contents('/proc/sys/kernel/random/boot_id')),
'id'=>str_repeat('1',32),'names'=>$f['names'],'selection'=>['config_hash'=>str_repeat('a',64)],'ipv6'=>true];
file_put_contents($f['root'].'/session',json_encode($session));chmod($f['root'].'/session',0600);
echo json_encode($r->getMethod('session')->invoke($worker)['names']);
"""
        names = [f'{i:02}.' + '.'.join(['a'*61]*3) + '.example.org' for i in range(32)]
        with tempfile.TemporaryDirectory() as root:
            self.assertEqual(self.run_php(script, {'root': root, 'owner': os.getuid(), 'names': names}), names)

    def test_batch_runs_four_independent_probes_and_isolates_bad_responses(self):
        script = """
$r=new ReflectionClass(NfqwsSmartDnsLinkRuntime::class);$worker=$r->newInstanceWithoutConstructor();
$f=json_decode(stream_get_contents(STDIN),true);
$results=$r->getMethod('queryBatch')->invoke($worker,$f['probe'],'6054',$f['queries']);
echo json_encode(array_map(fn($v)=>$v===null?null:array_keys($v),$results));
"""
        with tempfile.TemporaryDirectory() as root:
            probe = Path(root) / 'probe'
            probe.write_text("""#!/usr/bin/python3
import json, pathlib, sys, time
root=pathlib.Path(__file__).parent
name=sys.argv[3]
(root/name).touch()
end=time.monotonic()+0.3
while len(list(root.glob('*.example.org')))<4 and time.monotonic()<end:
    time.sleep(0.01)
if len(list(root.glob('*.example.org')))<4 or name.startswith('bad'):
    print('invalid');sys.exit(0)
print(json.dumps({'ok':True,'truncated':False,'rcode':0,'answers':['8.8.8.8'],'answer_ttl_s':[4]}))
""")
            probe.chmod(0o700)
            queries = [[name, 'A'] for name in ('one.example.org','two.example.org','bad.example.org','four.example.org')]
            results = self.run_php(script, {'probe': str(probe), 'queries': queries})
            self.assertEqual(results, [['8.8.8.8'], ['8.8.8.8'], None, ['8.8.8.8']])
