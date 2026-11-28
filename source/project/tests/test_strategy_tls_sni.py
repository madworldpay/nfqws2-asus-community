import json
import subprocess
import unittest

from test_dpi_normalize import PHP, PUBLIC


class StrategyTlsSniTests(unittest.TestCase):
    def php(self, body):
        result = subprocess.run(
            [PHP, '-n', '-r', "require $argv[1].'/strategy-synthesis.php';" + body, str(PUBLIC)],
            capture_output=True, text=True,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return json.loads(result.stdout)

    def test_scan_gate_requires_a_tls_fake_the_refinement_queue_can_use(self):
        result = self.php(r"""
        $can=fn($recipe)=>NfqwsStrategySynthesis::canRefineMeasuredSni($recipe);
        $recipe=NfqwsStrategySynthesis::blank();$cases=[$can($recipe)];
        $recipe['http']=['method'=>'fake'];$recipe['quic']=['method'=>'fake'];$cases[]=$can($recipe);
        $recipe['tls']=['method'=>'fake','tls_mod'=>'google'];$cases[]=$can($recipe);
        $recipe['tls']=['method'=>'fake','payload'=>'tls_google'];$cases[]=$can($recipe);
        $recipe['tls']=['method'=>'fake','payload'=>'tls_google','tls_mod'=>'ya'];$cases[]=$can($recipe);
        $recipe['tls']=['method'=>'multisplit','fake'=>true,'window'=>1];$cases[]=$can($recipe);
        $recipe['tls']=['method'=>'fake','tls_mod'=>'random'];$cases[]=$can($recipe);
        $recipe['tls']=['method'=>'fake','payload'=>'tls_google','tls_mod'=>'ya'];
        $recipe['overrides']=[['protocol'=>'tls','domains'=>['www.youtube.com'],
            'component'=>['method'=>'multisplit','fake'=>true,'pos'=>'1,midsld']]];
        $cases[]=$can($recipe);
        $recipe['overrides'][0]['component']['method']='unknown';$cases[]=$can($recipe);
        echo json_encode($cases,JSON_THROW_ON_ERROR);""")
        self.assertEqual(result, [False, False, False, False, False, False, True, True, False])

    def test_measured_sni_changes_only_the_existing_tls_fake_modifier(self):
        result = self.php(r"""
        $legacy=[['method'=>'fake','tls_mod'=>'google','repeats'=>2],
            ['method'=>'fake','tls_mod'=>'random','repeats'=>2],['method'=>'fake'],
            ['method'=>'multisplit','pos'=>'1,midsld','fake'=>true,'payload'=>'tls_google','fooling'=>'seq']];
        $keys=[];foreach($legacy as $part){$r=NfqwsStrategySynthesis::blank();$r['tls']=$part;$keys[]=NfqwsStrategySynthesis::key($r);}
        $name='edge.example.com';$pairs=[];
        foreach([$legacy[1],$legacy[2],['method'=>'multisplit','pos'=>'1,midsld','fake'=>true,'tls_mod'=>'random']] as $part){
            $r=NfqwsStrategySynthesis::blank();$r['tls']=$part;
            $before=NfqwsStrategySynthesis::compile($r);$r['tls']['tls_sni']=$name;
            $pairs[]=[$before,NfqwsStrategySynthesis::compile($r)];
        }
        echo json_encode(['keys'=>$keys,'pairs'=>$pairs],JSON_THROW_ON_ERROR);""")
        self.assertEqual(result['keys'], [
            '87318063d37922b6adc9a7bba34f9640c2e142978ff744f2f315c18f54bde69d',
            '3797c86340c505d9418d8601029b1ebabed71c1ebefa6f75fb5829ebaa1d720a',
            'a41fbd77694ac5bccdbd9550ff4e23175e8c6209ed1a490d81612712a4d61820',
            '35fdcb824ca95722c42f762bedfd30733c95f2ac06b11c50d6cab6413b2b9196',
        ])
        for before, after in [result['pairs'][0], result['pairs'][2]]:
            expected = dict(before)
            expected['NFQWS_ARGS'] = expected['NFQWS_ARGS'].replace(
                ':tls_mod=rnd,dupsid:', ':tls_mod=rnd,dupsid,sni=edge.example.com:',
            )
            self.assertEqual(after, expected)
        before, after = result['pairs'][1]
        before['NFQWS_ARGS'] = before['NFQWS_ARGS'].replace(
            ':blob=fake_default_tls:', ':blob=fake_default_tls:tls_mod=sni=edge.example.com:',
        )
        self.assertEqual(after, before)

    def test_rejects_names_that_do_not_fit_the_typed_tls_fake_template(self):
        result = self.php(r"""
        $name='edge.example.com';$cases=[];
        foreach(['https://edge.example.com','edge.example.com:443','edge.example.com,rnd','edge.example.com --new',
            'EDGE.example.com','192.0.2.1','sub.telegram.org','edge.example.com.',null,7] as $sni)
            $cases[]=['tls',['method'=>'fake','tls_sni'=>$sni]];
        foreach(['http','quic'] as $axis)$cases[]=[$axis,['method'=>'fake','tls_sni'=>$name]];
        foreach([['method'=>'fake','payload'=>'zero64'],['method'=>'fake','payload'=>'tls_google'],
            ['method'=>'fake','tls_mod'=>'google'],['method'=>'multisplit'],['method'=>'tls_client_hello_clone']]
            as $component)$cases[]=['tls',$component+['tls_sni'=>$name]];
        $errors=[];
        foreach($cases as [$axis,$component]){
            $recipe=NfqwsStrategySynthesis::blank();$recipe[$axis]=$component;
            try{NfqwsStrategySynthesis::compile($recipe);$errors[]=null;}
            catch(RuntimeException $e){$errors[]=$e->getMessage();}
        }
        $domain=['http'=>true,'tls12'=>false,'tls13'=>true,'quic'=>true];
        $run=['targets'=>str_repeat('a',64),'context_sha256'=>str_repeat('b',64),
            'metrics'=>['tcp'=>['ok'=>1,'total'=>1]],'domains'=>['www.youtube.com'=>$domain]];
        foreach([['outside'=>'edge.example.com'],['edge.example.com','edge.example.com'],
            ['one.example.com','two.example.com','three.example.com','four.example.com'],['xd:8080']] as $names){
            try{NfqwsStrategySynthesis::refinementQueue(NfqwsStrategySynthesis::blank(),[$run,$run],[],'youtube',2,[],$names);$errors[]=null;}
            catch(RuntimeException $e){$errors[]=$e->getMessage();}
        }
        echo json_encode($errors,JSON_THROW_ON_ERROR);""")
        self.assertEqual(result, ['invalid_synthesis_recipe'] * 21)

    def test_queue_prioritizes_a_verified_name_only_at_a_stable_tls_failure(self):
        result = self.php(r"""
        $run=['targets'=>str_repeat('a',64),'context_sha256'=>str_repeat('b',64),
            'metrics'=>['tcp'=>['ok'=>1,'total'=>1]],'domains'=>[
                'www.youtube.com'=>['http'=>true,'tls12'=>false,'tls13'=>true,'quic'=>false],
                'gateway.discord.gg'=>['http'=>true,'tls12'=>true,'tls13'=>true,'quic'=>false],
            ]];
        $parent=NfqwsStrategySynthesis::blank();
        $part=['method'=>'multisplit','pos'=>'1,midsld','fake'=>true,'tls_mod'=>'random','repeats'=>2];
        $parent['overrides']=[['protocol'=>'tls','domains'=>['www.youtube.com'],'component'=>$part]];
        $names=['edge.example.com','second.example.org'];
        $make=fn($p,$runs,$limit,$excluded=[],$sni=[])=>
            NfqwsStrategySynthesis::refinementQueue($p,$runs,[],'youtube,discord',$limit,$excluded,$sni);
        $plain=$make($parent,[$run,$run],2);$new=$make($parent,[$run,$run],2,[],$names);
        $seen=[NfqwsStrategySynthesis::key($new[0])=>true];
        $stable=$run;$stable['domains']['www.youtube.com']['tls12']=true;
        $fixed=$parent;$fixed['overrides'][0]['component']['tls_mod']='google';
        $bare=$parent;unset($bare['overrides'][0]['component']['tls_mod'],$bare['overrides'][0]['component']['fake']);
        echo json_encode(['source'=>$parent,'new'=>$new,'old'=>$plain,'single_after_exclusion'=>$make($parent,[$run,$run],1,$seen,$names),
            'no_names_unchanged'=>$plain===NfqwsStrategySynthesis::refinementQueue($parent,[$run,$run],[],'youtube,discord',2),
            'unstable_unchanged'=>$make($parent,[$run,$stable],2,[],$names)===$make($parent,[$run,$stable],2),
            'fixed_unchanged'=>$make($fixed,[$run,$run],2,[],$names)===$make($fixed,[$run,$run],2),
            'bare_unchanged'=>$make($bare,[$run,$run],2,[],$names)===$make($bare,[$run,$run],2)],JSON_THROW_ON_ERROR);""")
        for key in ('no_names_unchanged', 'unstable_unchanged', 'fixed_unchanged', 'bare_unchanged'):
            self.assertTrue(result[key], key)
        parent = result['source']
        for candidate, name in zip(result['new'], ['edge.example.com', 'second.example.org'], strict=True):
            old_rule = parent['overrides'][0]
            self.assertEqual(candidate['overrides'][-1], old_rule)
            self.assertEqual(candidate['overrides'][0], dict(old_rule, component=dict(old_rule['component'], tls_sni=name)))
            self.assertEqual({k: v for k, v in candidate.items() if k != 'overrides'},
                             {k: v for k, v in parent.items() if k != 'overrides'})
        self.assertEqual(result['single_after_exclusion'], result['new'][1:])


    def test_fresh_sni_queue_pairs_one_guarded_tls_target_with_the_same_control(self):
        result = self.php(r"""
        $fail=['http'=>true,'tls12'=>false,'tls13'=>true,'quic'=>true];
        $green=array_replace($fail,['tls12'=>true]);
        $run=['targets'=>str_repeat('a',64),'context_sha256'=>str_repeat('b',64),
            'metrics'=>['tcp'=>['ok'=>4,'total'=>4]],'domains'=>[
                'a-other.example'=>$fail,'youtube.com'=>$fail,'studio.youtube.com'=>$green,'www.youtube.com'=>$fail,
            ]];
        $names=['edge.example.com','second.example.org','third.example.net'];
        $recipes=NfqwsStrategySynthesis::measuredSniQueue([$run,$run],'all',$names);
        echo json_encode(['recipes'=>$recipes,'compiled'=>array_map([NfqwsStrategySynthesis::class,'compile'],$recipes),
            'blank'=>NfqwsStrategySynthesis::blank()],JSON_THROW_ON_ERROR);""")
        control, *candidates = result['recipes']
        self.assertEqual(control, dict(result['blank'], overrides=[{
            'protocol': 'tls', 'domains': ['www.youtube.com'],
            'component': {'method': 'fake', 'fooling': 'seq', 'repeats': 2, 'tls_mod': 'random'},
        }]))
        control_args = result['compiled'][0]['NFQWS_ARGS_CUSTOM']
        self.assertIn(':blob=fake_default_tls:tls_mod=rnd,dupsid:tcp_seq=10000:repeats=2', control_args)
        for candidate, compiled, name in zip(
            candidates, result['compiled'][1:], ['edge.example.com', 'second.example.org', 'third.example.net'],
            strict=True,
        ):
            rule = control['overrides'][0]
            self.assertEqual(candidate, dict(control, overrides=[dict(rule, component=dict(rule['component'], tls_sni=name))]))
            self.assertEqual(compiled, dict(result['compiled'][0], NFQWS_ARGS_CUSTOM=control_args.replace(
                ':tls_mod=rnd,dupsid:', f':tls_mod=rnd,dupsid,sni={name}:',
            )))

    def test_fresh_sni_queue_requires_same_context_and_an_in_scope_repeated_tls_failure(self):
        result = self.php(r"""
        $fail=['http'=>false,'tls12'=>false,'tls13'=>true,'quic'=>false];
        $run=['targets'=>str_repeat('a',64),'context_sha256'=>str_repeat('b',64),
            'metrics'=>['tcp'=>['ok'=>1,'total'=>1]],'domains'=>['a-other.example'=>$fail]];
        $good=$run;$good['domains']['a-other.example']['tls12']=true;
        $changed=$run;$changed['context_sha256']=str_repeat('c',64);
        $parent=$run;$parent['domains']['green.a-other.example']=$good['domains']['a-other.example'];
        $name='edge.example.com';
        $make=fn($runs,$goal,$names)=>NfqwsStrategySynthesis::measuredSniQueue($runs,$goal,$names);
        echo json_encode([
            $make([$run,$run],'youtube',[$name]),$make([$run,$good],'all',[$name]),
            $make([$good,$good],'all',[$name]),$make([$run,$changed],'all',[$name]),
            $make([$run],'all',[$name]),$make([$parent,$parent],'all',[$name]),
            $make([$run,$run],'all',[]),$make([$run,$run],'all',['edge:443']),
            $make([$run,$run],'all',[$name,$name]),
            $make([$run,$run],'all',[$name,'two.example.com','three.example.com','four.example.com']),
        ],JSON_THROW_ON_ERROR);""")
        self.assertEqual(result, [[]] * 10)


if __name__ == '__main__':
    unittest.main()
