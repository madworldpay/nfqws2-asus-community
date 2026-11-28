"""Saved-result selection and confirmation are bound to the exact ordered batch."""
import json
import subprocess
import unittest

from test_dpi_normalize import PHP, PUBLIC


class PickerSeededRequestTests(unittest.TestCase):
    def php(self, body):
        code = "require $argv[1].'/strategy-picker-runtime.php';" + body
        result = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC)],
                                capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, '')
        return json.loads(result.stdout)

    def test_only_ordinary_synthesis_accepts_closed_batch_and_matching_rounds(self):
        results = self.php(r"""
        $job=str_repeat('a',32);
        $ids=array_map(fn($ch)=>str_repeat($ch,32),['b','c','d','e','f']);
        $selection=['seed_job'=>$job,'seed_results'=>implode(',',$ids),'rounds'=>'5'];
        $plan=['cmd'=>'pickerplan','csrf_token'=>'x','search'=>'synthesis','extended'=>'0'];
        $start=['cmd'=>'pickersynthesize','csrf_token'=>'x','request_id'=>str_repeat('0',32),'consent'=>'test'];
        $hash=['plan_sha256'=>str_repeat('e',64)];
        $try=static function($input){
            try{NfqwsStrategyPickerRuntime::validateRequest($input);return 'accepted';}
            catch(Throwable $e){return $e->getMessage();}
        };
        $out=[$try($plan+$selection),$try($start+$hash+$selection),$try($plan+[
            'seed_job'=>$job,'seed_results'=>$ids[0],'rounds'=>'1'])];
        foreach([
            $plan+['seed_job'=>$job,'rounds'=>'1'],
            $plan+['seed_results'=>$ids[0],'rounds'=>'1'],
            array_replace($plan,['search'=>'profiles'])+$selection,
            array_replace($plan,['extended'=>'1'])+$selection,
            $plan+$selection+['custom_sites'=>'example.com','custom_only'=>'1'],
            array_replace($start,['cmd'=>'pickerstart'])+$hash+$selection,
            $start+$selection,
            $plan+array_replace($selection,['rounds'=>'4']),
            $plan+array_replace($selection,['seed_results'=>$ids[0].','.$ids[0],'rounds'=>'2']),
            $plan+array_replace($selection,['seed_results'=>implode(', ', $ids)]),
            $plan+array_replace($selection,['seed_results'=>implode(',',array_merge($ids,[$job])),'rounds'=>'6']),
            $plan+array_replace($selection,['seed_job'=>strtoupper($job)]),
            $plan+array_replace($selection,['seed_results'=>$ids]),
        ]as $invalid)$out[]=$try($invalid);
        echo json_encode($out);
        """)
        self.assertEqual(results, ['accepted'] * 3 + ['invalid_request'] * 13)

    def test_canonical_retry_preserves_batch_order_and_legacy_digest(self):
        results = self.php(r"""
        $r=NfqwsStrategyPickerRequest::class;
        $job=str_repeat('a',32);$request=str_repeat('1',32);
        $ids=[str_repeat('b',32),str_repeat('c',32)];
        $one=$r::selection(false,'all',true,null,'auto','1',$job,[$ids[0]]);
        $selection=$r::selection(false,'all',true,null,'auto','2',$job,$ids);
        $mirror=$r::selection(false,'all',true,null,'auto','2',$job,array_reverse($ids));
        $legacy=$r::selection(false,'all',true,null,'auto','2');
        $old=$selection+['request_id'=>$request,'selection_sha256'=>$r::digest($selection)];
        $try=static function($record,$chosen)use($r,$request){
            try{return $r::retry($record,$request,$chosen);}
            catch(Throwable $e){return $e->getMessage();}
        };
        $missing=$old;unset($missing['selection_sha256']);
        $forged=array_replace($old,['seed_results'=>array_reverse($ids)]);
        echo json_encode(['one'=>$one,'two'=>$selection,'same'=>$try($old,$selection),
            'changed'=>$try($old,$mirror),'missing_digest'=>$try($missing,$selection),
            'forged'=>$try($forged,$selection),'legacy_digest'=>$r::digest($legacy)===
                hash('sha256',json_encode([1,null,$legacy],JSON_THROW_ON_ERROR)),
            'distinct_order'=>$r::digest($selection)!==$r::digest($mirror)]);
        """)
        self.assertEqual(results['one'], {
            'search': 'synthesis', 'extended': False, 'goal': 'all',
            'seed_job': 'a' * 32, 'seed_results': ['b' * 32],
        })
        self.assertEqual(results['two']['rounds'], 2)
        self.assertEqual(results['two']['seed_results'], ['b' * 32, 'c' * 32])
        self.assertTrue(results['same'])
        self.assertTrue(results['legacy_digest'])
        self.assertTrue(results['distinct_order'])
        for key in ('changed', 'missing_digest', 'forged'):
            self.assertEqual(results[key], 'request_conflict')

    def test_admission_hash_and_concurrency_recheck_the_saved_batch(self):
        results = self.php(r"""
        $r=NfqwsStrategyPickerRequest::class;$c=NfqwsStrategyPickerConcurrency::class;
        $ids=[str_repeat('b',32),str_repeat('c',32)];
        $selection=$r::selection(false,'all',true,null,'auto','2',str_repeat('a',32),$ids);
        $budget=NfqwsStrategyPickerBudget::coverDomains(NfqwsStrategyPickerBudget::choose(4,900000,0),1);
        $plan=$c::plan('auto',$budget,[]);$choice=$c::record($plan);
        $bind=fn($seed)=>$c::binding($selection,$plan['budget'],$choice,str_repeat('a',64),str_repeat('b',64),str_repeat('c',64),$seed);
        $seed=[['document_sha256'=>str_repeat('d',64)],['document_sha256'=>str_repeat('e',64)]];
        $changed=array_replace($seed,[1=>['document_sha256'=>str_repeat('f',64)]]);
        $job=$selection+['probe_domains'=>['youtube.com'],'budget'=>$plan['budget'],'concurrency_choice'=>$choice,
            'selection_sha256'=>$r::digest($selection)];
        $tampered=array_replace($job,['seed_results'=>array_reverse($ids)]);
        $try=static function($operation){try{return $operation();}catch(Throwable $e){return $e->getMessage();}};
        echo json_encode(['job'=>$try(fn()=>$c::job($job))===$choice,
            'tampered'=>$try(fn()=>$c::job($tampered)),'changed'=>$bind($seed)!==$bind($changed),
            'order'=>$bind($seed)!==$bind(array_reverse($seed)),
            'missing_binding'=>$try(fn()=>$bind(null)),'incomplete_binding'=>$try(fn()=>$bind([$seed[0]]))]);
        """)
        self.assertTrue(results['job'])
        self.assertTrue(results['changed'])
        self.assertTrue(results['order'])
        for key in ('tampered', 'missing_binding', 'incomplete_binding'):
            self.assertEqual(results[key], 'invalid_request')


if __name__ == '__main__':
    unittest.main()
