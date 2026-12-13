<?php
require_once __DIR__.'/smartdns-install.php';

/** A separate engine job; DPI cancellation and result deletion cannot affect this runtime. */
final class AsusSmartDnsJobs
{
    private AsusSmartDnsInstaller $installer;
    public function __construct(?AsusSmartDnsInstaller $installer=null,private array $deps=[]){$this->installer=$installer??new AsusSmartDnsInstaller();}
    private static function uptime(): float{return (float)explode(' ',file_get_contents('/proc/uptime'))[0];}
    private static function boot(): string{return trim(file_get_contents('/proc/sys/kernel/random/boot_id'));}
    private function locked(callable $fn): mixed
    {
        $path=$this->installer->directory().'/job.lock';$s=@lstat($path);if($s&&(($s['mode']&0170000)!==0100000||$s['nlink']!==1||$s['uid']!==fileowner(dirname($path))))throw new RuntimeException('invalid_state');
        $f=@fopen($path,'c');if(!$f)throw new RuntimeException('invalid_state');chmod($path,0600);
        try{if(!flock($f,LOCK_EX))throw new RuntimeException('busy');return $fn();}finally{flock($f,LOCK_UN);fclose($f);}
    }
    private function read(): ?array
    {
        $path=$this->installer->directory().'/job.json';$s=@lstat($path);if(!$s)return null;
        if(($s['mode']&0170000)!==0100000||$s['nlink']!==1||$s['uid']!==fileowner(dirname($path))||($s['mode']&0777)!==0600||$s['size']>4096)throw new RuntimeException('invalid_state');
        $v=json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
        if(!is_array($v)||!preg_match('/^[a-f0-9]{32}$/D',$v['id']??'')||!in_array($v['state']??null,['queued','running','completed','failed','interrupted'],true)||!is_numeric($v['started_uptime']??null))throw new RuntimeException('invalid_state');
        if (array_key_exists('action',$v) &&
            (!in_array($v['action'],['upgrade','rollback'],true) || !is_array($v['engine']??null) ||
                array_keys($v['engine'])!==['source','target'] ||
                !preg_match('/^[a-f0-9]{64}$/D',$v['engine']['source']??'') ||
                !preg_match('/^[a-f0-9]{64}$/D',$v['engine']['target']??'') ||
                $v['engine']['source']===$v['engine']['target'])) throw new RuntimeException('invalid_state');
        if (array_key_exists('mode',$v) && ($v['mode']!=='active' || !isset($v['action']))) throw new RuntimeException('invalid_state');
        return $v;
    }
    private function write(array $job): void
    {
        $root=$this->installer->directory();$tmp=$root.'/.job-'.bin2hex(random_bytes(12));$f=@fopen($tmp,'xb');if(!$f)throw new RuntimeException('invalid_state');chmod($tmp,0600);
        try {
            $raw=json_encode($job,JSON_THROW_ON_ERROR);
            $sync=($job['selecting']??null)===true && function_exists('fsync');
            if (fwrite($f,$raw)!==strlen($raw) || !fflush($f) || ($sync && !fsync($f))) throw new RuntimeException('insufficient_space');
            fclose($f);$f=null;
            if (is_link($root.'/job.json') || !rename($tmp,$root.'/job.json')) throw new RuntimeException('invalid_state');
            if ($sync) {
                $directory=@fopen($root,'r');
                if ($directory===false) throw new RuntimeException('invalid_state');
                try {if (!fsync($directory)) throw new RuntimeException('invalid_state');}
                finally {fclose($directory);}
            }
        } finally {
            if (is_resource($f)) fclose($f);
            if (file_exists($tmp)) unlink($tmp);
        }
    }
    private function activeResult(array $job): ?string
    {
        if (($job['mode']??null)!=='active') return null;
        try {
            require_once __DIR__.'/smartdns-engine-transition-runtime.php';
            $terminal=AsusSmartDnsEngineTransitionRuntime::terminalResult($job['id']);
            if ($terminal===null) return null;
            $expected=$job['engine'][$terminal['state']==='committed'?'target':'source'];
            return ($this->installer->installedArtifact()['sha256']??null)===$expected?$terminal['state']:null;
        } catch (Throwable $e) {return null;}
    }

