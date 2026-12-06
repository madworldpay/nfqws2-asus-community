<?php
require_once __DIR__.'/update-manual-rollback-source.php';
require_once __DIR__.'/update-lifecycle.php';
require_once __DIR__.'/update-manual-restore-guard.php';

/** Short authenticated panel coordination. Only the staged worker can run opkg. */
final class AsusManualRollbackPanel
{
    private const CURRENT='manual-panel-current.json';
    private const ACTIVE=['queued','preparing','applying'];
    private const TERMINAL=['restored','reverted','cancelled','failed','recovery_required'];

    public function __construct(private AsusUpdateStore $store,private AsusUpdatePrepare $prepare,private int $owner=0,
        private ?Closure $candidate=null,private ?Closure $launcher=null,private ?Closure $reconcileLauncher=null) {}

    public static function installed():self
    {
        $store=new AsusUpdateStore();
        return new self($store,new AsusUpdatePrepare($store));
    }

    private static function id(string $id,int $width):bool
    {return preg_match('/^[a-f0-9]{'.$width.'}$/D',$id)===1;}

    private static function version(mixed $value):bool
    {return is_string($value)&&preg_match('/^[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}-asus[1-9][0-9]{0,5}\+b[1-9][0-9]{0,9}$/D',$value)===1;}

    private function workerPath():?string
    {
        if(NfqwsPlatform::current()!=='asus-entware')return null;
        $path=AsusUpdateStore::installed('lib/nfqws2-asus/update/rollback-panel-worker.php');
        $launcher=AsusUpdateStore::installed('libexec/nfqws2-asus/rollback-launch');
        $files=[$path,$launcher,AsusUpdateStore::installed('share/nfqws-asus-web/update-manual-restore-guard.php')];
        foreach(['application','request','rebind','admission','worker','execution','runtime','host'] as $name)
            $files[]=dirname($path).'/rollback-'.$name.'.php';
        foreach($files as $file){
            AsusUpdateStore::noLinks($file);$meta=@lstat($file);
            if(!$meta||($meta['mode']&0170000)!==0100000||$meta['uid']!==$this->owner||$meta['nlink']!==1||
                ($meta['mode']&0022)!==0||$meta['size']<1||$meta['size']>131072)return null;
        }
        $marker=AsusUpdateStore::installed('share/nfqws2-asus/manual-restore-protocol');
        AsusUpdateStore::noLinks($marker);$meta=@lstat($marker);
        return is_executable($launcher)&&$meta&&($meta['mode']&0177777)===0100644&&$meta['uid']===$this->owner&&
            $meta['nlink']===1&&$meta['size']===2&&file_get_contents($marker)==="1\n"?$path:null;
    }

    public function selection(?callable $pin=null):?array
    {
        $validate=static function(?array $choice,?callable $next):?array{
            if($choice===null)return null;
            if(array_keys($choice)!==['revision','version','installed_version','checkpoint_sha256']||
                !is_string($choice['revision'])||!self::id($choice['revision'],64)||
                !is_string($choice['checkpoint_sha256'])||!self::id($choice['checkpoint_sha256'],64)||
                !self::version($choice['version'])||!self::version($choice['installed_version']))throw new RuntimeException('invalid_state');
            return $next===null?$choice:$next($choice);
        };
        if($this->candidate!==null)return $validate(($this->candidate)(),$pin);
        if($this->workerPath()===null)return null;
        return (new AsusManualRollbackSource($this->store,$this->prepare,$this->owner))
            ->candidate(fn(array $choice)=>(new AsusManualRollbackStage($this->store,$this->owner))->available()
                ?$validate($choice,$pin):null);
    }

    private function requestFile(string $id):string
    {
        if(!self::id($id,32))throw new RuntimeException('invalid_request');
        return 'manual-panel/'.$id.'.json';
    }

