<?php
require __DIR__.'/picker-finalist-seed.php';

/** Use the actual ordinary series/round controller with fixture measurements.
 * One skipped attempt is included in the first round's completed count. */
$store=new FixtureJournal();
$store->write(['id'=>str_repeat('e',32),'goal'=>GOAL,'rounds'=>2,'profiles'=>[],'skipped'=>[],
    'budget'=>['max_repeats'=>4],'deadline'=>null,'progress'=>0]);
$worker=new class($store,$partial,$partialWeak){
    use NfqwsStrategySynthesisRuntime;
    public array $phases=[];
    private object $config;
    public function __construct(private FixtureJournal $store,private array $partial,private array $weaker){
        $this->config=new class{public function restore():void{}};
    }
    public function run():void{$this->synthesisWork();}
    private function checkpoint():void{}
    private function assertOriginal():void{}
    private function preflight():void{}
    private function synthesisTime(int $trials=1):bool{return true;}
    private function synthesisHistoryRecipes(string $goal,?array $selection=null):array{return [];}
    private function synthesisSniSupported():bool{return false;}
    private function restore():void{$this->phase('restoring',['restored'=>true]);}
    private function service(string $action):void{}
    private function stopOwnedProbe():void{}
    private function skip(string $id,Throwable $e):void{
        $job=$this->store->read();$job['skipped'][]=['id'=>$id];$this->store->write($job);
    }
    private function phase(string $phase,array $update=[]):void{
        $job=array_replace($this->store->read(),$update,['phase'=>$phase]);$this->store->write($job);
        $matrix=$job['matrix']??[];$series=$job['series'];
        $this->phases[]=['round'=>$series['current'],'completed'=>$series['completed'],'phase'=>$phase,
            'progress'=>$job['progress'],'tested'=>$matrix['tested']??0,'max_trials'=>$matrix['max_trials']??0,
            'retested'=>$matrix['best_retested']??0,'finalists'=>($matrix['finalists_tested']??0)+($matrix['finalists_reused']??0)];
    }
    private function library(){return new class{
        public function capture($name){return ['id'=>'original','name'=>$name];}
        public function entry($id){return ['id'=>$id,'config'=>[]];}
        public function stock($template,$packaged){return $this->entry('stock');}
        public function synthesis($scope){return ['id'=>'kit'];}
    };}
    private function synthesisTrial(array $entry,string $name,?array $recipe,int $repeats,bool $warm=false,
        ?callable $onNative=null,?callable $beforeNative=null):array{
        if($this->store->read()['series']['current']===1&&$name==='Вариант обхода · 8')throw new RuntimeException('fixture_skip');
        $run=$recipe===null||$recipe===NfqwsStrategySynthesis::blank()?measurement(0,0,0,0,0):$this->partial;
        if(str_starts_with($name,'Собранная стратегия')&&($recipe['http']['method']??'pass')==='pass')$run=$this->weaker;
        return ['id'=>$entry['id'],'name'=>$name,'source'=>$recipe===null?'current':'synthesis',
            'recipe'=>$recipe===null?null:'s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16),
            'components'=>$recipe,'runs'=>array_fill(0,$repeats,$run),'sample_type'=>$repeats===2?'repeated':'exploratory'];
    }
};
$worker->run();$job=$store->read();
check($job['state']==='completed'&&$job['progress']===100&&$job['series']['completed']===2,'series finishes at 100');
check(count($store->round(1)->read()['skipped'])===1,'skipped trial fixture');
$overall=0;$second14=false;
foreach($worker->phases as $row){
    $current=$row['phase']==='complete'?100:min(99,(int)floor(100*($row['completed']+$row['progress']/100)/2));
    check($current>=$overall,'overall series percentage does not jump backwards');$overall=$current;
    if($row['phase']==='discovering'&&$row['max_trials']===24){
        check($row['progress']===10+intdiv(60*$row['tested'],24),'discovery progress follows completed attempts');
        if($row['round']===2&&$row['tested']===14){check($current===72,'14 of 24 during cycle two');$second14=true;}
    }
    if($row['phase']==='assembling'&&$row['finalists']===0)check($row['progress']>=70&&$row['progress']<=85,'retest progress band');
    if($row['phase']==='assembling'&&$row['finalists']>0)check($row['progress']>85&&$row['progress']<=95,'final progress band');
    if($row['phase']==='restoring')check($row['progress']===95,'reserve restoration progress');
}
check($second14,'actual second-cycle discovery reached 14 of 24');
foreach([1,2]as $round){
    $archive=$store->round($round)->read();$tested=$archive['matrix']['tested'];
    check($tested===24&&$archive['progress']===95,'completed round records 24 attempts and restore band');
    check($archive['matrix']['best_retested']>0,'paired trials present');
    check($archive['matrix']['finalists_tested']+$archive['matrix']['finalists_reused']>0,'final trials present');
}

// Custom/refinement and standalone recording keep their legacy profile
// counting behavior via the unchanged default at their call sites.
$legacy=new FixtureJournal();$legacy->write(['profiles'=>[],'progress'=>0]);
$record=new class($legacy){
    use NfqwsStrategySynthesisRuntime;
    public function __construct(private FixtureJournal $store){}
    public function add(int $i):void{$this->synthesisRecord(['id'=>'fixture-'.$i],['eligible'=>false,'reason'=>'baseline','gain'=>0]);}
};
$record->add(1);check($legacy->read()['progress']===10,'legacy first profile');
for($i=2;$i<=20;$i++)$record->add($i);
check($legacy->read()['progress']===90,'legacy progress cap');
echo "progress: two 24-attempt rounds, completed skips, 72% at cycle 2 trial 14, phase bands, legacy recording PASS\n";
