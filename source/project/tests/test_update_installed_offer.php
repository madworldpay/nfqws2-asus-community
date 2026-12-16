<?php
require_once __DIR__.'/../webui/web/public/update-api.php';
$method=new ReflectionMethod(AsusUpdateApi::class,'installedOffer');
$v='1.3.2-asus6+b130';
$check=['state'=>'failed','code'=>'check_required','installed_version'=>$v,'candidate'=>null];
$offer=['revision'=>str_repeat('c',64),'package_version'=>$v];
$op=$offer+['state'=>'succeeded','phase'=>'finished','settings_verified'=>true,'installed_version'=>$v];
$cache=['boot_id'=>'id','uptime'=>10,'pending'=>false,'result'=>['state'=>'available','candidate'=>$offer]];
$test=static fn($c,$o,$r,$t=60)=>$method->invoke(null,$c,$o,$r,'id',$t);
if ($test($check,$op,$cache)!==['state'=>'current','code'=>null,'candidate'=>null,'installed_version'=>$v])throw new Exception('exact offer');
foreach([
 [['code'=>'download_failed'],[],[]],
 [['installed_version'=>'other'],[],[]],
 [[],['state'=>'failed'],[]],[[],['state'=>'interrupted'],[]],
 [[],['settings_verified'=>false],[]],[[],['phase'=>'installing'],[]],
 [[],['installed_version'=>'other'],[]],[[],['revision'=>'other'],[]],
 [[],[],['result'=>null]],[[],[],['boot_id'=>'old']],[[],[],['pending'=>true]],
 [[],[],['uptime'=>61]],[[],[],['result'=>['state'=>'available','candidate'=>['package_version'=>'other']+$offer]]],
] as [$c,$o,$r])if($test($c+$check,$o+$op,$r+$cache)!==$c+$check)throw new Exception('wrong offer');
if($test($check,$op,$cache,310)!==$check)throw new Exception('expired');
echo "PASS installed offer and 14 stale or failed conditions\n";
