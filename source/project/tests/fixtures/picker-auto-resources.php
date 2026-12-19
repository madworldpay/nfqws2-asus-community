<?php
umask(0077);
require_once $argv[1].'/strategy-picker-runtime.php';

// Reproduce the winning earlier finalist and later same-kit trial using real
// snapshots and documents. All resources are disposable local fixtures.
$root=$argv[2];$owner=getmyuid();
foreach(['lists','lua','blobs']as $kind)mkdir($root.'/'.$kind);
$files=['lua/zapret-lib.lua'=>'fixture lib','lua/zapret-antidpi.lua'=>'fixture antidpi',
    'lists/synthesis-user.list'=>"youtube.com\n",'lists/synthesis-auto.list'=>'','lists/synthesis-exclude.list'=>"t.me\n"];
$hashes=[];
foreach($files as $name=>$raw){
    file_put_contents($root.'/'.$name,$raw);chmod($root.'/'.$name,0644);$hashes[$name]=hash('sha256',$raw);
}
$base=NfqwsStrategySynthesis::compile(NfqwsStrategySynthesis::blank())+[
    'NFQWS_BASE_ARGS'=>'--lua-init=@'.$root.'/lua/zapret-lib.lua --lua-init=@'.$root.'/lua/zapret-antidpi.lua',
    'NFQWS_EXTRA_ARGS'=>'--hostlist='.$root.'/lists/synthesis-user.list --hostlist-auto='.$root.'/lists/synthesis-auto.list --hostlist-exclude='.$root.'/lists/synthesis-exclude.list',
    'NFQWS_ARGS_IPSET'=>'','TCP_PORTS'=>'80,443','UDP_PORTS'=>'443'];
$earlier=NfqwsStrategySynthesis::blank();$earlier['tls']=['method'=>'multisplit','pos'=>'1,midsld'];
$entry=['files'=>$hashes,'mutable_files'=>['lists/synthesis-auto.list'],'config'=>NfqwsStrategySynthesis::bind($earlier,$base),'synthesis_recipe'=>$earlier];
$auto=$root.'/lists/synthesis-auto.list';$key='lists/synthesis-auto.list';
$learnedFirst="learned-round-1.example\n";$learnedSecond="learned-round-2.example\n";
file_put_contents($auto,$learnedFirst);
$firstSeed=NfqwsStrategyPickerResources::snapshotMutable($entry,$root,$owner);
$firstDocument=NfqwsStrategySynthesisExport::bundle($entry,$root,$firstSeed,$owner);
// resetAuto() clears the same kit, then the next trial learns different hosts.
file_put_contents($auto,'');file_put_contents($auto,$learnedSecond);
$lateSeed=NfqwsStrategyPickerResources::snapshotMutable($entry,$root,$owner);
$lateDocument=NfqwsStrategySynthesisExport::bundle($entry,$root,$lateSeed,$owner);
$payload=static function(array $document):?string{
    foreach(AsusImportDocument::read([$document['raw']])['resources']as $resource){
        if(str_contains($resource['name'],'synthesis-auto.list'))return base64_decode($resource['data_base64'],true);
    }
    return null;
};
try{NfqwsStrategySynthesisExport::bundle($entry,$root,$firstSeed,$owner);$oldSeed='accepted';}
catch(RuntimeException $e){$oldSeed=$e->getMessage();}
$evidence=['sealed_document_has_first'=>$payload($firstDocument)===$learnedFirst,
    'late_seed_has_second'=>base64_decode($lateSeed[$key]['data'],true)===$learnedSecond,
    'late_export_has_second'=>$payload($lateDocument)===$learnedSecond,'immutable_seed_with_live_second'=>$oldSeed,
    'hashes_differ'=>$firstSeed[$key]['sha256']!==$lateSeed[$key]['sha256']];
if($evidence!==['sealed_document_has_first'=>true,'late_seed_has_second'=>true,'late_export_has_second'=>true,
    'immutable_seed_with_live_second'=>'source_changed','hashes_differ'=>true])throw new RuntimeException(json_encode($evidence));
echo json_encode($evidence,JSON_THROW_ON_ERROR)."\n";
