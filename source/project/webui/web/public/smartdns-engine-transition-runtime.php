<?php
require_once __DIR__.'/smartdns-lifecycle.php';
require_once __DIR__.'/smartdns-engine-transition.php';

/** Use the existing guarded DNS lifecycle for one module operation. */
final class AsusSmartDnsEngineTransitionRuntime
{
    private AsusSmartDnsNativeBackend $backend;
    private AsusSmartDnsLifecycle $lifecycle;

    public function __construct(private AsusSmartDnsStore $store,private AsusSmartDnsInstaller $installer)
    {
        $backend=AsusSmartDnsNativeBackend::create($store,$installer);
        if (!$backend instanceof AsusSmartDnsNativeBackend) throw new RuntimeException('unsupported_runtime');
        $this->backend=$backend;
        $this->lifecycle=new AsusSmartDnsLifecycle($store,$this->backend,$installer);
    }

    public function controller(): AsusSmartDnsEngineTransition
    {
        return new AsusSmartDnsEngineTransition(new AsusSmartDnsEngineTransitionJournal($this->installer->directory()),[
            'observe'=>[$this,'observe'],
            'plan'=>[$this->installer,'engineChangePlan'],
            'stage'=>[$this,'stage'],
            'quiesce'=>[$this,'quiesce'],
            'select'=>[$this->installer,'selectStoppedEngine'],
            'rebind'=>[$this->store,'compareIntent'],
            'resume'=>[$this->lifecycle,'resumeForEngineTransition'],
            'stockProof'=>[$this,'stockProof'],
            'activeProof'=>[$this->backend,'engineResponseHealthy'],
            'admit'=>[$this,'admit'],
            'beforeRecovery'=>[$this,'beforeRecovery'],
            'persist'=>[$this,'persist'],
        ]);
    }

    public static function pending(): bool
    {
        $alias='/opt/lib/nfqws2-asus/smartdns-engine/engine-transition.json';
        if ((!file_exists($alias) && !is_link($alias)) || !AsusSmartDnsInstaller::supportsEngineChange()) return false;
        $root=AsusDpiStore::optPath('/lib/nfqws2-asus/smartdns-engine');
        return (new AsusSmartDnsEngineTransition(new AsusSmartDnsEngineTransitionJournal($root),[]))->pending();
    }

    public static function terminalResult(string $id): ?array
    {
        $alias='/opt/lib/nfqws2-asus/smartdns-engine/engine-transition.json';
        if ((!file_exists($alias) && !is_link($alias)) || !AsusSmartDnsInstaller::supportsEngineChange()) return null;
        $root=AsusDpiStore::optPath('/lib/nfqws2-asus/smartdns-engine');
        return (new AsusSmartDnsEngineTransition(new AsusSmartDnsEngineTransitionJournal($root),[]))->terminalResult($id);
    }

    public function activeReady(): bool
    {
        if (!AsusSmartDnsNativeBackend::pilotEnabled() || ($this->backend->state()['schema']??null)!=='2') return false;
        $view=$this->observe();$job=$view['job'];$intent=$view['intent'];
        return $view['active'] && ($job['state']??null)==='confirmed' &&
            ($intent['source_request_id']??null)===$job['request_id'] && ($intent['profile_hash']??null)===$job['profile_hash'] &&
            ($intent['engine_sha']??null)===$view['engine'] && $this->backend->healthy() && $this->backend->forwarding()==='managed';
    }

    public function admit(callable $save): void
    {
        require_once __DIR__.'/import-store.php';
        $imports=new AsusImportStore();
        $imports->locked(function()use($save,$imports):void {
            if (in_array($imports->state()['current']['state']??null,['prepared','committing','undoing','restore_required'],true)) {
                throw new RuntimeException('busy');
            }
            $save();
        });
    }

    public function beforeRecovery(array $record): void
    {
        $native=$this->backend->state();
        $boot=trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id'));
        if ($native===null || $native['boot_id']===$boot) return;
        $original=$record['original_intent'];
        $job=$this->store->transaction();
        $owned=[$original['source_request_id'],$record['target_ids']['apply'],$record['restore_ids']['apply']];
        $jobId=$job['request_id']??null;
        $validationIds=[$record['target_ids']['validation'],$record['restore_ids']['validation']];
        if ($record['prior_restore_job']!==null) $validationIds[]=$record['prior_restore_job'];
        if (!in_array($native['request_id'],$owned,true) ||
            ($jobId!==$native['request_id'] && ($native['phase']!=='rolled_back' || !in_array($jobId,$validationIds,true))) ||
            ($job['profile_hash']??null)!==$original['profile_hash'] || $native['profile_hash']!==$original['profile_hash']) {
            throw new RuntimeException('stale_state');
        }
        $intent=$this->store->intent();
        $target=array_replace($original,['engine_sha'=>$record['target']]);
        $known=[$original,$target,array_replace($target,['source_request_id'=>$record['target_ids']['apply']]),
            array_replace($original,['source_request_id'=>$record['restore_ids']['apply']])];
        if (!in_array($intent,$known,true)) {
            throw new RuntimeException('stale_state');
        }
        if ($native['phase']==='rolled_back') {
            if (!$this->stockProof()) throw new RuntimeException('dns_unconfirmed');
            (new AsusSmartDnsConfigJobs($this->store,$this->backend))->reconcile();
            return;
        }
        $cold=$this->backend->coldStock();
        if ($cold===null) throw new RuntimeException('dns_restore_failed');
        $this->store->settleColdStock($cold,$intent);
        $after=$this->store->intent();
        if ($after!==null && !in_array($after,$known,true)) throw new RuntimeException('stale_state');
        $this->store->compareIntent($after,$original);
    }

