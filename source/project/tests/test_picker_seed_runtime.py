import hashlib
import unittest

import test_strategy_picker


class SeedKitTests(unittest.TestCase):
    def test_seeded_plan_reuses_the_original_discovered_media_target(self):
        result=test_strategy_picker.PickerTests().php(r"""require $argv[1].'/strategy-picker-runtime.php';
        $root=$argv[2].'/config';mkdir($root);mkdir($root.'/lists');mkdir($root.'/strategy-picker');
        foreach(['synthesis-user.list'=>"youtube.com\n",'synthesis-auto.list'=>'','synthesis-exclude.list'=>"t.me\n"]as $file=>$bytes)
            file_put_contents($root.'/lists/'.$file,$bytes);
        $original="NFQWS_ARGS=\"--filter-tcp=80\"\n".
            "NFQWS_EXTRA_ARGS=\"--hostlist=/opt/etc/nfqws2/lists/synthesis-user.list --hostlist-auto=/opt/etc/nfqws2/lists/synthesis-auto.list --hostlist-exclude=/opt/etc/nfqws2/lists/synthesis-exclude.list\"\n";
        $path=$root.'/nfqws2.conf';file_put_contents($path,$original);$uid=(int)$argv[3];
        $s=new NfqwsStrategyPickerState($argv[2].'/picker',$uid,$root);
        $r=new NfqwsStrategyPickerRuntime($s,new NfqwsStrategyPickerConfig($s,$path,$uid));
        $planner=new ReflectionMethod($r,'planSelection');
        $selection=NfqwsStrategyPickerRequest::selection(false,'youtube',true,null,'auto','2');
        $first=$planner->invoke($r,$selection);
        $media=NfqwsYoutubeMediaDiscovery::replaceSlot($first['probe_domains'],'rr1---sn-h0jelne7.googlevideo.com');
        $id=str_repeat('a',32);
        $old=$selection+['id'=>$id,'restored'=>true,'state'=>'completed','library_namespace'=>'job-v1',
            'original_sha256'=>hash('sha256',$original),'selection_sha256'=>NfqwsStrategyPickerRequest::digest($selection),
            'budget'=>$first['budget'],'concurrency_choice'=>$first['concurrency_choice'],
            'probe_domains'=>$media['domains'],'youtube_media_target'=>$media['target'],'youtube_media_pending'=>false];
        $s->write($old);
        $lib=$s->profileLibrary($old);$entry=$lib->entry($lib->capture('Fixture seed')['id']);
        $recipe=NfqwsStrategySynthesis::blank();
        $raw=NfqwsStrategyPickerConfig::candidate($original,NfqwsStrategySynthesis::bind($recipe,$entry['config']));
        $sample=['request_pool'=>array_intersect_key($first['concurrency_choice'],array_flip(['policy_version','requested','effective'])),
            'targets'=>str_repeat('1',64),'context_sha256'=>str_repeat('2',64),'metrics'=>['tcp'=>['ok'=>1,'total'=>1]],
            'domains'=>[$media['target']=>['http'=>true,'tls12'=>true,'tls13'=>true,'quic'=>true]]];
        $profile=['id'=>$entry['id'],'name'=>'Fixture seed','source'=>'synthesis','sample_type'=>'exploratory','components'=>$recipe,
            'recipe'=>'s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16),'runs'=>[$sample],'config_sha256'=>hash('sha256',$raw)];
        $ref=$s->createMeasuredResult(['job_id'=>$id,'kind'=>'measurement','round'=>1,'profile'=>$profile,
            'native_config_base64'=>base64_encode($raw),'binding'=>['original_sha256'=>$old['original_sha256']]]);
        $wire=['type'=>'nfqws2_strategy','schema_version'=>2,'versions'=>['core'=>'1.3.2-asus6+b127','web'=>'0.1.4'],
            'purpose'=>'Local fixture','operator'=>'Example ISP','comment'=>'','mode'=>'blocks',
            'shared'=>['NFQWS_BASE_ARGS'=>'--debug=0'],'blocks'=>[['key'=>'NFQWS_ARGS','value'=>'--filter-tcp=80']],'dependencies'=>[]];
        $doc=$s->createMeasuredDocument(['job_id'=>$id,'round'=>1,'measurement'=>$ref,
            'config_sha256'=>$profile['config_sha256']],json_encode($wire,JSON_THROW_ON_ERROR));
        $old['measured_results']=[['id'=>$ref['id'],'reference'=>$ref,'document'=>$doc,'name'=>$profile['name'],
            'round'=>1,'sample_type'=>'exploratory']];$s->write($old);$old=$s->read();
        $next=NfqwsStrategyPickerRequest::selection(false,'youtube',true,null,'auto','1',$id,[$ref['id']]);
        $plan=$planner->invoke($r,$next,$old);
        $out=['target'=>$plan['youtube_media_target'],'pending'=>$plan['youtube_media_pending'],
            'same_domains'=>$plan['probe_domains']===$old['probe_domains'],
            'same_count'=>$plan['budget']['domain_count']===$old['budget']['domain_count'],
            'labels'=>$plan['seed_labels'],'source_preserved'=>$s->read()===$old];
        $bad=array_replace($old,['youtube_media_target'=>'rr1---sn-elsewhere.googlevideo.com']);$s->write($bad);$bad=$s->read();
        try{$planner->invoke($r,$next,$bad);}catch(RuntimeException $e){$out['refusal']=$e->getMessage();}
        echo json_encode($out);
        """)
        self.assertEqual(result,{'target':'rr1---sn-h0jelne7.googlevideo.com','pending':False,
                                 'same_domains':True,'same_count':True,'labels':['1-1'],
                                 'source_preserved':True,'refusal':'source_changed'})

    def test_refinement_copies_sealed_inputs_and_rejects_changed_archive(self):
        result = test_strategy_picker.PickerTests().php(r"""require $argv[1].'/strategy-picker-runtime.php';
        $root=$argv[2].'/resources';mkdir($root);mkdir($root.'/blobs');mkdir($root.'/lists');
        file_put_contents($root.'/blobs/example.bin','sealed');
        file_put_contents($root.'/lists/synthesis-auto.list','');
        $raw="NFQWS_BASE_ARGS=\"--blob=synthesis_tls_google:@/opt/etc/nfqws2/blobs/example.bin\"\n".
             "NFQWS_EXTRA_ARGS=\"--hostlist-auto=/opt/etc/nfqws2/lists/synthesis-auto.list\"\n";
        file_put_contents($root.'/nfqws2.conf',$raw);
        $source=new NfqwsDeviceProfilesLibrary($argv[2].'/old',$argv[2].'/old-files',$root,(int)$argv[3],[]);
        $target=new NfqwsDeviceProfilesLibrary($argv[2].'/new',$argv[2].'/new-files',$root,(int)$argv[3],[]);
        $origin=$source->capture('fixture')['id'];
        $old=$argv[2].'/old-files/'.$origin;
        file_put_contents($root.'/blobs/example.bin','new live bytes');
        file_put_contents($old.'/lists/synthesis-auto.list',"learned.example\n");
        $copy=$target->entry($target->copySynthesis('Основа · 3-22',$source,$origin)['id']);
        $rebased=$argv[2].'/new-files/'.$copy['id'];
        $eae=['copy'=>$copy['files']['blobs/example.bin'],
              'rebased'=>str_contains($copy['config']['NFQWS_BASE_ARGS'],$rebased.'/blobs/example.bin'),
              'fresh_auto'=>file_get_contents($rebased.'/lists/synthesis-auto.list'),
              'old_auto'=>file_get_contents($old.'/lists/synthesis-auto.list'),
              'original'=>file_get_contents($root.'/nfqws2.conf')===$raw];
        file_put_contents($old.'/blobs/example.bin','tamper');
        try{$target->copySynthesis('changed',$source,$origin);$eae['tamper']='accepted';}
        catch(RuntimeException $e){$eae['tamper']=$e->getMessage();}
        echo json_encode($eae);""")
        self.assertEqual(result, {
            'copy': hashlib.sha256(b'sealed').hexdigest(),
            'rebased': True, 'fresh_auto': '', 'old_auto': 'learned.example\n',
            'original': True, 'tamper': 'source_changed',
        })


    def test_picked_seeds_use_one_restored_round_each_in_selection_order(self):
        result = test_strategy_picker.PickerTests().php(r"""require $argv[1].'/strategy-synthesis-runtime.php';
        $s=new NfqwsStrategyPickerState($argv[2].'/picker',(int)$argv[3]);
        $labels=['3-22','3-13'];$id=str_repeat('c',32);
        $seed=str_repeat('a',32);
        $selection=NfqwsStrategyPickerRequest::selection(false,'all',true,null,'auto','2',$seed,[str_repeat('b',32),str_repeat('e',32)]);
        $domains=['youtube.com'];$budget=NfqwsStrategyPickerBudget::coverDomains(NfqwsStrategyPickerBudget::choose(4,3000000,0.0),count($domains));
        $plan=NfqwsStrategyPickerConcurrency::plan('auto',$budget,[]);
        $s->write($selection+['id'=>$id,'seed_labels'=>$labels,'probe_domains'=>$domains,'budget'=>$plan['budget'],
          'selection_sha256'=>NfqwsStrategyPickerRequest::digest($selection),'concurrency_choice'=>NfqwsStrategyPickerConcurrency::record($plan)]);
        $runtime=new class($s){
          use NfqwsStrategySynthesisRuntime;
          public array $trace=[];
          public function __construct(private $store){}
          public function run(){ $this->synthesisWork(); }
          private function checkpoint():void{}
          private function assertOriginal():void{$this->trace[]='restored';}
          private function preflight():void{$this->trace[]='preflight';}
          private function phase(string $phase,array $value=[]):void{
            $this->store->write(array_replace($this->store->read(),$value,['phase'=>$phase]));
          }
          private function synthesisRefinementRound(int $number):void{
            $label=$this->store->read()['seed_labels'][$number-1];
            $this->trace[]=$label;
            $this->phase('restoring',['restored'=>true,'profiles'=>[],'winner'=>null,
              'generation'=>['verified'=>$number===2,'versus_seed'=>['eligible'=>$number===2,
                'reason'=>$number===2?'improved':'no_improvement','gain'=>$number===2?1:0],'seed_label'=>$label]]);
          }
          private function synthesisRound(?array $previousWinner=null):void{throw new RuntimeException('ordinary_called');}
        };
        $runtime->run();$done=$s->read();
        echo json_encode(['trace'=>$runtime->trace,'status'=>$done['state'],
          'count'=>$done['series']['completed'],'selected'=>$done['series']['selected'],
          'card'=>$done['generation']['seed_label']]);""")
        self.assertEqual(result, {'trace': ['3-22', 'restored', 'restored', 'preflight',
                                            '3-13', 'restored'],
                                  'status': 'completed', 'count': 2, 'selected': 2, 'card': '3-13'})

    def test_cancelled_refinement_with_saved_control_resolves_exact_archived_seed(self):
        result = test_strategy_picker.PickerTests().php(r"""require $argv[1].'/strategy-synthesis-runtime.php';
        $parent=str_repeat('a',32);$run=str_repeat('b',32);
        $selection=['seed_job'=>$parent,'seed_results'=>[str_repeat('c',32)]];
        $state=new NfqwsStrategyPickerState($argv[2].'/picker',(int)$argv[3],$argv[2]);
        $original=['id'=>$parent,'state'=>'completed','restored'=>true];$state->write($original);
        $archive=new NfqwsStrategyPickerState($state->root.'/job-'.$parent,(int)$argv[3],$argv[2]);$archive->write($original);
        $runtime=new class($state){
            use NfqwsStrategySynthesisRuntime;
            public function __construct(private $store){}
            public function locate(array $selection,array $job):string{
                try{return $this->synthesisRefinementSource($selection,$job)->root;}
                catch(RuntimeException $e){return $e->getMessage();}
            }
        };
        $cancelled=['id'=>$run,'state'=>'cancelled','code'=>'cancelled','restored'=>true,
            'seed_job'=>$parent,'seed_results'=>$selection['seed_results'],'measured_results'=>[]];
        $values=[];
        foreach([
          [$selection,$original],[$selection,$cancelled],
          [array_replace($selection,['seed_results'=>[str_repeat('d',32)]]),$cancelled],
          [$selection,array_replace($cancelled,['measured_results'=>[['id'=>'a']]])],
          [$selection,array_replace($cancelled,['restored'=>false])],
          [$selection,$cancelled+['engine_trial'=>['active'=>true]]],
        ]as [$inputs,$stateRow])$values[]=$runtime->locate($inputs,$stateRow);
        echo json_encode([$values,$state->root,$archive->root]);""")
        outcomes, live, archived = result
        self.assertEqual(outcomes, [live, archived, 'source_changed', archived, 'source_changed', 'source_changed'])

    def test_completed_refinement_reuses_seed_and_loads_only_verified_child_history(self):
        result = test_strategy_picker.PickerTests().php(r"""require $argv[1].'/strategy-synthesis-runtime.php';
        $seedId=str_repeat('a',32);$prior=str_repeat('b',32);$old=str_repeat('c',64);
        $store=new NfqwsStrategyPickerState($argv[2].'/picker',(int)$argv[3],$argv[2]);
        $selection=NfqwsStrategyPickerRequest::selection(false,'all',true,null,'auto','1',$seedId,[str_repeat('d',32)]);
        $domains=['youtube.com'];$budget=NfqwsStrategyPickerBudget::coverDomains(NfqwsStrategyPickerBudget::choose(4,3000000,0.0),count($domains));
        $plan=NfqwsStrategyPickerConcurrency::plan('auto',$budget,[]);
        $choice=NfqwsStrategyPickerConcurrency::record($plan);
        $sample=['request_pool'=>array_intersect_key($choice,array_flip(['policy_version','requested','effective']))];
        $sample+=['targets'=>str_repeat('1',64),'context_sha256'=>str_repeat('2',64),
            'metrics'=>['tcp'=>['ok'=>1,'total'=>1]],'domains'=>['youtube.com'=>[
            'http'=>false,'tls12'=>true,'tls13'=>true,'quic'=>false]]];
        $job=$selection+['id'=>$prior,'state'=>'completed','restored'=>true,'probe_domains'=>$domains,'budget'=>$plan['budget'],
            'selection_sha256'=>NfqwsStrategyPickerRequest::digest($selection),'concurrency_choice'=>$choice,
            'measured_results'=>[],'matrix'=>['tested'=>1],'seed_binding'=>[['history'=>['tested'=>[$old],'controls'=>[]]]]];
        $store->write($job);
        $archive=new NfqwsStrategyPickerState($store->root.'/job-'.$seedId,(int)$argv[3],$argv[2]);
        $archive->write(['id'=>$seedId,'state'=>'completed','restored'=>true]);
        $seed=NfqwsStrategySynthesis::blank();
        $child=$seed;$child['http']=['method'=>'http_methodeol'];
        foreach([[$seed,'Основа · 3-22'],[$child,'Вариант обхода · 1']]as [$recipe,$name]){
            $raw=json_encode($recipe,JSON_THROW_ON_ERROR);$key=NfqwsStrategySynthesis::key($recipe);
            $profile=['name'=>$name,'sample_type'=>'repeated','source'=>'synthesis','id'=>'saved-'.str_repeat('f',16),
                'components'=>$recipe,'recipe'=>'s-'.substr($key,0,16),'runs'=>[$sample,$sample],'config_sha256'=>hash('sha256',$raw)];
            $reference=$store->createMeasuredResult(['job_id'=>$prior,'kind'=>'measurement','round'=>1,
                'profile'=>$profile,'native_config_base64'=>base64_encode($raw),'binding'=>[]]);
            $job['measured_results'][]=['id'=>$reference['id'],'reference'=>$reference,'name'=>$name,
                'round'=>1,'sample_type'=>'repeated','document'=>null];
        }
        $store->write($job);
        $runtime=new class($store){
            use NfqwsStrategySynthesisRuntime;
            public function __construct(private $store){}
            public function history(array $selection,array $job,array $seed):array|string{
                try{
                    $source=$this->synthesisRefinementSource($selection,$job);
                    if($source->root!==$this->store->root.'/job-'.$selection['seed_job'])throw new RuntimeException('wrong_archive');
                    return $this->synthesisRefinementHistory($job,1,$seed);
                }catch(RuntimeException $e){return $e->getMessage();}
            }
        };
        $out=$runtime->history($selection,$job,$seed);
        $withPost=$job;$withPost['matrix']['control_retests']=1;
        $baseline=$store->measuredResult($job['measured_results'][0]['reference'],$prior);
        $postRef=$store->createMeasuredResult(array_diff_key($baseline,['id'=>true]));
        $withPost['measured_results'][]=array_replace($job['measured_results'][0],['id'=>$postRef['id'],'reference'=>$postRef]);
        $afterPost=$runtime->history($selection,$withPost,$seed);
        $wrongCount=$job;$wrongCount['matrix']['tested']=2;
        $changed=$job;$changed['measured_results'][1]['reference']['sha256']=str_repeat('e',64);
        $unrestored=$job;$unrestored['restored']=false;
        echo json_encode(['history'=>$out,'after_post'=>$afterPost,'expected'=>['tested'=>[$old,NfqwsStrategySynthesis::key($child)],
          'controls'=>[['job'=>$prior,'reference'=>$job['measured_results'][0]['reference']]]],
          'bad'=>[$runtime->history($selection,$wrongCount,$seed),$runtime->history($selection,$changed,$seed),
                  $runtime->history($selection,$unrestored,$seed)]]);""")
        self.assertEqual(result['history'], result['expected'])
        self.assertEqual(result['after_post'], result['expected'])
        self.assertEqual(result['bad'], ['source_changed'] * 3)

    def test_inconclusive_replay_keeps_candidate_and_withholds_conflicting_controls(self):
        result = test_strategy_picker.PickerTests().php(r"""require $argv[1].'/strategy-picker-runtime.php';
        $store=new NfqwsStrategyPickerState($argv[2].'/picker',(int)$argv[3],$argv[2]);
        $job=['id'=>str_repeat('a',32),'state'=>'completed','restored'=>true,'search'=>'synthesis',
            'library_namespace'=>'job-v1','goal'=>'all','matrix'=>['tested'=>1,'control_retests'=>1],'measured_results'=>[]];
        $seed=NfqwsStrategySynthesis::blank();$child=$seed;$child['http']=['method'=>'http_hostcase'];
        $baseline=['targets'=>str_repeat('a',64),'context_sha256'=>str_repeat('b',64),'domains'=>[
            'www.instagram.com'=>['http'=>false,'tls12'=>true,'tls13'=>true,'quic'=>true],
            'youtube.com'=>['http'=>true,'tls12'=>true,'tls13'=>true,'quic'=>false]],'metrics'=>['tcp'=>['ok'=>1,'total'=>1]]];
        $candidate=$baseline;$candidate['domains']['www.instagram.com']['http']=true;
        $after=$baseline;$after['domains']['youtube.com']['quic']=true;
        $key=NfqwsStrategySynthesis::key($child);
        $job['seed_binding']=[['history'=>['tested'=>[$key],'controls'=>[],'priority'=>['key'=>$key]]]];
        $store->write($job);
        $save=function(array $recipe,array $run,string $name,string $reason)use($store,&$job):array{
            $raw=json_encode($recipe,JSON_THROW_ON_ERROR);$sha=hash('sha256',$raw);
            $profile=['name'=>$name,'sample_type'=>'repeated','source'=>'synthesis','id'=>'saved-'.str_repeat('c',16),
                'components'=>$recipe,'recipe'=>'s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16),
                'runs'=>[$run,$run],'config_sha256'=>$sha];
            $reference=$store->createMeasuredResult(['job_id'=>$job['id'],'kind'=>'measurement','round'=>1,
                'profile'=>$profile,'native_config_base64'=>base64_encode($raw),'binding'=>[]]);
            $doc=$store->createMeasuredResult(['job_id'=>$job['id'],'kind'=>'profile','round'=>1,
                'measurement'=>$reference,'config_sha256'=>$sha]);
            return ['id'=>$reference['id'],'reference'=>$reference,'name'=>$name,'round'=>1,'sample_type'=>'repeated',
                'document'=>$doc,'rank'=>['eligible'=>false,'reason'=>$reason,'gain'=>0]];
        };
        $one=$save($seed,$baseline,'Основа · 1-25','baseline');
        $variant=$save($child,$candidate,'Вариант обхода · 1','incomparable_result');
        $contradiction=$save($seed,$after,'Основа · 1-25','baseline');
        $matching=$save($seed,$baseline,'Основа · 1-25','baseline');
        $runtime=new class($store){use NfqwsStrategySynthesisRuntime;
            public function __construct(private $store){}
            public function review(array $job,array $seed):array{
                $history=$this->synthesisRefinementHistory($job,1,$seed);
                $control=$this->synthesisMeasuredSelection($job['id'],$job['measured_results'][0]['id'],$job);
                $retained=method_exists($this,'synthesisRefinementHistoricalControl')?
                    $this->synthesisRefinementHistoricalControl($control,$this->store)!==null:true;
                return ['history'=>$history,'retained'=>$retained];
            }
            // The real measurement journal and its hashes are used. The fixture's
            // profile library is a stand-in for already checked immutable kit bytes.
            private function synthesisRefinementBinding(array $selected,NfqwsDeviceProfilesLibrary $library):array{
                return ['reference'=>$selected['item']['reference'],'document'=>$selected['item']['document']];
            }
        };
        $job['measured_results']=[$one,$variant,$contradiction];$store->write($job);
        $changed=$runtime->review($job,$seed);
        $job['measured_results']=[$one,$variant,$matching];$store->write($job);
        $stable=$runtime->review($job,$seed);
        echo json_encode(['changed'=>$changed,'stable'=>$stable,'key'=>$key,
            'old_control'=>['job'=>$job['id'],'reference'=>$one['reference']],
            'candidate_ref'=>$variant['reference']],JSON_THROW_ON_ERROR);""")
        changed, stable = result['changed'], result['stable']
        self.assertEqual(changed['history']['controls'], [])
        self.assertFalse(changed['retained'])
        self.assertEqual(changed['history']['tested'], [result['key']])
        self.assertEqual(changed['history']['priority']['key'], result['key'])
        self.assertEqual(changed['history']['priority']['reference'], result['candidate_ref'])
        self.assertEqual(stable['history']['controls'], [result['old_control']])
        self.assertTrue(stable['retained'])
        self.assertNotIn('priority', stable['history'])

    def test_archived_automatic_replay_rechecks_every_measured_sni_name(self):
        result = test_strategy_picker.PickerTests().php(r"""require $argv[1].'/strategy-synthesis-runtime.php';
        $runtime=new class{use NfqwsStrategySynthesisRuntime;
            public function allow(array $recipe,array $fresh):bool{
                $this->synthesisSniControl=$fresh;
                return !method_exists($this,'synthesisRefinementReplaySni')||$this->synthesisRefinementReplaySni($recipe);
            }
        };
        $ordinary=NfqwsStrategySynthesis::blank();
        $ordinary['tls']=['method'=>'fake','tls_mod'=>'google'];$recipe=$ordinary;
        $recipe['tls']=['method'=>'fake','tls_sni'=>'old.example'];
        $recipe['overrides']=[['protocol'=>'tls','domains'=>['www.youtube.com'],
            'component'=>['method'=>'fake','tls_sni'=>'another.example']]];
        echo json_encode([$runtime->allow($ordinary,[]),$runtime->allow($recipe,[]),
            $runtime->allow($recipe,['old.example']),$runtime->allow($recipe,['another.example','old.example'])]);""")
        self.assertEqual(result, [True, False, False, True])

    def test_fresh_control_disagreement_is_reported_and_blocks_candidate(self):
        result = test_strategy_picker.PickerTests().php(r"""require $argv[1].'/strategy-picker-runtime.php';
        $root=$argv[2].'/config';mkdir($root);mkdir($root.'/lists');mkdir($root.'/strategy-picker');
        foreach(['synthesis-user.list'=>"www.instagram.com\nyoutube.com\n",'synthesis-auto.list'=>'',
            'synthesis-exclude.list'=>"t.me\n"]as $file=>$bytes)file_put_contents($root.'/lists/'.$file,$bytes);
        $original="NFQWS_ARGS=\"--filter-tcp=80\"\n".
            "NFQWS_EXTRA_ARGS=\"--hostlist=/opt/etc/nfqws2/lists/synthesis-user.list --hostlist-auto=/opt/etc/nfqws2/lists/synthesis-auto.list --hostlist-exclude=/opt/etc/nfqws2/lists/synthesis-exclude.list\"\n";
        file_put_contents($root.'/nfqws2.conf',$original);
        $uid=(int)$argv[3];$s=new NfqwsStrategyPickerState($argv[2].'/picker',$uid,$root);
        $seedId=str_repeat('a',32);$old=['id'=>$seedId,'restored'=>true,'state'=>'completed','search'=>'synthesis','library_namespace'=>'job-v1'];
        $archive=new NfqwsStrategyPickerState($s->root.'/job-'.$seedId,$uid,$root);
        $s->write(['id'=>str_repeat('b',32)]);$archive->write($old);
        $lib=$s->profileLibrary($old);$seed=$lib->entry($lib->capture('Fixture seed')['id']);
        $recipe=NfqwsStrategySynthesis::blank();$base=['targets'=>str_repeat('a',64),'context_sha256'=>str_repeat('b',64),'domains'=>[
            'www.instagram.com'=>['http'=>false,'tls12'=>true,'tls13'=>true,'quic'=>true],
            'youtube.com'=>['http'=>true,'tls12'=>true,'tls13'=>true,'quic'=>true]],'metrics'=>['tcp'=>['ok'=>1,'total'=>1]]];
        $raw=NfqwsStrategyPickerConfig::candidate($original,NfqwsStrategySynthesis::bind($recipe,$seed['config']));
        $profile=['id'=>$seed['id'],'name'=>'Fixture seed','source'=>'synthesis','sample_type'=>'exploratory',
            'components'=>$recipe,'recipe'=>'s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16),'runs'=>[$base],
            'config_sha256'=>hash('sha256',$raw)];
        $ref=$archive->createMeasuredResult(['job_id'=>$seedId,'kind'=>'measurement','round'=>1,'profile'=>$profile,
            'native_config_base64'=>base64_encode($raw),'binding'=>[]]);
        $wire=['type'=>'nfqws2_strategy','schema_version'=>2,'versions'=>['core'=>'1.3.2-asus6+b127','web'=>'0.1.4'],
            'purpose'=>'Local fixture','operator'=>'Example ISP','comment'=>'','mode'=>'blocks',
            'shared'=>['NFQWS_BASE_ARGS'=>'--debug=0'],'blocks'=>[['key'=>'NFQWS_ARGS','value'=>'--filter-tcp=80']],'dependencies'=>[]];
        $doc=$archive->createMeasuredDocument(['job_id'=>$seedId,'round'=>1,'measurement'=>$ref,
            'config_sha256'=>$profile['config_sha256']],json_encode($wire,JSON_THROW_ON_ERROR));
        $old['measured_results']=[['id'=>$ref['id'],'reference'=>$ref,'document'=>$doc,'name'=>$profile['name'],
            'round'=>1,'sample_type'=>'exploratory']];$archive->write($old);
        $h=new class($s,$original,$base){use NfqwsStrategySynthesisRuntime;
            private int $controls=0;
            public function __construct(private $store,private string $original,private array $sample){}
            public function run(array $seed,array $ref,array $doc,string $seedId):array{
                $this->store->write(['id'=>str_repeat('b',32),'seed_job'=>$seedId,'seed_results'=>[$ref['id']],
                    'seed_labels'=>['1-25'],'library_namespace'=>'job-v1','profiles'=>[],'goal'=>'all',
                    'budget'=>['small'=>true,'max_repeats'=>4],
                    'seed_binding'=>[['reference'=>$ref,'document'=>$doc,'entry_sha256'=>hash('sha256',json_encode($seed,JSON_THROW_ON_ERROR)),
                        'config_sha256'=>hash('sha256',NfqwsStrategyPickerConfig::candidate($this->original,
                            NfqwsStrategySynthesis::bind(NfqwsStrategySynthesis::blank(),$seed['config'])))]]]);
                $this->synthesisRefinementRound(1);return $this->store->read();
            }
            private function checkpoint():void{}private function restore():void{}
            private function synthesisTime(int $trials=1):bool{return true;}
            private function library():NfqwsDeviceProfilesLibrary{return $this->store->profileLibrary($this->store->read());}
            private function candidate(array $entry):string{return NfqwsStrategyPickerConfig::candidate($this->original,$entry['config']);}
            private function phase(string $p,array $extra=[]):void{$this->store->write(array_replace($this->store->read(),$extra,['phase'=>$p]));}
            private function synthesisTrial(array $entry,string $name,?array $recipe,int $repeats,bool $warm=false,
                ?callable $onNative=null,?callable $beforeNative=null,bool $sniControl=false,array $sniTargets=[]):array{
                // The local score double reproduces a gain with loss followed by A2 disagreement.
                $sample=$this->sample;
                if($recipe===NfqwsStrategySynthesis::blank()){
                    if(++$this->controls===2)$sample['domains']['youtube.com']['tls13']=false;
                }else{
                    $sample['domains']['www.instagram.com']['http']=true;
                    $sample['domains']['youtube.com']['quic']=false;
                }
                return ['id'=>$entry['id'],'name'=>$name,'recipe'=>'s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16),
                    'components'=>$recipe,'runs'=>[$sample,$sample],
                    'config_sha256'=>hash('sha256',json_encode($recipe,JSON_THROW_ON_ERROR))];
            }
        };
        $done=$h->run($seed,$ref,$doc,$seedId);
        echo json_encode(['comparison'=>$done['generation']['seed_comparison']??null,
            'rank'=>$done['generation']['versus_seed'],'control_retests'=>$done['matrix']['control_retests']],JSON_THROW_ON_ERROR);""")
        self.assertEqual(result, {'comparison': {'prior_controls': 0, 'control_changed': True},
                                  'rank': {'eligible': False, 'reason': 'incomparable_result', 'gain': 0},
                                  'control_retests': 1})