    private function read(string $id):?array
    {
        $raw=$this->store->readFile($this->requestFile($id),4096);
        if($raw===null)return null;
        $job=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($job)||array_keys($job)!==['id','revision','version','installed_version','state','code',
            'boot','uptime','worker','staged']||$job['id']!==$id||!is_string($job['revision'])||!self::id($job['revision'],64)||
            !self::version($job['version'])||!self::version($job['installed_version'])||
            !in_array($job['state'],[...self::ACTIVE,...self::TERMINAL],true))throw new RuntimeException('invalid_state');
        $stage=$job['staged'];
        if($stage!==null&&(!is_array($stage)||array_keys($stage)!==['id','sha256','child']||!is_string($stage['id'])||
            !self::id($stage['id'],32)||!is_string($stage['sha256'])||!self::id($stage['sha256'],64)||
            ($stage['child']!==null&&!is_array($stage['child']))))throw new RuntimeException('invalid_state');
        return $job;
    }

    private function current():?array
    {
        $id=$this->store->readFile(self::CURRENT,32);
        return $id===null?null:($this->read($id)??throw new RuntimeException('invalid_state'));
    }

    private function durable(string $name,string $raw):void
    {
        $this->store->writeFile($name,$raw);
        $path=$this->store->path($name);
        foreach([$path,dirname($path)] as $held){
            $fd=@fopen($held,'rb');if(!$fd)throw new RuntimeException('insufficient_space');
            try{if(!fsync($fd))throw new RuntimeException('insufficient_space');}finally{fclose($fd);}
        }
    }

    private function save(array $job):array
    {
        $this->durable($this->requestFile($job['id']),json_encode($job,JSON_THROW_ON_ERROR));
        return $job;
    }

    private static function view(?array $choice,?array $job):array
    {
        $candidate=$choice===null?null:array_intersect_key($choice,['revision'=>true,'version'=>true,'installed_version'=>true]);
        $operation=$job===null?null:array_intersect_key($job,['id'=>true,'revision'=>true,'version'=>true,
            'installed_version'=>true,'state'=>true,'code'=>true]);
        return ['candidate'=>$candidate,'operation'=>$operation];
    }

    public function status():array
    {
        $job=$this->store->withRetryLock(fn()=>($current=$this->current())===null?null:$this->converge($current));
        if($job!==null&&in_array($job['state'],[...self::ACTIVE,'recovery_required'],true))return self::view(null,$job);
        try {
            if($this->queueCheckpointRecovery())return self::view(null,$job)+['checkpoint_pending'=>true];
        }catch(Throwable $ignored){}
        try{$candidate=$this->selection();}
        catch(RuntimeException $error){if($error->getMessage()!=='busy')throw $error;$candidate=null;}
        return self::view($candidate,$job);
    }

    private function queueCheckpointRecovery():bool
    {
        $launch=$this->reconcileLauncher;
        if($launch===null){
            if($this->workerPath()===null)return false;
            $entry=AsusUpdateStore::installed('lib/nfqws2-asus/update/checkpoint.php');
            AsusUpdateStore::noLinks($entry);$meta=@lstat($entry);
            if(!$meta||($meta['mode']&0177777)!==0100644||$meta['uid']!==$this->owner||$meta['nlink']!==1||
                $meta['size']<1||$meta['size']>16384)return false;
            $launch=fn(string $id)=>$this->launchDetached($entry,'reconcile',$id,'operations/'.$id.'/checkpoint-reconcile.pid');
        }
        return (new AsusUpdateCheckpoint($this->store,$this->owner))->queuePreparedReconciliation($launch);
    }

    private function converge(array $job):array
    {
        if(!in_array($job['state'],self::ACTIVE,true))return $job;
        $worker=$job['worker'];$stage=$job['staged'];
        $boundary=false;
        if($stage!==null){
            $base='manual-restore/'.$stage['id'].'/';
            $raw=$this->store->readFile($base.'execution.json',16384);
            if($raw!==null){
                $boundary=true;
                $result=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
                $request=$this->store->readFile($base.'request.json',131072);
                $capture=$this->store->readFile($base.'capture.json',8192);
                if($request===null||$capture===null||($result['id']??null)!==$stage['id']||
                    ($result['request_sha256']??null)!==$stage['sha256']||
                    !hash_equals($stage['sha256'],hash('sha256',$request))||
                    ($result['capture_sha256']??null)!==hash('sha256',$capture))throw new RuntimeException('invalid_state');
                $phase=$result['phase']??null;
                if(in_array($phase,self::TERMINAL,true)){
                    $installed=$phase==='restored'?$job['version']:$job['installed_version'];
                    return $this->save(array_replace($job,['state'=>$phase,'code'=>$result['code']??null,
                        'installed_version'=>$installed]));
                }
                if(is_array($result['worker']??null)&&AsusUpdateLifecycle::alive($result['worker']))return $job;
            }
            if(is_array($stage['child'])&&AsusUpdateLifecycle::alive($stage['child']))return $job;
        }
        if(is_array($worker)&&AsusUpdateLifecycle::alive($worker))return $job;
        if($job['boot']===AsusUpdateStore::boot()&&$job['state']==='queued'&&AsusUpdateStore::uptime()-$job['uptime']<30)
            return $job;
        return $this->save(array_replace($job,['state'=>$boundary?'recovery_required':'failed',
            'code'=>$boundary?'recovery_required':'interrupted']));
    }

    private function duplicate(string $id,string $revision):?array
    {
        $job=$this->read($id);
        if($job!==null&&$job['revision']!==$revision)throw new RuntimeException('request_conflict');
        if($job!==null&&$job['state']==='queued'&&$this->store->readFile(self::CURRENT,32)!==$id)
            return $this->save(array_replace($job,['state'=>'failed','code'=>'interrupted']));
        if($job!==null&&$this->store->readFile(self::CURRENT,32)===$id)return $this->converge($job);
        return $job;
    }

    public function start(string $revision,string $id):array
    {
        if(!self::id($revision,64)||!self::id($id,32))throw new RuntimeException('invalid_request');
        $existing=$this->store->withRetryLock(fn()=>$this->duplicate($id,$revision));
        if($existing!==null)return self::view(null,$existing);
        $claim=$this->selection(function(array $choice)use($revision,$id):array {
            if(!hash_equals($choice['revision'],$revision))throw new RuntimeException('stale_revision');
            return $this->store->withRetryLock(function()use($choice,$revision,$id):array {
                if(($earlier=$this->duplicate($id,$revision))!==null)return ['job'=>$earlier,'launch'=>false];
                $current=$this->current();
                if($current!==null&&in_array($this->converge($current)['state'],[...self::ACTIVE,'recovery_required'],true))
                    throw new RuntimeException('busy');
                $this->store->directory('manual-panel');
                $job=$this->save(['id'=>$id,'revision'=>$revision,'version'=>$choice['version'],
                    'installed_version'=>$choice['installed_version'],'state'=>'queued','code'=>null,
                    'boot'=>AsusUpdateStore::boot(),'uptime'=>AsusUpdateStore::uptime(),'worker'=>null,'staged'=>null]);
                $this->durable(self::CURRENT,$id);
                return ['job'=>$job,'launch'=>true];
            });
        });
        if($claim===null)throw new RuntimeException('stale_revision');
        if($claim['launch']){
            try{$this->launch($id);}
            catch(Throwable $error){$this->fail($id,AsusUpdatePrepare::code($error),false);}
        }
        return self::view(null,$this->read($id)??$claim['job']);
    }

    private function launch(string $id):void
    {
        if($this->launcher!==null){($this->launcher)($id);return;}
        $entry=$this->workerPath();if($entry===null)throw new RuntimeException('launch_failed');
        $this->launchDetached($entry,'panel-start',$id,'manual-panel/'.$id.'.pid');
    }

    private function launchDetached(string $entry,string $mode,string $id,string $pidFile):void
    {
        $busybox=AsusUpdateStore::installed('libexec/nfqws2-asus/busybox');AsusUpdateStore::noLinks($busybox);
        $meta=@lstat($busybox);if(!$meta||($meta['mode']&0170000)!==0100000||$meta['uid']!==$this->owner||
            ($meta['mode']&0022)!==0||$meta['nlink']!==1||!is_executable($busybox))throw new RuntimeException('launch_failed');
        $php=AsusUpdateStore::installed('bin/php-cgi');
        $args=[$busybox,'start-stop-daemon','-S','-b','-p',$this->store->path($pidFile),
            '-x',$busybox,'--','sh','-c','exec "$@"','rollback-panel',$php,'-n','-d',
            'register_argc_argv=1','-d','extension=/opt/lib/php8/openssl.so','-q','-f',$entry,'--',$mode,$id];
        $process=@proc_open($args,[0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],
            $pipes,'/',['PATH'=>'/opt/bin:/usr/bin:/bin','LANG'=>'C']);
        if(!is_resource($process)||proc_close($process)!==0)throw new RuntimeException('launch_failed');
    }

    public function claim(string $id):array
    {
        return $this->store->withRetryLock(function()use($id):array {
            $job=$this->current();$worker=AsusUpdateLifecycle::identity(getmypid());
            if($job===null||$job['id']!==$id||$job['state']!=='queued'||$job['boot']!==AsusUpdateStore::boot()||
                $worker===null||$worker['uid']!==$this->owner)throw new RuntimeException('stale_request');
            return $this->save(array_replace($job,['state'=>'preparing','worker'=>$worker]));
        });
    }

    public function bind(string $id,array $stage):void
    {
        $this->store->withRetryLock(function()use($id,$stage):void {
            $job=$this->current();
            if($job===null||$job['id']!==$id||$job['state']!=='preparing'||
                $job['worker']!==AsusUpdateLifecycle::identity(getmypid()))throw new RuntimeException('stale_request');
            $this->save(array_replace($job,['state'=>'applying','staged'=>[
                'id'=>$stage['id'],'sha256'=>$stage['request_sha256'],'child'=>null]]));
        });
    }

    /** The sealed child owns the handoff before capture can change any state. */
    public function activate(string $id,string $stagedId,string $sha):void
    {
        require_once __DIR__.'/update-guard.php';
        require_once __DIR__.'/update-runtime.php';
        $this->store->withRetryLock(function()use($id,$stagedId,$sha):void {
            $job=$this->current();
            if($job===null||$job['id']!==$id||$job['state']!=='applying'||$job['boot']!==AsusUpdateStore::boot()||
                $job['staged']!==['id'=>$stagedId,'sha256'=>$sha,'child'=>null]||!is_array($job['worker'])||
                !AsusUpdateLifecycle::alive($job['worker'])||!AsusUpdateGuard::ancestor($job['worker']['pid']))
                throw new RuntimeException('stale_request');
            $root=$this->store->path('manual-restore/'.$stagedId);
            $raw=$this->store->readFile('manual-restore/'.$stagedId.'/request.json',131072);
            if($raw===null||!hash_equals($sha,hash('sha256',$raw)))throw new RuntimeException('stale_request');
            $request=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            $runtime=AsusUpdateRuntime::load($root.'/runtime',$this->owner);
            $child=AsusUpdateLifecycle::identity(getmypid());
            if(($request['id']??null)!==$stagedId||($request['runtime_sha256']??null)!==$runtime['digest']||
                $child===null||$child['uid']!==$this->owner||$child['pid']===$job['worker']['pid']||
                !in_array($child['exe'],[$runtime['argv'][0],$root.'/runtime/php'],true))
                throw new RuntimeException('stale_request');
            $this->save(array_replace($job,['staged'=>array_replace($job['staged'],['child'=>$child])]));
        });
    }

    public function fail(string $id,string $code,bool $afterClaim=true):void
    {
        $this->store->withRetryLock(function()use($id,$code,$afterClaim):void {
            $job=$this->current();
            if($job===null||$job['id']!==$id||!in_array($job['state'],['queued','preparing'],true)||
                ($afterClaim&&$job['worker']!==AsusUpdateLifecycle::identity(getmypid()))||
                (!$afterClaim&&$job['state']!=='queued'))return;
            $this->save(array_replace($job,['state'=>'failed','code'=>$code]));
        });
    }
}
