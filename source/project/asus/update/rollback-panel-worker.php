<?php
// Package-private CLI/CGI entry. The browser only creates one durable request.
if(!in_array(PHP_SAPI,['cli','cgi-fcgi'],true)||isset($_SERVER['REQUEST_METHOD'])||
    getenv('REQUEST_METHOD')!==false||getenv('FCGI_ROLE')!==false)exit(2);
$uid=@file_get_contents('/proc/self/status');
if(!is_string($uid)||!preg_match('/^Uid:[\t ]+0[\t ]+0[\t ]+0[\t ]+0[\t ]*$/m',$uid))exit(2);
set_time_limit(0);
$args=array_slice($argv??[],1);
if(($args[0]??null)==='--')array_shift($args);
$mode=array_shift($args);$id=$args[0]??null;
if(!is_string($id)||preg_match('/^[a-f0-9]{32}$/D',$id)!==1)exit(2);
$app=is_dir(__DIR__.'/app')?__DIR__.'/app':'/opt/share/nfqws-asus-web';
$modules=is_dir(__DIR__.'/app')?$app:__DIR__;
require_once $modules.'/rollback-host.php';
require_once $app.'/update-manual-rollback.php';
try {
    $store=new AsusUpdateStore();$env=new AsusUpdatePrepare($store);$lifecycle=new AsusUpdateLifecycle();
    $host=new AsusPackageManualRestoreHost($env,$lifecycle);
    if($mode==='panel-start'){
        if(count($args)!==1)exit(2);
        $panel=new AsusManualRollbackPanel($store,$env);
        $job=$panel->claim($id);
        try {
            $selection=$panel->selection();
            if($selection===null||$selection['revision']!==$job['revision'])throw new RuntimeException('stale_revision');
            $source=new AsusManualRollbackSource($store,$env);
            $stage=static fn(string $path)=>AsusUpdateRuntime::stage($path,[
                'manual_restore'=>__DIR__,'entry'=>__FILE__,
                'launcher'=>AsusUpdateStore::installed('libexec/nfqws2-asus/rollback-launch'),
            ]);
            $admit=static fn(array $entry)=>$source->requireSelection($entry,$job['revision']);
            $request=(new AsusManualRollbackRequest($store,$env,0,$stage,$admit,$id))
                ->prepare($selection['installed_version'],$selection['version'],$selection['checkpoint_sha256']);
            $path=$store->path('manual-restore/'.$request['id'].'/runtime');
            $runtime=AsusUpdateRuntime::load($path);
            if($runtime['digest']!==$request['runtime_sha256'])throw new RuntimeException('runtime_changed');
            $panel->bind($id,$request);
            $command=[...$runtime['argv'],'--','panel-execute',$request['id'],$request['request_sha256'],$id];
            $child=@proc_open($command,
                [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$fds,'/',
                ['PATH'=>'/opt/bin:/usr/bin:/bin','LANG'=>'C','LC_ALL'=>'C']);
            if(!is_resource($child)||proc_close($child)!==0)exit(1);
            exit(0);
        }catch(Throwable $error){$panel->fail($id,AsusUpdatePrepare::code($error));exit(1);}
    }
    if(!is_dir(__DIR__.'/app'))exit(2);
    $runtime=new AsusManualRollbackRuntime($store,$env,$lifecycle,$host);
    if($mode==='restore-preflight'&&count($args)===2){$runtime->preflight($id,$args[1]);exit(0);}
    if(count($args)===1&&in_array($mode,['restore-finalize','restore-successor-finalize'],true)){
        $runtime->finalize($id,$mode==='restore-finalize'?'target':'successor');exit(0);
    }
    if($mode==='panel-execute'&&count($args)===3&&preg_match('/^[a-f0-9]{64}$/D',$args[1])===1&&
        preg_match('/^[a-f0-9]{32}$/D',$args[2])===1){
        (new AsusManualRollbackPanel($store,$env))->activate($args[2],$id,$args[1]);
        (new AsusManualRollbackWorker($store,$env,$lifecycle))->capture($id,$args[1]);
        $runtime->run($id,$args[1]);exit(0);
    }
}catch(Throwable $e){exit(1);}
exit(2);
