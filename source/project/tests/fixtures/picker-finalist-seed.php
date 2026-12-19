<?php
require __DIR__.'/picker-service-coverage.php';

/** Execute the real synthesisRound final selection with disposable journal
 * and Detector doubles. AUTO changes at each final trial, as on a router. */
function verifyFinalistSeed(array $first,array $second,int $expected,bool $oversizedFirst=false):void
{
    $store=new FixtureJournal();
    $store->write(['id'=>str_repeat('c',32),'goal'=>GOAL,'profiles'=>[],'skipped'=>[],
        'budget'=>['small'=>true,'max_repeats'=>4],'deadline'=>null]);
    $carried=recipe('tls',['method'=>'fake','repeats'=>4,'fooling'=>'seq']);
    $worker=new class($store,$first,$second,$oversizedFirst){
        use NfqwsStrategySynthesisRuntime;
        public array $finalists=[];
        public array $snapshots=[];
        private int $latestFinal=0;
        public function __construct(private FixtureJournal $store,private array $first,private array $second,private bool $oversizedFirst){}
        public function run(array $carried):?array{return $this->synthesisRound($carried);}
        private function checkpoint():void{}
        private function synthesisTime(int $trials=1):bool{return true;}
        private function synthesisHistoryRecipes(string $goal,?array $selection=null):array{return [];}
        private function synthesisSniSupported():bool{return false;}
        private function restore():void{$this->phase('restoring',['restored'=>true]);}
        private function phase(string $phase,array $update=[]):void{
            $this->store->write(array_replace($this->store->read(),$update,['phase'=>$phase]));
        }
        private function synthesisFinalistSeed(array $entry,array $job):array{
            $this->snapshots[]=$this->latestFinal;
            if($this->latestFinal===1&&$this->oversizedFirst)throw new RuntimeException('output_limit');
            $raw='learned-'.$this->latestFinal.".example\n";
            return ['lists/synthesis-auto.list'=>['sha256'=>hash('sha256',$raw),'data'=>base64_encode($raw)]];
        }
        private function library(){return new class{
            public function capture($name){return ['id'=>'original','name'=>$name];}
            public function entry($id){return ['id'=>$id,'config'=>[]];}
            public function stock($template,$packaged){return $this->entry('stock');}
            public function synthesis($scope){return ['id'=>'kit'];}
        };}
        private function synthesisTrial(array $entry,string $name,?array $recipe,int $repeats,bool $warm=false,
            ?callable $onNative=null,?callable $beforeNative=null):array{
            if(str_starts_with($name,'Собранная стратегия')){
                $this->finalists[]=$recipe;$this->latestFinal=count($this->finalists);
                $runs=$this->latestFinal===1?$this->first:$this->second;
            }else{
                $run=$recipe===null||$recipe===NfqwsStrategySynthesis::blank()?measurement(0,0,0,0,0):$this->second[0];
                $runs=array_fill(0,$repeats,$run);
            }
            return ['id'=>$entry['id'],'name'=>$name,'source'=>$recipe===null?'current':'synthesis',
                'recipe'=>$recipe===null?null:'s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16),
                'components'=>$recipe,'runs'=>$runs,'sample_type'=>$repeats===2?'repeated':'exploratory'];
        }
    };
    $worker->run($carried);$job=$store->read();
    check(count($worker->finalists)===2&&$worker->finalists[0]===$carried,'full two finalist slots');
    $chosen=$worker->finalists[$expected-1];$key='kit:s-'.substr(NfqwsStrategySynthesis::key($chosen),0,16);
    check($job['winner']===$key&&$job['generated']===$key&&$job['generation']['availability']['eligible']===true&&$job['restored']===true,'full target policy remains verified');
    check($worker->snapshots===($expected===1?[1]:[1,2]),'capture winners before later final starts');
    foreach(['winner','generated']as $kind){
        $seed=$store->read($kind.'-auto.json');
        $keys=array_keys($seed);sort($keys);
        $expectedKeys=['id',$kind,'files'];sort($expectedKeys);
        check($keys===$expectedKeys&&$seed[$kind]===$key,'no new journal fields');
        check(base64_decode($seed['files']['lists/synthesis-auto.list']['data'],true)==='learned-'.$expected.".example\n",'correct winning AUTO');
    }
}

verifyFinalistSeed([$strong,$strong],[$weak,$weak],1);
verifyFinalistSeed([$weak,$weak],[$strong,$strong],2);
verifyFinalistSeed([$weak,$weak],[$strong,$strong],2,true);
echo "AUTO fix: full earlier/later finalist selection records its own stopped seed PASS\n";
