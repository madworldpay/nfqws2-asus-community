<?php
require_once $argv[1].'/strategy-synthesis-runtime.php';

const GOAL=NfqwsStrategyPickerGoals::MAIN_SERVICES;

function check(bool $ok,string $label):void
{
    if(!$ok)throw new RuntimeException($label);
}

/** Use the actual Detector normalizer, with a fixed set of synthetic targets. */
function measurement(int $tls12,int $tls13,int $http,int $tcp,int $quic,bool $partial=false):array
{
    $hosts=array_merge(...array_values(NfqwsStrategyPickerGoals::DOMAINS));
    for($i=0;$i<26;$i++)$hosts[]='secondary'.$i.'.example.com';
    $domainRows=[];$counts=['tls12'=>0,'tls13'=>0];
    foreach($hosts as $i=>$host){
        $row=['domain'=>$host,'http'=>$i<$http?'ok':'failed','quic'=>$i>=23?'unsupported':($i<$quic?'ok':'failed')];
        foreach(['tls12'=>$tls12,'tls13'=>$tls13]as $version=>$maximum){
            $ok=(!$partial||!in_array($host,NfqwsStrategyPickerGoals::DOMAINS['instagram'],true))&&$counts[$version]<$maximum;
            $row[$version]=$ok?'ok':'failed';if($ok)$counts[$version]++;
        }
        $domainRows[]=$row;
    }
    $tcpRows=[];for($i=0;$i<110;$i++)$tcpRows[]=['id'=>'tcp-'.$i,'status'=>$i<$tcp?'ok':'failed'];
    return NfqwsStrategyPickerScore::measure(['state'=>'completed','coverage'=>['domains'=>count($domainRows),'tcp'=>count($tcpRows)],
        'groups'=>[['group'=>2,'document'=>['results'=>['domain_inspection'=>$domainRows]]],
            ['group'=>3,'document'=>['results'=>['tcp16'=>$tcpRows]]]]]);
}

function recipe(string $protocol,array $component):array
{
    $recipe=NfqwsStrategySynthesis::blank();$recipe[$protocol]=$component;return $recipe;
}

function choice(array $recipe,array $runs,array $ranks=[]):?array
{
    return NfqwsStrategySynthesis::serviceTiePriority($runs,count($runs),NfqwsStrategySynthesis::cost($recipe),$ranks);
}

function compare(?array $a,?array $b):int
{
    return NfqwsStrategySynthesis::compareServiceTiePriority($a,$b);
}

function rank(string $reason):array
{
    return ['eligible'=>$reason==='improved','reason'=>$reason,'gain'=>$reason==='improved'?1:0];
}

$cheap=recipe('http',['method'=>'http_hostcase']);
$dear=recipe('tls',['method'=>'multidisorder','pos'=>'1,midsld']);
$equal=recipe('tls',['method'=>'multidisorder','pos'=>'host+1']);
$strong=measurement(37,37,37,88,21);
$weak=measurement(37,36,36,85,21);
$regression=measurement(37,37,36,85,21);
$flaky=measurement(34,35,37,90,23);
$partial=measurement(35,35,37,100,23,true);
$pair=static fn(array $run)=>[$run,$run];
$rows=static fn(array $a,array $b)=>[['recipe'=>$cheap,'runs'=>$a],['recipe'=>$dear,'runs'=>$b]];
$expected=['eligible'=>true,'reason'=>'services_available','gain'=>3,'services'=>['youtube','discord','instagram']];

check(NfqwsStrategySynthesis::serviceAvailability($pair($weak),GOAL)===$expected,'absolute rank shape');
check(NfqwsStrategySynthesis::serviceAvailability($pair($regression),GOAL)===$expected,'secondary regression must remain eligible');
check(NfqwsStrategySynthesis::improvementCompare($pair($strong),$pair($regression),GOAL)['reason']==='protocol_regression','regression fixture');
check(NfqwsStrategySynthesis::bestAvailableRecipe($rows([$weak],[$strong]),GOAL,1)===$dear,'discovery wider coverage');
check(NfqwsStrategySynthesis::bestAvailableRecipe($rows($pair($weak),$pair($strong)),GOAL,2)===$dear,'paired wider coverage');
check(NfqwsStrategySynthesis::bestAvailableRecipe($rows($pair($weak),[$strong,$flaky]),GOAL,2)===$cheap,'worst repeat rather than one lucky sample');
check(NfqwsStrategySynthesis::bestAvailableRecipe($rows($pair($weak),$pair($weak)),GOAL,2)===$cheap,'equal coverage lower cost');
check(NfqwsStrategySynthesis::bestAvailableRecipe($rows($pair($weak),$pair($partial)),GOAL,2)===$cheap,'primary service count remains first');

