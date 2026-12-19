"""Profile readiness must not impose an external resolver availability gate."""
import json
import subprocess
import unittest
from test_dpi_normalize import PHP, PUBLIC
from test_smartdns_profile import profile, upstream


class SmartDnsProbeTests(unittest.TestCase):
    def validate(self, value=None, mode='ready', observations=True):
        code = r'''$file=$argv[1].'/smartdns-probe.php';
        if(!is_file($file)){echo json_encode(['value'=>['error'=>'missing_probe_coordinator'],'events'=>[]]);exit;}
        require $file;$input=json_decode(stream_get_contents(STDIN),true);$events=[];$time=100.0;
        $deps=['uptime'=>function()use(&$time){return $time;},'bundle'=>fn()=>'/trusted/bundle',
          'baseline'=>fn()=>['hash'=>str_repeat('a',64)],
          'candidate'=>function($request)use(&$events,&$time,$input){
            $events[]=$request;$mode=$input['mode'];
            if($mode==='busy')throw new RuntimeException('port_busy');
            if($mode==='memory')throw new RuntimeException('insufficient_memory');
            if($mode==='budget')$time+=95;
            if($mode==='group_coverage' && $request['server_id']==='late')throw new RuntimeException('timed_out');
            $out=[];
            foreach($request['names'] as $name)foreach(['A','AAAA'] as $type){
              $ok=$type==='A' && !str_contains($request['config'],'wrong.example') && $mode!=='fail';
              if($mode==='group_coverage' && $request['server_id']==='bad')$ok=false;
              $answer=['ok'=>$ok,'rcode'=>0,'truncated'=>false,'answers'=>$ok?['192.0.2.1']:[],'reason'=>'PRIVATE_ERROR_CANARY'];
              if($mode==='nodata' && $name!=='example.com')$answer=['ok'=>false,'rcode'=>0,'truncated'=>false,'answers'=>[],'reason'=>'no_address'];
              if($mode==='nodata_control')$answer=['ok'=>false,'rcode'=>0,'truncated'=>false,'answers'=>[],'reason'=>'no_address'];
              $udp=$answer;$tcp=$answer;
              if($mode==='tc'){$udp['ok']=false;$udp['truncated']=true;}
              if($mode==='tc_fail'){$udp['ok']=false;$udp['truncated']=true;$tcp['ok']=false;}
              if(in_array($mode,['ttl','bad_ttl'],true) && $type==='A' && $ok){
                $udp['truncated']=true;
                $udp['answer_ttl_s']=[90];
                $tcp['answers']=['192.0.2.1','192.0.2.1'];
                $tcp['answer_ttl_s']=$mode==='ttl'?[41,13]:[41,'13'];
              }
              $out[]=['name'=>$name,'type'=>$type,'udp'=>$udp,'tcp'=>$tcp];
            }
            return ['started'=>true,'syntax_ok'=>$mode!=='syntax','results'=>$out];
          }];
        if($input['mode']==='no_guard')unset($deps['candidate']);
        try{$v=(new AsusSmartDnsProbe(new AsusSmartDnsInstaller(),$deps))->validate($input['profile'],str_repeat('b',32),$input['observations']);}
        catch(Throwable $e){$v=['error'=>$e->getMessage(),'checks'=>$e instanceof AsusSmartDnsValidationError?$e->checks:[]];}
        echo json_encode(['value'=>$v,'events'=>$events]);'''
        p = subprocess.run([PHP,'-n','-r',code,str(PUBLIC)],input=json.dumps({
            'profile':value or profile(),'mode':mode,'observations':observations,
        }),capture_output=True,text=True,timeout=8)
        self.assertEqual(p.returncode,0,p.stdout+p.stderr)
        self.assertEqual(p.stderr,'')
        return json.loads(p.stdout)

    def test_all_selected_servers_are_preserved_in_one_configuration_check(self):
        v=self.validate(
            profile(upstream(),upstream('special',default=False,domains=[dict(name='image.tmdb.org',include_subdomains=False)])),
            observations=False,
        )
        self.assertNotIn('error',v['value'])
        self.assertEqual(len(v['events']),1)
        event=v['events'][0]
        self.assertEqual(event['stage'],'profile')
        self.assertEqual(event['config'].count('server-tls '),2)
        self.assertIn('-exclude-default-group',event['config'])
        self.assertIn('image.tmdb.org',event['config'])
        self.assertEqual(v['value']['scope'],'configuration_only')
        self.assertEqual(v['value']['profile_hash'],v['events'][-1]['profile_hash'])
        self.assertEqual(v['value']['expires_uptime'],700)
        self.assertNotIn('upstream_group', {check['stage'] for check in v['value']['checks']})

    def test_ttl_is_bound_to_matching_profile_and_actual_transport(self):
        for mode, expected in [('ttl', {'192.0.2.1': 13}), ('bad_ttl', None)]:
            with self.subTest(mode=mode):
                preview = self.validate(mode=mode)['value']
                check = preview['checks'][0]
                self.assertEqual(check['answers'], ['192.0.2.1'])
                self.assertEqual(check['transport'], 'tcp')
                self.assertEqual(check['profile_hash'], preview['profile_hash'])
                self.assertEqual(check.get('answer_ttl_s'), expected)
                for other in preview['checks'][1:]:
                    self.assertNotIn('answer_ttl_s', other)

    def test_group_coverage_is_based_on_the_observations_already_taken(self):
        value = profile(upstream('good'), upstream('bad'), upstream('late', default=False))
        value['category_routes'] = [
            {
                'id': str(index) * 32,
                'enabled': index != 4,
                'upstreams': servers,
                'domains': [{'name': f'group{index}.example.org', 'include_subdomains': False}],
            }
            for index, servers in enumerate((['good', 'late'], ['bad'], ['bad', 'late'], ['late'], ['good']))
        ]
        result = self.validate(value, 'group_coverage')
        preview = result['value']
        self.assertNotIn('error', preview)
        self.assertEqual([event['stage'] for event in result['events']], ['profile', 'upstream', 'upstream', 'upstream'])
        coverage = {
            check['group_id']: check for check in preview['checks'] if check['stage'] == 'upstream_group'
        }
        expected = {
            'default': ('degraded', 1, 1, 0),
            '0' * 32: ('available', 1, 0, 1),
            '1' * 32: ('no_answer', 0, 1, 0),
            '2' * 32: ('inconclusive', 0, 1, 1),
            '3' * 32: ('inconclusive', 0, 0, 1),
        }
        self.assertEqual(set(coverage), set(expected))
        for group_id, (state, answered, failed, not_checked) in expected.items():
            check = coverage[group_id]
            self.assertEqual(check['state'], state)
            self.assertEqual(check['profile_hash'], preview['profile_hash'])
            self.assertEqual(check['name'], 'example.com')
            self.assertEqual(check['ok'], answered > 0)
            self.assertEqual((check['answered_count'], check['failed_count'], check['not_checked_count']),
                             (answered, failed, not_checked))

    def test_group_coverage_ignores_stale_and_ambiguous_evidence(self):
        script = """
        require $argv[1].'/smartdns-probe.php';
        $profile=['upstreams'=>[['id'=>'a','default'=>true],['id'=>'b','default'=>true]]];
        $hash=str_repeat('a',64);
        $one=['stage'=>'upstream','profile_hash'=>$hash,'name'=>'example.com','server_id'=>'a','ok'=>true];
        $stale=array_replace($one,['profile_hash'=>str_repeat('b',64),'server_id'=>'b']);
        echo json_encode(NfqwsSmartDnsUpstreamCoverage::summarize($profile,$hash,[$one,$stale,$one]));
        """
        process = subprocess.run([PHP, '-n', '-r', script, str(PUBLIC)], capture_output=True, text=True, timeout=8, check=True)
        self.assertEqual(process.stderr, '')
        [summary] = json.loads(process.stdout)
        self.assertEqual(summary['state'], 'inconclusive')
        self.assertEqual((summary['answered_count'], summary['failed_count'], summary['not_checked_count']), (0, 0, 2))

    def test_external_no_address_does_not_reject_a_valid_configuration(self):
        p=profile(upstream(domains=[dict(name='githubusercontent.com',include_subdomains=True)]))
        v=self.validate(p,'nodata_control');self.assertNotIn('error',v['value'])
        self.assertFalse(v['value']['service_success_tested'])
        self.assertEqual(v['value']['profile_hash'],self.validate(p)['value']['profile_hash'])

    def test_nonanswering_server_remains_selected_and_tls_verification_stays_enabled(self):
        v=self.validate(profile(upstream(),upstream('wrong',tls_name='wrong.example')))
        self.assertNotIn('error',v['value'])
        self.assertIn('-tls-host-verify wrong.example',v['value']['config'])
        self.assertEqual(v['value']['config'].count('server-tls '),2)
        self.assertNotIn('no-check-certificate',v['value']['config'])
        self.assertNotIn('PRIVATE_ERROR_CANARY',json.dumps(v['value']))

    def test_network_failure_is_not_configuration_failure(self):
        v=self.validate(mode='tc')
        self.assertNotIn('error',v['value'])
        probes = [c for c in v['value']['checks'] if c['stage'] in ('profile', 'upstream')]
        self.assertEqual(len(probes), 2)
        self.assertTrue(all(c['transport']=='tcp' for c in probes))
        self.assertNotIn('error',self.validate(mode='tc_fail')['value'])
        self.assertNotIn('error',self.validate(mode='fail')['value'])

    def test_busy_ports_never_issue_stop_or_kill(self):
        v=self.validate(mode='busy')
        self.assertEqual(v['value']['error'],'port_busy')
        self.assertEqual([e['port'] for e in v['events']],list(range(16053,16063)))
        self.assertTrue(all(set(e).isdisjoint({'stop','kill','pid'}) for e in v['events']))

    def test_global_budget_and_syntax_are_not_success(self):
        self.assertEqual(self.validate(mode='budget')['value']['error'],'timed_out')
        self.assertEqual(self.validate(mode='syntax')['value']['error'],'invalid_configuration')

    def test_resource_exhaustion_is_not_reported_as_bad_dns_or_binary(self):
        self.assertEqual(self.validate(mode='memory')['value']['error'],'insufficient_memory')

    def test_unmanaged_worker_cannot_run_candidates(self):
        self.assertEqual(self.validate(mode='no_guard')['value']['error'],'guard_unavailable')


if __name__=='__main__': unittest.main()