    private function reconcile(?array $job): ?array
    {
        if($job!==null&&in_array($job['state'],['queued','running'],true)){
            $worker=($job['identity']??null)!==null&&AsusDpiRuntime::identity($job['identity']['pid'])===$job['identity'];
            $guard=false;$path=$this->installer->directory().'/guard-'.$job['id'];$s=@lstat($path);
            if($s&&($s['mode']&0170000)===0100000&&$s['nlink']===1&&$s['uid']===fileowner(dirname($path))&&$s['size']<256){
                $parts=explode(' ',trim(file_get_contents($path)));
                if(count($parts)===3&&preg_match('/^[0-9]+$/D',$parts[0])&&preg_match('/^[0-9]+$/D',$parts[1])){
                    $now=AsusDpiRuntime::identity((int)$parts[0]);$guard=$now!==null&&$now['starttime']===$parts[1]&&$now['boot_id']===$parts[2];
                }
            }
            // Time alone is never permission to replace a live owner. The
            // monotonic guardian terminates its own worker before this changes.
            $lost=$job['boot']!==self::boot()||(!$worker&&!$guard&&($job['state']==='running'||self::uptime()-$job['started_uptime']>10));
            if ($lost) {
                $selected=false;
                if (isset($job['engine']) && ($job['selecting']??null)===true) {
                    try {
                        $selected=($this->installer->installedArtifact()['sha256']??null)===$job['engine']['target'];
                    } catch (Throwable $e) { /* An unverifiable engine cannot complete a lost job. */ }
                }
                $terminal=$this->activeResult($job);
                $job['state']=($selected || $terminal==='committed')?'completed':($terminal===null?'interrupted':'failed');
                $job['code']=match ($job['state']) {'completed'=>null,'failed'=>'engine_previous_restored',default=>'interrupted'};
                $this->write($job);
            }
        }
        if ($job!==null && in_array($job['code']??null,['interrupted','engine_restore_required'],true)) {
            $terminal=$this->activeResult($job);
            if ($terminal!==null) {
                $job['state']=$terminal==='committed'?'completed':'failed';
                $job['code']=$terminal==='committed'?null:'engine_previous_restored';
                $this->write($job);
            }
        }
        return $job;
    }
    public function start(string $id,string $action='install'): array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id)||!in_array($action,['install','upgrade','rollback'],true))throw new RuntimeException('invalid_request');
        [$job,$launch]=$this->locked(function()use($id,$action){
            $old=$this->reconcile($this->read());
            if (($old['id']??null)===$id) {
                if (($old['action']??'install')!==$action) throw new RuntimeException('request_conflict');
                return [$old,false];
            }
            if($old!==null&&in_array($old['state'],['queued','running'],true))throw new RuntimeException('busy');
            $job=['id'=>$id,'state'=>'queued','code'=>null,'boot'=>self::boot(),'started_uptime'=>self::uptime(),'identity'=>null];
            if ($action==='install') {
                $cap=isset($this->deps['available'])?($this->deps['available'])():$this->installer->availability();
                if(!$cap['available'])throw new RuntimeException($cap['code']);
            } else {
                $job['engine']=$this->installer->engineChangePlan($action);
                if ($this->engineMode()==='active') $job['mode']='active';
                $job['action']=$action;
            }
            $this->write($job);return [$job,true];
        });
        if($launch){try{
            if(isset($this->deps['launch']))($this->deps['launch'])($id);
            else{$bb=AsusDpiRuntime::busybox();$args=[$bb,'start-stop-daemon','-S','-b','-p',$this->installer->directory().'/unused.pid','-x',$bb,'--','sh',NfqwsPlatform::translate('/opt/lib/nfqws2-asus/smartdns/worker.sh'),$id];
                if (($job['mode']??null)==='active') $args[]='active-engine';
                $p=@proc_open($args,
                [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes,'/',['PATH'=>'/opt/bin:/usr/bin:/bin','LANG'=>'C']);
                if(!is_resource($p)||proc_close($p)!==0)throw new RuntimeException('launch_failed');}
        }catch(Throwable $e){$this->locked(function()use(&$job){$job['state']='failed';$job['code']='launch_failed';$this->write($job);});throw new RuntimeException('launch_failed');}}
        return self::publicJob($job);
    }
    private static function publicJob(?array $job): ?array
    {
        if ($job===null) return null;
        $result=['id'=>$job['id'],'state'=>$job['state'],'code'=>$job['code']];
        if (isset($job['action'])) $result['action']=$job['action'];
        return $result;
    }

    private function requireStoppedEngine(bool $proveDns): void
    {
        require_once __DIR__.'/smartdns-config-jobs.php';
        $store=$this->deps['engine_store']??new AsusSmartDnsStore();
        $backend=$this->deps['engine_backend']??AsusSmartDnsNativeBackend::create($store,$this->installer);
        $view=$store->view();
        if ($view['active']!==null || $store->intent()!==null ||
            !in_array($view['status']['state'],['idle','failed','rolled_back'],true) ||
            in_array($view['live_operation']['state']??null,['validating','preview_ready','applying','conflict'],true) ||
            (new AsusSmartDnsConfigJobs($store,$backend))->blocksUpdate()) throw new RuntimeException('engine_requires_stopped');
        if ($proveDns) {
            try {
                $ready=$backend->resumeStockHealthy($backend->baseline()['hash']);
            } catch (Throwable $e) { $ready=false; }
            if (!$ready) throw new RuntimeException('dns_unconfirmed');
            $this->requireStoppedEngine(false);
        }
    }

    private function engineMode(): string
    {
        require_once __DIR__.'/smartdns-engine-transition-runtime.php';
        if (AsusSmartDnsEngineTransitionRuntime::pending()) throw new RuntimeException('busy');
        try {$this->requireStoppedEngine(false);return 'stopped';}
        catch (RuntimeException $error) {if ($error->getMessage()!=='engine_requires_stopped') throw $error;}
        try {
            $runtime=new AsusSmartDnsEngineTransitionRuntime(new AsusSmartDnsStore(),$this->installer);
            if ($runtime->activeReady()) return 'active';
        } catch (Throwable $e) { /* Keep changes unavailable for an unproven active runtime. */ }
        throw new RuntimeException('engine_requires_stopped');
    }

    private function engineActions(?array $job,?string &$mode): array
    {
        $actions=['upgrade'=>false,'rollback'=>false];
        if (in_array($job['state']??null,['queued','running'],true)) return $actions;
        try {$mode=$this->engineMode();}
        catch (Throwable $e) {return $actions;}
        foreach (array_keys($actions) as $action) {
            try {
                $this->installer->engineChangePlan($action);
                $actions[$action]=true;
            } catch (Throwable $e) { /* The action is unavailable for this engine. */ }
        }
        return $actions;
    }

    public function status(bool $showEngineActions=true): array
    {
        $job=$this->locked(fn()=>$this->reconcile($this->read()));
        $availability=$this->installer->availability();
        if (NfqwsPlatform::current()==='keenetic-entware' && $availability['code']==='unsupported_abi')
            return ['available'=>$availability,'installed'=>['installed'=>false,'version'=>null],'version'=>'','external_detected'=>is_file('/opt/etc/init.d/S50smartdns'),'job'=>self::publicJob($job)];
        $result=['available'=>$availability,'installed'=>$this->installer->installed(),'version'=>$this->installer->artifact()['version'],
            'external_detected'=>NfqwsPlatform::native()?is_file('/etc/config/smartdns'):is_file('/opt/etc/init.d/S50smartdns')||is_file('/opt/etc/smartdns/smartdns.conf'),'job'=>self::publicJob($job)];
        if ($showEngineActions && AsusSmartDnsInstaller::supportsEngineChange()) {
            $mode=null;$result['engine_actions']=$this->engineActions($job,$mode);
            if ($mode==='active') $result['engine_active']=true;
        }
        return $result;
    }

    private function changeStoppedEngine(string $id,array $job): void
    {
        $action=$job['action'];$plan=$job['engine'];
        if ($this->installer->engineChangePlan($action)!==$plan) throw new RuntimeException('engine_changed');
        if ($this->engineMode()!=='stopped') throw new RuntimeException('engine_requires_stopped');
        if ($action==='upgrade') {
            $this->installer->cleanupStages($id);
            $this->installer->stageCatalogBundle($id);
        }
        require_once __DIR__.'/import-store.php';
        $imports=$this->deps['engine_import_store']??new AsusImportStore();
        $imports->locked(function()use($id,$action,$plan,$imports) {
            if (in_array($imports->state()['current']['state']??null,['prepared','committing','undoing','restore_required'],true)) throw new RuntimeException('busy');
            $this->requireStoppedEngine(false);
            $this->installer->selectStoppedEngine($id,$action,$plan,function()use($id) {
                $this->requireStoppedEngine(true);
                $this->locked(function()use($id) {
                    $current=$this->read();
                    if (($current['id']??null)!==$id || $current['state']!=='running') throw new RuntimeException('invalid_state');
                    $current['selecting']=true;
                    $this->write($current);
                });
            });
        });
    }

    public function work(string $id): void
    {
        $job=$this->locked(function()use($id){$job=$this->read();if(($job['id']??null)!==$id||$job['state']!=='queued')throw new RuntimeException('invalid_state');
            $job['state']='running';$job['identity']=AsusDpiRuntime::identity(getmypid());if($job['identity']===null)throw new RuntimeException('unsupported_runtime');$this->write($job);return $job;});
        $lease=null;$state='failed';$code='failed';
        try{require_once __DIR__.'/update-guard.php';
            $takeLease=$this->deps['lease']??null;
            if ($takeLease===null) $takeLease=[new AsusUpdateGuard(new AsusUpdateStore()),'mutationLease'];
            $deadline=self::uptime()+1;
            // Page reload/status polling briefly holds the updater journal.
            // Retry only lease acquisition, never replay the installation.
            do{try{$lease=$takeLease();break;}
                catch(RuntimeException $e){if($e->getMessage()!=='busy'||self::uptime()>=$deadline)throw $e;usleep(10000);}
            }while(true);
            if (($job['mode']??null)==='active') {
                if ($this->engineMode()!=='active' || $this->installer->engineChangePlan($job['action'])!==$job['engine']) {
                    throw new RuntimeException('engine_changed');
                }
                $runtime=new AsusSmartDnsEngineTransitionRuntime(new AsusSmartDnsStore(),$this->installer);
                $result=$runtime->controller()->start($id,$job['action']);
                if ($result['state']!=='committed') {
                    throw new RuntimeException($result['state']==='restored'?'engine_previous_restored':'engine_restore_required');
                }
            } elseif (isset($job['action'])) $this->changeStoppedEngine($id,$job);
            else {
                require_once __DIR__.'/smartdns-engine-transition-runtime.php';
                if (AsusSmartDnsEngineTransitionRuntime::pending()) throw new RuntimeException('busy');
                $this->installer->install($id);
            }
            $state='completed';$code=null;}
        catch(Throwable $e){$code=AsusSmartDnsInstaller::code($e->getMessage());}
        finally{if(is_resource($lease)){flock($lease,LOCK_UN);fclose($lease);}}
        $this->locked(function()use($id,$state,$code){$job=$this->read();if(($job['id']??null)===$id&&$job['state']==='running'){$job['state']=$state;$job['code']=$code;$this->write($job);}});
    }
}
final class AsusSmartDnsApi
{
    private const ACTIONS=['smartdnsinstall'=>'install','smartdnsengineupgrade'=>'upgrade','smartdnsenginerollback'=>'rollback'];
    public static function validate(array $post): void
    {
        $cmd=$post['cmd']??null;
        if (!is_string($cmd)) throw new RuntimeException('invalid_request');
        $action=self::ACTIONS[$cmd]??null;
        if ($action===null && $cmd!=='smartdnsstatus') throw new RuntimeException('invalid_request');
        $expected=$action!==null?['cmd','csrf_token','request_id','consent']:['cmd','csrf_token'];$keys=array_keys($post);sort($keys);sort($expected);if($keys!==$expected)throw new RuntimeException('invalid_request');
        foreach($post as $v)if(!is_string($v))throw new RuntimeException('invalid_request');
        if($action!==null){if(!preg_match('/^[a-f0-9]{32}$/D',$post['request_id']))throw new RuntimeException('invalid_request');if($post['consent']!==$action)throw new RuntimeException('consent_required');}
    }
    public static function dispatch(array $post,bool $showEngineActions=true): array
    {
        self::validate($post);
        $jobs=new AsusSmartDnsJobs();$action=self::ACTIONS[$post['cmd']]??null;
        return $action===null?$jobs->status($showEngineActions):['job'=>$jobs->start($post['request_id'],$action)];
    }
}