$stable=['versus_current'=>rank('no_improvement'),'versus_stock'=>rank('improved'),'from_zero'=>rank('goal_no_improvement')];
$adverse=['versus_current'=>rank('protocol_regression'),'versus_stock'=>rank('tls_regression'),'from_zero'=>rank('tls_regression')];
check(compare(choice($dear,$pair($strong),$adverse),choice($cheap,$pair($weak),$stable))>0,'coverage before relative reason');
check(compare(choice($cheap,$pair($weak),$adverse),choice($dear,$pair($weak),$stable))>0,'equal coverage preserves lower cost');
check(compare(choice($dear,$pair($weak),$stable),choice($equal,$pair($weak),$adverse))>0,'equal coverage and cost prefer measured non-regression');
foreach(['versus_current','versus_stock','from_zero']as $control){
    check(compare(choice($dear,$pair($weak),[$control=>$stable[$control]]),choice($equal,$pair($weak),[$control=>$adverse[$control]]))>0,
        'relative reason '.$control);
}

$otherTarget=$strong;$otherTarget['targets']=str_repeat('a',64);
$otherContext=$strong;$otherContext['context_sha256']=str_repeat('b',64);
$differentTotal=$strong;$differentTotal['metrics']['tcp']['total']++;
$missing=$strong;unset($missing['metrics']['tcp']);
$old=$strong;unset($old['context_sha256']);
foreach([$otherTarget,$otherContext,$differentTotal,$missing,$old]as $incomparable){
    check(compare(choice($dear,$pair($incomparable)),choice($cheap,$pair($weak)))===0,'incomparable coverage');
}
check(choice($dear,[$strong,$otherTarget])===null,'repeat target changed');
check(choice($dear,[$strong,$otherContext])===null,'repeat context changed');
check(choice($dear,[$strong,$differentTotal])===null,'repeat denominator changed');
check(compare(choice($dear,[$strong]),choice($cheap,$pair($weak)))===0,'different repeat counts');
check(NfqwsStrategySynthesis::bestAvailableRecipe($rows($pair($weak),$pair($otherContext)),GOAL,2)===$cheap,'incomparable nominations use former cost tie');

/** In-memory journal doubles implement only operations invoked by the actual
 * runtime. The real ranking and series selection are used, with no device I/O. */
final class FixtureJournal
{
    private array $state=[];
    private array $rounds=[];
    public function read(string $name='state.json'):?array{return $this->state[$name]??null;}
    public function write(array $state,string $name='state.json'):void{$this->state[$name]=$state;}
    public function round(int $number):self{return $this->rounds[$number]??=new self();}
}

function verifySeries(array $specs,int $expected):void
{
    $store=new FixtureJournal();
    $store->write(['id'=>str_repeat('a',32),'goal'=>GOAL,'rounds'=>2,'profiles'=>[],'skipped'=>[]]);
    $worker=new class($store,$specs){
        use NfqwsStrategySynthesisRuntime;
        public function __construct(private FixtureJournal $store,private array $specs){}
        public function run():void{$this->synthesisWork();}
        private function checkpoint():void{}
        private function assertOriginal():void{}
        private function preflight():void{}
        private function phase(string $phase,array $update=[]):void{
            $this->store->write(array_replace($this->store->read(),$update,['phase'=>$phase]));
        }
        private function synthesisRound(?array $previousWinner=null):?array{
            $number=$this->store->read()['series']['current'];
            [$recipe,$runs,$ranks]=$this->specs[$number-1];
            $availability=NfqwsStrategySynthesis::serviceAvailability($runs,GOAL);
            $recipeId='s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16);
            $winner=$availability['eligible']?'fixture-'.$number.':'.$recipeId:null;
            $profile=['id'=>'fixture-'.$number,'recipe'=>$recipeId,'source'=>'synthesis','components'=>$recipe,
                'sample_type'=>'repeated','rank'=>$availability,'runs'=>$runs];
            $this->phase('restoring',['restored'=>true,'profiles'=>[$profile],'winner'=>$winner,'generated'=>$winner,
                'generation'=>['availability'=>$availability,'verified'=>$availability['eligible']]+$ranks,
                'matrix'=>['policy_version'=>'from-scratch-service-availability-v1','tested'=>24]]);
            if($winner!==null){
                $this->store->write(['round'=>$number],'winner-auto.json');
                $this->store->write(['round'=>$number],'generated-auto.json');
            }
            return choice($recipe,$runs,$ranks);
        }
    };
    $worker->run();$job=$store->read();
    check($job['state']==='completed'&&$job['series']['completed']===2,'series completes');
    check($job['series']['selected']===$expected,'series chooses expected round '.$expected);
    check($job['profiles'][0]['id']==='fixture-'.$expected,'selected archive is restored');
    check($store->round(1)->read()['profiles'][0]['id']==='fixture-1'&&$store->round(2)->read()['profiles'][0]['id']==='fixture-2','both archives remain independent');
    if($job['winner']!==null)check($store->read('winner-auto.json')['round']===$expected,'selected round seed remains bound');
    check(!isset($job['generation']['tie']),'no additional generation fields');
}

