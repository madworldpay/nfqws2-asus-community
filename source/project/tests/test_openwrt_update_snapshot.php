<?php
$module=dirname(__DIR__).'/webui/web/public/openwrt-update-snapshot.php';
function ok($v,$m){if(!$v)throw new RuntimeException($m);}function fails(callable $f,$c){try{$f();}catch(RuntimeException $e){ok($e->getMessage()===$c,$e->getMessage());return;}throw new RuntimeException('unsafe snapshot accepted');}
ok(is_file($module),'native config backup missing');require $module;
$root=sys_get_temp_dir().'/native-snapshot-'.bin2hex(random_bytes(8));mkdir($root,0700);$system=$root.'/system';mkdir($system,0700);$owner=lstat($root)['uid'];
function removeTree($path){if(is_link($path)||!is_dir($path)){unlink($path);return;}foreach(scandir($path)as $name)if($name!=='.'&&$name!=='..')removeTree($path.'/'.$name);rmdir($path);}
register_shutdown_function(fn()=>removeTree($root));
function put($p,$v){if(!is_dir(dirname($p)))mkdir(dirname($p),0700,true);file_put_contents($p,$v);chmod($p,0600);}
put($system.'/etc/nfqws2/nfqws2.conf','current config');put($system.'/etc/nfqws2/lists/auto.list','latest learned host');put($system.'/etc/nfqws2/lua/stock.lua','old stock');put($system.'/etc/nfqws2/lua/custom.lua','operator edit');put($system.'/etc/nfqws2-web/auth.json','anonymous explicitly selected');put($system.'/etc/config/nfqws2-web','custom listener');
$persistent=[
    'etc/nfqws2-web/device-profiles-lab/draft.json'=>'device groups and pending edits',
    'etc/nfqws2-web/device-profiles-lab/active.json'=>'committed device groups',
    'etc/nfqws2-web/device-profiles-lab/last-good.json'=>'last successful device groups',
    'etc/nfqws2-web/device-profiles-lab/library/saved-1234567890abcdef.json'=>'operator strategy metadata',
    'etc/nfqws2-web/smartdns/draft-warmup.json'=>'draft cache warmup',
    'etc/nfqws2-web/smartdns/approved-warmup.json'=>'approved cache warmup',
];
$transient=[
    'etc/nfqws2-web/device-profiles-lab/job.json',
    'etc/nfqws2-web/device-profiles-lab/runtime.lock',
    'etc/nfqws2-web/device-profiles-lab/library/.stage-1234567890abcdef',
    'etc/nfqws2-web/device-profiles-lab/library/stock.json',
    'etc/nfqws2-web/smartdns/import-warmup.json',
];
foreach($persistent as $path=>$value)put($system.'/'.$path,$value);
foreach($transient as $path)put($system.'/'.$path,'initial operation state');
put($system.'/elsewhere','do not follow');symlink('../../elsewhere',$system.'/etc/nfqws2/custom-link');
$b=['resources'=>['lua/stock.lua'=>['bytes'=>9,'sha256'=>hash('sha256','old stock')],'lua/custom.lua'=>['bytes'=>11,'sha256'=>hash('sha256','old factory')]]];
$listHash=hash('sha256','packaged domains');
$b['resources']['lists/z2-pack-'.$listHash.'.list.gz']=['bytes'=>16,'sha256'=>$listHash];
put($system.'/usr/share/nfqws2/report-baseline.json',json_encode($b));
$profile=['schema_version'=>1,'upstreams'=>[['id'=>'main','label'=>'DNS','protocol'=>'udp','address'=>'8.8.8.8','port'=>53,'tls_name'=>'','url'=>'','bootstrap'=>[],'default'=>true,'domains'=>[]]],'records'=>[]];
require_once dirname(__DIR__).'/webui/web/public/smartdns-profile.php';
$intent=['schema_version'=>1,'profile'=>$profile,'profile_hash'=>AsusSmartDnsProfile::hash($profile),'engine_sha'=>str_repeat('a',64),'source_request_id'=>str_repeat('b',32)];put($system.'/etc/nfqws2-web/smartdns/resume-intent.json',json_encode($intent));
ok(method_exists(NfqwsOpenWrtUpdateSnapshot::class,'state')&&method_exists(NfqwsOpenWrtUpdateSnapshot::class,'verifyState'),'settings identity must verify independently of copied backup files');
$state=NfqwsOpenWrtUpdateSnapshot::state($system,$owner);
ok($state['files']['etc/nfqws2/lua/custom.lua']['stock']===false,'custom Lua differs from its initial package baseline');
ok(NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'original settings identity verified without a backup');
$partial=$root.'/partial';mkdir($partial,0700);put($partial.'/etc/nfqws2/nfqws2.conf','incomplete copy');
ok(NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'a partial backup does not prevent verification of unchanged live settings');
ok(file_get_contents($partial.'/etc/nfqws2/nfqws2.conf')==='incomplete copy','state verification never repairs partial copies');
$malformed=[];
$bad=$state;$bad['unexpected']=true;$malformed[]=$bad;
$bad=$state;unset($bad['bytes']);$malformed[]=$bad;
$bad=$state;$bad['bytes']++;$malformed[]=$bad;
$bad=$state;$bad['bytes']='1';$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/../escape']=$bad['files']['etc/nfqws2/nfqws2.conf'];$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/./escape']=$bad['files']['etc/nfqws2/nfqws2.conf'];$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2//escape']=$bad['files']['etc/nfqws2/nfqws2.conf'];$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2-web/private.json']=$bad['files']['etc/nfqws2/nfqws2.conf'];$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['type']='directory';$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['mode']=04700;$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['uid']=-1;$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['gid']='0';$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['sha256']='not-a-hash';$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['size']=-1;$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['stock']='yes';$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['stock']=true;$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['consent']=str_repeat('a',64);$malformed[]=$bad;
$bad=$state;unset($bad['files']['etc/nfqws2/nfqws2.conf']['uid']);$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/nfqws2.conf']['unknown']=true;$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/custom-link']['target']="bad\0target";$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/custom-link']['target']='different';$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2/custom-link']['stock']=true;$malformed[]=$bad;
$bad=$state;$bad['files']['etc/nfqws2-web/smartdns/resume-intent.json']['consent']='not-a-hash';$malformed[]=$bad;
foreach($malformed as $bad)fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verifyState($bad,$system,$owner),'invalid_state');
$reordered=['bytes'=>$state['bytes'],'files'=>array_reverse($state['files'],true)];
foreach($reordered['files']as &$item)$item=array_reverse($item,true);unset($item);
ok(NfqwsOpenWrtUpdateSnapshot::verifyState($reordered,$system,$owner),'identity validation does not depend on JSON property ordering');
$invalidConsent=$intent;$invalidConsent['engine_sha']=[];put($system.'/etc/nfqws2-web/smartdns/resume-intent.json',json_encode($invalidConsent));
fails(fn()=>NfqwsOpenWrtUpdateSnapshot::state($system,$owner),'invalid_state');put($system.'/etc/nfqws2-web/smartdns/resume-intent.json',json_encode($intent));
$linkedRoot=$root.'/linked-parent';mkdir($linkedRoot,0700);mkdir($linkedRoot.'/etc',0700);put($root.'/external/auth.json','must not follow a linked parent');symlink($root.'/external',$linkedRoot.'/etc/nfqws2-web');
fails(fn()=>NfqwsOpenWrtUpdateSnapshot::state($linkedRoot,$owner),'invalid_state');
$largeRoot=$root.'/large-identity';mkdir($largeRoot,0700);mkdir($largeRoot.'/etc/nfqws2',0700,true);
for($i=0;$i<1024;$i++)symlink(str_repeat('x',2048),$largeRoot.'/etc/nfqws2/link-'.$i);
fails(fn()=>NfqwsOpenWrtUpdateSnapshot::state($largeRoot,$owner),'output_limit');
chmod($system.'/etc/nfqws2/nfqws2.conf',0400);fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'settings_changed');chmod($system.'/etc/nfqws2/nfqws2.conf',0600);
$snapshot=$root.'/backup';$v=NfqwsOpenWrtUpdateSnapshot::capture($snapshot,$system,$owner);
ok(!file_exists($snapshot.'/staging.json')&&!file_exists($snapshot.'/.stage-staging.json'),'complete backup retires its private staging index');
$prune=json_decode(file_get_contents($snapshot.'/snapshot.json'),true);ok(isset($prune['files']['native-snapshot.json']),'native backup manifest must be safely prunable');
ok(file_get_contents($snapshot.'/etc/nfqws2/lists/auto.list')==='latest learned host','captures current state at boundary');ok(!file_exists($snapshot.'/elsewhere')&&!is_link($snapshot.'/etc/nfqws2/custom-link'),'custom link recorded without following');
ok(NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'untouched settings verified');
foreach($persistent+['etc/nfqws2/lists/auto.list'=>'latest learned host'] as $path=>$value){
    ok(isset($state['files'][$path])&&file_get_contents($snapshot.'/'.$path)===$value,'missing protected settings: '.$path);
    put($system.'/'.$path,'unintended edit');
    fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'settings_changed');
    fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'settings_changed');
    put($system.'/'.$path,$value);
}
foreach($transient as $path){
    ok(!isset($state['files'][$path])&&!file_exists($snapshot.'/'.$path),'unexpected operation state in snapshot: '.$path);
    put($system.'/'.$path,'a later operation');
}
ok(NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'operation state does not affect settings verification');

