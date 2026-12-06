<?php
// A fresh PHP process loads a single coordinator and seals its runtime.
if(isset($_SERVER['REQUEST_METHOD'])||!preg_match('/^Uid:\s+0\s+0\s+0\s+0\s*$/m',(string)@file_get_contents('/proc/self/status')))exit(2);
$args=$argv??[];array_shift($args);if(($args[0]??null)==='--')array_shift($args);
$prepared=count($args)===2&&$args[1]==='prepared';
if(count($args)!==1&&!$prepared)exit(2);
// The privileged transaction owns its deadline; CGI's cumulative CPU timer
// must not interrupt a snapshot or native package-manager critical section.
set_time_limit(0);
umask(0077);
// The generated bridge declares its prepared module hashes here.
$application='/usr/share/nfqws2-web';
if($prepared){
    if(!preg_match('~^/tmp/nfqws2-native-install\.[A-Za-z0-9]+$~D',$args[0]))exit(2);
    $application=$args[0].'/coordinator/app';
    foreach([$args[0],dirname($application),$application,$args[0].'/coordinator/resources']as $directory){
        $stat=@lstat($directory);
        if(!$stat||($stat['mode']&0177777)!==0040700||$stat['uid']!==0)exit(2);
    }
    foreach(NFQWS_NATIVE_INSTALL_PREPARED_HASHES as $name=>$digest){
        $path=$application.'/'.$name;$stat=@lstat($path);
        if(!$stat||($stat['mode']&0177777)!==0100600||$stat['uid']!==0||$stat['nlink']!==1||$stat['size']>131072
            ||!hash_equals($digest,(string)hash_file('sha256',$path)))exit(2);
    }
}
require_once $application.'/openwrt-update-worker.php';require_once $application.'/openwrt-update-launch.php';require_once $application.'/update-dispatch.php';
try{
    if(!NfqwsPlatform::native())throw new RuntimeException('unsupported_abi');$local=new AsusUpdateStore($args[0]);
    $plan=json_decode($local->readFile('plan.json',262144)??'',true,32,JSON_THROW_ON_ERROR);
    if(($plan['action']??null)!=='upgrade'||($plan['installed']['state']??null)!=='installed')throw new RuntimeException('repair_required');
    $path=$plan['archive']??'';$expected=$args[0].'/work/'.($plan['candidate']['package']['filename']??'');if($path!==$expected)throw new RuntimeException('invalid_state');
    AsusUpdateStore::noLinks($path);$s=@lstat($path);if(!$s||!is_file($path)||$s['uid']!==0||$s['nlink']!==1||($s['mode']&0777)!==0600)throw new RuntimeException('invalid_state');
    $source=new NfqwsOpenWrtInstallLocalSource($plan);
    $trust=$prepared?['application'=>$application,'resources'=>$local->path('coordinator/resources')]
        :NfqwsOpenWrtInstallTrust::stage($local,NFQWS_NATIVE_INSTALL_KEY,NFQWS_NATIVE_INSTALL_SCHEMA,NFQWS_NATIVE_INSTALL_DISCOVERY);
    $store=new AsusUpdateStore();$prepare=new NfqwsOpenWrtUpdatePrepare($store,$source,['resources'=>$trust['resources']]);$fresh=$prepare->check(true);
    if($fresh['state']!=='available'||$fresh['candidate']!==$plan['candidate']||$fresh['installed_version']!==$plan['installed']['version'])throw new RuntimeException('stale_revision');
    NfqwsOpenWrtInstallTrust::refreshBuild107Apply($local,$plan['installed']);
    $lease=(new NfqwsOpenWrtUpdateGuard($store))->mutationLease();
    try{$job=$prepare->reserveCached($fresh['candidate']['revision'],bin2hex(random_bytes(16)));$store->claimPrepare($job['id']);}finally{flock($lease,LOCK_UN);fclose($lease);}
    $job=$prepare->completePrepare($job['id'],fn($id)=>NfqwsOpenWrtInstallRuntime::stage($store->path('operations/'.$id.'/runtime'),$trust));
    if($job['state']!=='prepared')throw new RuntimeException($job['code']??'install_failed');
    $job=(new AsusUpdateDispatch($store,$prepare))->apply($job['id'],$job['revision'],bin2hex(random_bytes(16)));
    if(!in_array($job['state'],['applying','succeeded'],true))throw new RuntimeException($job['code']??'launch_failed');
    $local->writeFile('result.json',json_encode(['state'=>'updating','id'=>$job['id']],JSON_THROW_ON_ERROR));exit(0);
}catch(Throwable $e){file_put_contents('php://stderr',"Native bootstrap coordinator: ".AsusUpdatePrepare::code($e)."\n");exit(1);}