verifySeries([[$cheap,$pair($weak),$stable],[$dear,$pair($strong),$adverse]],2);
verifySeries([[$dear,$pair($strong),$adverse],[$cheap,$pair($weak),$stable]],1);
verifySeries([[$dear,$pair($weak),$stable],[$cheap,$pair($weak),$adverse]],2);
verifySeries([[$dear,$pair($weak),$adverse],[$equal,$pair($weak),$stable]],2);
verifySeries([[$cheap,$pair($weak),$adverse],[$dear,$pair($otherTarget),$stable]],1);
verifySeries([[$cheap,$pair($weak),$adverse],[$dear,$pair($partial),$stable]],1);
$partialWeak=measurement(34,34,32,89,20,true);
verifySeries([[$cheap,$pair($partialWeak),$stable],[$dear,$pair($partial),$adverse]],2);

function verifyFinalists(array $carriedRuns,array $newRuns,bool $expectCarried):void
{
    $store=new FixtureJournal();
    $store->write(['id'=>str_repeat('c',32),'goal'=>GOAL,'profiles'=>[],'skipped'=>[],
        'budget'=>['small'=>true,'max_repeats'=>4],'deadline'=>null]);
    $carried=recipe('tls',['method'=>'fake','repeats'=>4,'fooling'=>'seq']);
    $worker=new class($store,$carriedRuns,$newRuns){
        use NfqwsStrategySynthesisRuntime;
        public array $finalists=[];
        public function __construct(private FixtureJournal $store,private array $carriedRuns,private array $newRuns){}
        public function run(array $carried):?array{return $this->synthesisRound($carried);}
        private function checkpoint():void{}
        private function synthesisTime(int $trials=1):bool{return true;}
        private function synthesisHistoryRecipes(string $goal,?array $selection=null):array{return [];}
        private function synthesisSniSupported():bool{return false;}
        private function restore():void{$this->phase('restoring',['restored'=>true]);}
        private function phase(string $phase,array $update=[]):void{
            $this->store->write(array_replace($this->store->read(),$update,['phase'=>$phase]));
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
                $this->finalists[]=$recipe;$runs=count($this->finalists)===1?$this->carriedRuns:$this->newRuns;
            }else{
                $run=$recipe===null||$recipe===NfqwsStrategySynthesis::blank()?measurement(0,0,0,0,0):$this->newRuns[0];
                $runs=array_fill(0,$repeats,$run);
            }
            return ['id'=>$entry['id'],'name'=>$name,'source'=>$recipe===null?'current':'synthesis',
                'recipe'=>$recipe===null?null:'s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16),
                'components'=>$recipe,'runs'=>$runs,'sample_type'=>$repeats===2?'repeated':'exploratory'];
        }
    };
    $preference=$worker->run($carried);$job=$store->read();
    check(count($worker->finalists)===2&&$worker->finalists[0]===$carried,'two actual finalist slots');
    $chosen=$worker->finalists[$expectCarried?0:1];
    check($job['synthesis_memory']['recipes'][0]===$chosen,'round retains the measured better finalist');
    check($job['winner']===null&&$job['generated']===null&&!$job['generation']['verified']&&
        $job['generation']['availability']['gain']===2&&$job['restored']===true,'partial rank is never promoted');
    $expected=choice($chosen,$expectCarried?$carriedRuns:$newRuns);
    check(array_slice($preference['priority'],0,6)===array_slice($expected['priority'],0,6),'series receives the actual chosen finalist coverage and cost');
}

verifyFinalists($pair($partialWeak),$pair($partial),false);
verifyFinalists($pair($partial),$pair($partialWeak),true);

echo "service tiebreak: absolute policy, repeat quality, cost, relative reasons, comparable targets, actual finals and two-round selection PASS\n";