    public function observe(): array
    {
        $engine=$this->installer->installedArtifact();
        $view=$this->store->view();
        $job=$view['job'];
        $intent=$this->store->intent();
        $native=$this->backend->state();
        $route=$this->backend->forwarding();
        if ($engine===null || $route==='unknown' || $this->backend->liveBusy() ||
            in_array($view['live_operation']['state']??null,['validating','preview_ready','applying','conflict'],true)) {
            throw new RuntimeException('stale_state');
        }
        if ($view['active']!==null && ($view['active']['profile_hash']!==($job['profile_hash']??null) ||
            $view['active']['profile_hash']!==($intent['profile_hash']??null))) throw new RuntimeException('stale_state');
        $active=$view['active']!==null || $route==='managed' || in_array($native['phase']??null,['confirmed','awaiting_confirmation'],true);
        if ($active && ($native['request_id']??null)!==($job['request_id']??null)) throw new RuntimeException('stale_state');
        return [
            'engine'=>$engine['sha256'],
            'job'=>$job===null?null:array_intersect_key($job,array_flip(['request_id','state','profile_hash'])),
            'intent'=>$intent,
            'active'=>$active,
        ];
    }

    public function stage(string $id,string $action): void
    {
        $this->installer->engineChangePlan($action);
        $catalog=$this->installer->artifact();
        $target=$action==='upgrade'?$this->installer->stageCatalogBundle($id):$catalog['previous'];
        $this->syncBundle($target);
    }

    private static function syncPath(string $path): void
    {
        clearstatcache(true,$path);$named=@lstat($path);
        if (!$named || $named['uid']!==0 || !in_array($named['mode']&0170000,[0100000,0040000],true) || !function_exists('fsync')) {
            throw new RuntimeException('storage_unavailable');
        }
        $handle=@fopen($path,'rbe');
        if (!$handle) throw new RuntimeException('storage_unavailable');
        try {
            $held=fstat($handle);
            if (!$held || $held['dev']!==$named['dev'] || $held['ino']!==$named['ino'] || !@fsync($handle)) {
                throw new RuntimeException('storage_unavailable');
            }
        } finally {fclose($handle);}
    }

    private function syncBundle(array $target): void
    {
        $root=$this->installer->directory();$bundle=$root.'/'.$target['sha256'];
        foreach ($target['files'] as $name=>$file) {
            $path=$bundle.'/'.$name;
            if (@hash_file('sha256',$path)!==$file['sha256']) throw new RuntimeException('engine_changed');
            self::syncPath($path);
        }
        foreach ([$bundle.'/lib',$bundle,$root] as $path) self::syncPath($path);
    }

    public function persist(string $engine,string $profileHash,string $request): void
    {
        $bundle=$this->installer->installedArtifact();
        $intent=$this->store->intent();
        if (($bundle['sha256']??null)!==$engine || ($intent['engine_sha']??null)!==$engine ||
            ($intent['profile_hash']??null)!==$profileHash || ($intent['source_request_id']??null)!==$request) {
            throw new RuntimeException('stale_state');
        }
        $this->syncBundle($bundle);
        $this->backend->syncConfirmedEngineState($request,$profileHash);
        $directory=$this->store->directory(false);
        if ($directory===null) throw new RuntimeException('storage_unavailable');
        self::syncPath($directory);
        if ($this->store->intent()!==$intent || ($this->installer->installedArtifact()['sha256']??null)!==$engine) {
            throw new RuntimeException('stale_state');
        }
    }

    public function stockProof(): bool
    {
        $state=$this->backend->state();
        if (($state['phase']??null)==='rolled_back') $this->backend->awaitStockRelease($state['request_id']);
        return $this->backend->resumeStockHealthy($this->backend->baseline()['hash']);
    }

    public function quiesce(string $requestId): void
    {
        $view=$this->observe();
        $job=$view['job'];
        if (($job['request_id']??null)!==$requestId) throw new RuntimeException('stale_state');
        if (in_array($job['state'],['rolled_back','failed'],true) && !$view['active']) return;
        if ($job['state']==='confirmed') {
            $status=$this->lifecycle->stop('upgrade');
        } elseif ($job['state']==='awaiting_confirmation') {
            $status=(new AsusSmartDnsConnection($this->store,$this->backend->dependencies()))->rollback($requestId);
        } else {
            throw new RuntimeException('busy');
        }
        if ($status['state']!=='rolled_back') throw new RuntimeException('dns_restore_failed');
        $this->backend->awaitStockRelease($requestId);
    }
}
