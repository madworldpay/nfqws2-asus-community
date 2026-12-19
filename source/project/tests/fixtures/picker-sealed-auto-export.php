<?php
require __DIR__.'/picker-auto-resources.php';

function verify(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}
function failure(callable $operation):?string
{
    try{$operation();return null;}catch(RuntimeException $e){return $e->getMessage();}
}

// Reopen real sealed artifacts for an older report with two finalists in
// the same cycle and a third measurement in another cycle.
$statePath=dirname($root).'/journal-fixture';
$state=new NfqwsStrategyPickerState($statePath,$owner);
$jobId=str_repeat('a',32);
$binding=['request_id'=>str_repeat('b',32),'original_sha256'=>str_repeat('c',64),'resources_sha256'=>str_repeat('d',64)];
$job=$binding+['id'=>$jobId,'series'=>['selected'=>2],'measured_results'=>[]];
$state->write($job);
$later=NfqwsStrategySynthesis::blank();$later['tls']=['method'=>'multidisorder','pos'=>'1,midsld'];
$laterEntry=array_replace($entry,['config'=>NfqwsStrategySynthesis::bind($later,$base),'synthesis_recipe'=>$later]);
$otherDocument=NfqwsStrategySynthesisExport::bundle($laterEntry,$root,$lateSeed,$owner);
$buildProfile=static function(array $recipe,array $selected):array{
    $raw=AsusImportConfig::replace('',$selected['config']);
    $profile=['id'=>'saved-fixture','name'=>'Собранная стратегия · повторная проверка','sample_type'=>'repeated',
        'recipe'=>'s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16),'source'=>'synthesis','components'=>$recipe,
        'variant'=>$selected['config'],'config_sha256'=>hash('sha256',$raw),'runs'=>[['fixture'=>1],['fixture'=>2]]];
    return [$profile,$raw];
};
[$chosen,$chosenRaw]=$buildProfile($earlier,$entry);
[$other,$otherRaw]=$buildProfile($later,$laterEntry);
$create=static function(int $round,array $profile,string $raw,array $document)use($state,$jobId,$binding):array{
    $ref=$state->createMeasuredResult(['job_id'=>$jobId,'kind'=>'measurement','round'=>$round,'profile'=>$profile,
        'native_config_base64'=>base64_encode($raw),'binding'=>$binding]);
    $docRef=$state->createMeasuredDocument(['job_id'=>$jobId,'measurement'=>$ref,'round'=>$round,
        'config_sha256'=>$profile['config_sha256']],$document['raw']);
    return ['id'=>$ref['id'],'reference'=>$ref,'document'=>$docRef,'round'=>$round,
        'name'=>$profile['name'],'sample_type'=>$profile['sample_type']];
};
$job['measured_results']=[
    $create(1,$chosen,$chosenRaw,$lateDocument),
    $create(2,$other,$otherRaw,$otherDocument),
    $create(2,$chosen,$chosenRaw,$firstDocument),
];
$selectedProfile=$chosen+['rank'=>['eligible'=>true,'reason'=>'services_available','gain'=>3],'previous_attempts'=>[]];
$job['profiles']=[$selectedProfile];$state->write($job);
$worker=new class($state){
    use NfqwsStrategySynthesisRuntime;
    public function __construct(private NfqwsStrategyPickerState $store){}
    public function saved(array $job,array $profile,array $entry,array $fallback):array{
        return $this->synthesisSavedAuto($job,$profile,$entry,$fallback);
    }
};

$oldSeed=$worker->saved($job,$selectedProfile,$entry,$lateSeed);
verify($oldSeed===$firstSeed,'recover selected sealed AUTO even with stale stored seed');
$modified=$job;$modified['measured_results'][2]['document']=null;$state->write($modified);
verify($worker->saved($modified,$selectedProfile,$entry,$lateSeed)===$lateSeed,'unsealed historical report keeps former seed');
$modified=$job;unset($modified['measured_results']);$state->write($modified);
verify($worker->saved($modified,$selectedProfile,$entry,$lateSeed)===$lateSeed,'pre-document historical report keeps former seed');
$modified=$job;$modified['measured_results'][2]['document']=$modified['measured_results'][1]['document'];$state->write($modified);
verify(failure(fn()=>$worker->saved($modified,$selectedProfile,$entry,$lateSeed))==='source_changed','refuse foreign sealed result');
$modified=$job;$modified['measured_results'][2]['document']['sha256']=str_repeat('1',64);$state->write($modified);
verify(failure(fn()=>$worker->saved($modified,$selectedProfile,$entry,$lateSeed))==='source_changed','refuse corrupted reference');
$state->write($job);

// Real exporter produces the selected bytes while the authentic later AUTO
// remains in place. The normal torrent modifier uses the same winning input.
$export=NfqwsStrategySynthesisExport::bundle($entry,$root,$oldSeed,$owner,currentAuto:$lateSeed);
verify($payload($export)===$learnedFirst,'ordinary export uses selected AUTO');
$addon=NfqwsStrategySynthesisExport::bundle($entry,$root,$oldSeed,$owner,true,currentAuto:$lateSeed);
verify($payload($addon)===$learnedFirst,'torrent export uses selected AUTO');
verify(str_contains(AsusImportDocument::read([$addon['raw']])['values']['NFQWS_ARGS'],'--comment=nfqws2-synthesis-trackers'),'torrent option retained');
verify(failure(fn()=>NfqwsStrategySynthesisExport::bundle($entry,$root,$oldSeed,$owner,currentAuto:$firstSeed))==='source_changed','changed current AUTO pin refused');
$badSeed=$oldSeed;$badSeed[$key]['data']=base64_encode('foreign bytes');
verify(failure(fn()=>NfqwsStrategySynthesisExport::bundle($entry,$root,$badSeed,$owner,currentAuto:$lateSeed))==='source_changed','invalid saved bytes refused');
verify(failure(fn()=>NfqwsStrategySynthesisExport::bundle($entry,$root,$oldSeed,$owner,measuredProfile:$chosen,currentAuto:$lateSeed))==='source_changed','sealed measurement export retains its strict source requirement');

// This is the same resource retention used by ordinary Apply. It writes the
// selected seed, with no modification to the trial kit or sealed cards.
$target=dirname($root).'/apply-fixture';mkdir($target);
foreach(['lists','lua','blobs']as $kind)mkdir($target.'/'.$kind);
$config=NfqwsStrategyPickerResources::retain($entry,$root,$target,$owner,$oldSeed);
verify(preg_match('~--hostlist-auto=(\S+)~',$config['NFQWS_EXTRA_ARGS'],$match)===1,'retained learning path');
verify(file_get_contents($match[1])===$learnedFirst,'ordinary retain uses selected AUTO');
verify(file_get_contents($auto)===$learnedSecond,'later trial source remains untouched');
verify($payload(['raw'=>$state->measuredDocument($job['measured_results'][2]['document'],$jobId)])===$learnedFirst,
    'selected individual sealed document remains exact');
verify($payload(['raw'=>$state->measuredDocument($job['measured_results'][1]['document'],$jobId)])===$learnedSecond,
    'other individual sealed document remains exact');
echo "AUTO fix: old sealed recovery, legacy fallback, pin rejection, ordinary/torrent export, retain, independent cards PASS\n";