put($snapshot.'/etc/nfqws2/nfqws2.conf','partial copied bytes');fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'invalid_state');
ok(NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'live identity remains valid when copied bytes are corrupt');put($snapshot.'/etc/nfqws2/nfqws2.conf','current config');
$b['resources']['lua/custom.lua']=['bytes'=>13,'sha256'=>hash('sha256','operator edit')];put($system.'/usr/share/nfqws2/report-baseline.json',json_encode($b));
ok(NfqwsOpenWrtUpdateSnapshot::state($system,$owner)['files']['etc/nfqws2/lua/custom.lua']['stock']===true,'next package baseline recognizes the unchanged custom Lua as factory stock');
ok(NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'unchanged custom Lua verifies when the next package classifies it as stock');
ok(NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'state-only verification accepts unchanged custom Lua reclassified as stock');
put($system.'/etc/nfqws2/lua/custom.lua','overwritten edit');$b['resources']['lua/custom.lua']=['bytes'=>16,'sha256'=>hash('sha256','overwritten edit')];put($system.'/usr/share/nfqws2/report-baseline.json',json_encode($b));
ok(NfqwsOpenWrtUpdateSnapshot::state($system,$owner)['files']['etc/nfqws2/lua/custom.lua']['stock']===true,'changed custom Lua matches the new baseline but not the captured content');
fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'settings_changed');
fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'settings_changed');
put($system.'/etc/nfqws2/lua/custom.lua','operator edit');$b['resources']['lua/custom.lua']=['bytes'=>13,'sha256'=>hash('sha256','operator edit')];put($system.'/usr/share/nfqws2/report-baseline.json',json_encode($b));
chmod($system.'/etc/nfqws2/lua/custom.lua',0400);
fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'settings_changed');
fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'settings_changed');
chmod($system.'/etc/nfqws2/lua/custom.lua',0600);
put($system.'/etc/nfqws2/lua/stock.lua','new stock');$b['resources']['lua/stock.lua']=['bytes'=>9,'sha256'=>hash('sha256','new stock')];put($system.'/usr/share/nfqws2/report-baseline.json',json_encode($b));
ok(NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'updated stock allowed');
ok(NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'state-only verification permits only proven stock replacement');
$intent['source_request_id']=str_repeat('c',32);$intent['engine_sha']=str_repeat('d',64);put($system.'/etc/nfqws2-web/smartdns/resume-intent.json',json_encode($intent));
ok(NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'fresh DNS validation changes journal identity while retaining user consent');
ok(NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'state-only verification permits a refreshed identity for the same proven DNS consent');
$changed=$intent;$changed['profile']['upstreams'][0]['label']='different user setting';$changed['profile_hash']=AsusSmartDnsProfile::hash($changed['profile']);put($system.'/etc/nfqws2-web/smartdns/resume-intent.json',json_encode($changed));fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'settings_changed');put($system.'/etc/nfqws2-web/smartdns/resume-intent.json',json_encode($intent));
put($system.'/etc/nfqws2-web/smartdns/resume-intent.json',json_encode($changed));fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'settings_changed');put($system.'/etc/nfqws2-web/smartdns/resume-intent.json',json_encode($intent));
put($system.'/etc/nfqws2/late-owner.conf','new owner setting');fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'settings_changed');unlink($system.'/etc/nfqws2/late-owner.conf');
put($system.'/etc/nfqws2/lua/custom.lua','overwritten edit');fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'settings_changed');put($system.'/etc/nfqws2/lua/custom.lua','operator edit');
unlink($system.'/etc/nfqws2/custom-link');symlink('/different',$system.'/etc/nfqws2/custom-link');fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verify($snapshot,$system,$owner),'settings_changed');
fails(fn()=>NfqwsOpenWrtUpdateSnapshot::verifyState($state,$system,$owner),'settings_changed');
// No automatic restoration overwrites an administrator's concurrent settings.
ok(file_get_contents($system.'/etc/nfqws2/lua/custom.lua')==='operator edit','verification is read only');
echo "PASS: native settings identity, partial copies, schema bounds, stock/consent changes and links\n";
