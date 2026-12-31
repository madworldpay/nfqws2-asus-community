<?php
require_once __DIR__.'/smartdns-config-jobs.php';

/** Root package/boot operations. Callers own the ordinary or updater lease. */
final class AsusSmartDnsLifecycle
{
    private const PACKAGE_RESTORE_WAIT_SECONDS = 26;
    private NfqwsSmartDnsBackend $backend;
    private AsusSmartDnsInstaller $installer;
    public function __construct(private AsusSmartDnsStore $store,?NfqwsSmartDnsBackend $backend=null,?AsusSmartDnsInstaller $installer=null,private array $deps=[])
    {
        $this->installer=$installer??new AsusSmartDnsInstaller();
        $this->backend=$backend??AsusSmartDnsNativeBackend::create($store,$this->installer);
    }
    public function remember(): void
    {
        $active=$this->store->active();$job=$this->store->transaction();
        if ($active===null || ($job['state']??null)!=='confirmed') throw new RuntimeException('invalid_state');
        $digest=isset($this->deps['digest'])?($this->deps['digest'])():($this->installer->installedArtifact()['sha256']??null);
        if ($digest===null) throw new RuntimeException('not_installed');
        $this->store->saveIntent(['schema_version'=>1,'profile'=>$active['profile'],'profile_hash'=>$active['profile_hash'],'engine_sha'=>$digest,'source_request_id'=>$job['request_id']]);
    }
    public function stop(string $mode,?float $applyDeadline=null): array
    {
        if (!in_array($mode,['upgrade','remove'],true)) throw new RuntimeException('invalid_request');
        $jobs=new AsusSmartDnsConfigJobs($this->store,$this->backend,$this->deps['jobs_deps']??[]);
        $status=isset($this->deps['reconcile'])?($this->deps['reconcile'])():$jobs->reconcile();
        $blocked=isset($this->deps['blocked'])?($this->deps['blocked'])():$jobs->blocksUpdate();
        $job=$this->store->transaction();
        if ($blocked) {
            if ($mode!=='remove') throw new RuntimeException('busy');
            $status=$this->recoverPackageConflict($jobs,$job);
        } elseif ($this->store->active()!==null) {
            if ($mode==='upgrade') $this->repairForUpgrade($job,false);
            $this->remember();
            $status=$this->rollback($job,$mode==='upgrade'?$applyDeadline:null);
        }
        if ($mode==='upgrade') $this->verifyUpgradeDns();
        if ($mode==='remove') $this->store->saveIntent(null);
        return $status;
    }
    /** Explicit standalone recovery. Caller holds the package mutation lease. */
    public function recoverForPackage(): array
    {
        $jobs=new AsusSmartDnsConfigJobs($this->store,$this->backend,$this->deps['jobs_deps']??[]);
        $status=$jobs->reconcile();
        // The signed standalone installer can be the first code with this
        // repair on a router whose older panel refuses to prepare the update.
        if (($status['state']??null)==='preview_ready' && $this->backend instanceof AsusSmartDnsNativeBackend) {
            $ticket=$jobs->preparedRollbackId();
            if ($ticket!==null) {
                $this->backend->finishPreparation($ticket);
                $status=$jobs->reconcile();
            }
        }
        return $jobs->blocksUpdate()?$this->recoverPackageConflict($jobs,$this->store->transaction()):$status;
    }

    private function recoverPackageConflict(AsusSmartDnsConfigJobs $jobs,?array $job): array
    {
        if (!in_array($job['state']??null,['rolling_back','conflict'],true) ||
            !$this->backend instanceof AsusSmartDnsNativeBackend)
            throw new RuntimeException('busy');
        $deadline=hrtime(true)+self::PACKAGE_RESTORE_WAIT_SECONDS*1000000000;
        while (($mode=$this->backend->packageRecoveryMode($job))==='observe') {
            if (hrtime(true)>=$deadline) throw new RuntimeException('busy');
            if (isset($this->deps['package_restore_pause'])) ($this->deps['package_restore_pause'])();
            else usleep(100000);
        }
        if ($mode==='previous_boot') {
            $this->recoverColdStock($this->backend,$this->store->intent()===null);
            $status=$jobs->reconcile();
        } elseif ($mode==='current_boot') {
            $status=$this->rollback($job);
        } elseif ($mode==='restored') {
            $this->backend->verifyPackageStock($job);
            $status=$jobs->reconcile();
        } else {
            throw new RuntimeException('busy');
        }
        if ($status['state']!=='rolled_back') throw new RuntimeException('dns_restore_failed');
        if ($jobs->blocksUpdate()) throw new RuntimeException('busy');
        return $status;
    }

    private function rollback(array $job,?float $applyDeadline=null): array
    {
        if (isset($this->deps['rollback'])) {
            $status=($this->deps['rollback'])($job['request_id']);
        } else {
            $dependencies=$this->backend->dependencies();
            if ($applyDeadline!==null && $this->backend instanceof AsusSmartDnsNativeBackend &&
                NfqwsPlatform::current()==='asus-entware' && PHP_INT_SIZE===8 && php_uname('m')==='aarch64') {
                $dependencies['restore']=fn(array $native,array $snapshot): bool =>
                    $this->backend->restore($native,$snapshot,$applyDeadline);
            }
            $status=(new AsusSmartDnsConnection($this->store,$dependencies))->rollback($job['request_id']);
        }
        if ($status['state']!=='rolled_back') throw new RuntimeException('dns_restore_failed');
        return $status;
    }
    /** Recheck the current dnsmasq inputs immediately before the package transaction. */
    public function verifyUpgradeDns(): void
    {
        if (!($this->backend instanceof AsusSmartDnsNativeBackend && NfqwsPlatform::current()==='asus-entware') &&
            !($this->backend instanceof NfqwsOpenWrtSmartDnsBackend && NfqwsPlatform::native())) return;
        $intent=$this->store->intent();$job=$this->store->transaction();
        if ($intent===null || ($job['state']??null)!=='rolled_back' ||
            ($job['request_id']??null)!==$intent['source_request_id'] ||
            ($job['profile_hash']??null)!==$intent['profile_hash'] ||
            ($job['boot']??null)!==trim((string)file_get_contents('/proc/sys/kernel/random/boot_id'))) return;
        $this->repairForUpgrade($job,true);
    }
    private function repairForUpgrade(?array $job,bool $restored): void
    {
        if (!is_string($job['backup_id']??null)) return;
        try {
            if ($this->backend instanceof NfqwsOpenWrtSmartDnsBackend && NfqwsPlatform::native()) {
                $this->backend->repairUpgradeIncludes($job,$restored);
            } elseif ($this->backend instanceof AsusSmartDnsNativeBackend && NfqwsPlatform::current()==='asus-entware') {
                $snapshot=$this->store->snapshot($job['backup_id']);
                $fingerprints=$snapshot['baseline']['fingerprints']['dns_includes']??null;
                if (!is_array($fingerprints)) return;
                $this->backend->repairUpgradeIncludes($job,$fingerprints,$restored);
            } else return;
        }
        catch (RuntimeException $e) {
            if (in_array($e->getMessage(),['existing_dns_rules','stale_baseline','unsafe_panel_file'],true))
                throw new RuntimeException('dns_permissions_changed',0,$e);
            throw $e;
        }
        if ($this->store->transaction()!==$job) throw new RuntimeException('stale_baseline');
    }
    /** A validator briefly owns the journal while publishing its result. Only
     * retry this passive read; never replay a DNS switch or confirmation. */
    private static function readStatus(callable $reader,int|float $end): array
    {
        do {
            try { return $reader(); }
            catch (RuntimeException $error) {
                if ($error->getMessage()!=='busy' || hrtime(true)>=$end) throw $error;
                usleep(100000);
            }
        } while (true);
    }

    private static function ownsIntent(array $job,array $intent): bool
    {
        return $job['profile_hash']===$intent['profile_hash'] &&
            ($job['request_id']===$intent['source_request_id'] ||
                (($job['profile_source']??null)==='confirmed' &&
                    ($job['source_request_id']??null)===$intent['source_request_id'] &&
                    ($job['engine_sha']??null)===$intent['engine_sha']));
    }
    /** A configuration-only preview is retryable only if this attempt proved
     * the exact consent-bound validation returned a real, negative DNS check. */
    private function unchangedDnsRefusal(array $refusal,array $intent,string $boot): bool
    {
        try {
            ['job'=>$job,'preview'=>$preview,'previous'=>$previous,'native'=>$native]=$refusal;
            if ($job===null || $job['state']!=='preview_ready' || ($job['boot']??null)!==$boot || $job['backup_id']!==null ||
                ($job['profile_source']??null)!=='confirmed' || !self::ownsIntent($job,$intent) ||
                $job['request_id']!==($preview['validation_request_id']??null) || $job['preview_id']!==$preview['id'] ||
                $job['baseline_hash']!==$preview['baseline_hash'] || !is_array($preview['checks']??null) ||
                ($job['checks']??null)!==$preview['checks']) return false;
            if (($native!==null && ($native['phase']!=='rolled_back' || $native['profile_hash']!==$intent['profile_hash'])) ||
                ($previous!==null && (!self::ownsIntent($previous,$intent) ||
                    !in_array($previous['state'],['rolled_back','preview_ready','failed'],true) ||
                    ($this->store->receipt($previous['request_id'])['job']??null)!==$previous)) ||
                ($previous===null && $native!==null) ||
                (($previous['state']??null)==='rolled_back' && $native!==null && $native['request_id']!==$previous['request_id'])) return false;
            $checks=$preview['checks'];$check=$checks[0]??[];
            if (count($checks)!==1 || ($check['stage']??null)!=='profile' || ($check['name']??null)!=='example.com' ||
                ($check['ok']??null)!==false || !array_key_exists('server_id',$check) || $check['server_id']!==null ||
                !array_key_exists('transport',$check) || !in_array($check['transport'],[null,'udp'],true) ||
                ($check['answers']??null)!==[] || !in_array($check['code']??null,[null,'no_address'],true)) return false;
            $view=$this->store->view();
            return $this->store->intent()===$intent && ($this->installer->installedArtifact()['sha256']??null)===$intent['engine_sha'] &&
                $this->backend->state()===$native && $view['job']===$job && $view['active']===null &&
                !in_array($view['live_operation']['state']??null,['validating','applying','conflict'],true) &&
                $this->store->preview($preview['id'])===$preview;
        } catch (Throwable $e) {return false;}
    }
    private function bootPause(int $attempt): void
    {
        if (isset($this->deps['boot_pause'])) ($this->deps['boot_pause'])($attempt*2);
        else sleep($attempt*2);
    }
    /** One bounded, private latest outcome, with no profile or resolver data. */
    private function recordBoot(int $attempt,string $boot,array $result,array $intent,bool $terminal): void
    {
        $root=$this->store->directory(false);
        if ($root===null) throw new RuntimeException('storage_unavailable');
        $owner=lstat($root)['uid'];$path=$root.'/boot-status.json';clearstatcache(true,$path);$before=@lstat($path);
        $valid=static fn($s)=>$s===false || (($s['mode']&0170000)===0100000 && $s['uid']===$owner && $s['nlink']===1 && ($s['mode']&0777)===0600 && $s['size']<=4096);
        if (!$valid($before)) throw new RuntimeException('invalid_state');
        $state=$result['state']??'failed';$code=$result['code']??null;
        if (!in_array($state,['starting','idle','validating','preview_ready','applying','awaiting_confirmation','confirmed','rolling_back','rolled_back','failed','conflict','action_required'],true)) $state='failed';
        if ($code!==null && (!is_string($code) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$code))) $code='unavailable';
        $uptime=(float)explode(' ',file_get_contents('/proc/uptime'))[0];
        $raw=json_encode([
            'attempt'=>$attempt,'state'=>$state,'code'=>$code,'boot'=>$boot,'recorded_uptime'=>$uptime,
            // Standalone diagnostics must not match an old updater's global receipt lookup.
            'consent_receipt'=>AsusSmartDnsStore::resumeReceipt($intent),'terminal'=>$terminal,
        ],JSON_THROW_ON_ERROR)."\n";
        $tmp=$root.'/.boot-'.bin2hex(random_bytes(12));$mask=umask(0077);
        try {$file=@fopen($tmp,'xb');}finally {umask($mask);}
        if (!is_resource($file)) throw new RuntimeException('storage_unavailable');
        try {
            if (fwrite($file,$raw)!==strlen($raw) || !fflush($file) || function_exists('fsync') && !fsync($file)) throw new RuntimeException('storage_unavailable');
            fclose($file);$file=null;clearstatcache(true,$path);$after=@lstat($path);
            if (!$valid($after) || ($before===false)!==($after===false)) throw new RuntimeException('invalid_state');
            if ($before!==false) foreach (['dev','ino','size','mtime','ctime'] as $key) if ($before[$key]!==$after[$key]) throw new RuntimeException('invalid_state');
            if (!@rename($tmp,$path)) throw new RuntimeException('storage_unavailable');
        } finally {if (is_resource($file)) fclose($file);if (is_file($tmp)) unlink($tmp);}
    }
    /**
     * A DNS helper may recreate an approved data include with wider permissions
     * on each boot. Only a pinned, still enabled profile can authorize repair.
     * Always re-run the native stock proof, even when the repair succeeds.
     */
    private function repairColdPermissions(AsusSmartDnsNativeBackend $backend,array $prior,array $job,array $intent): void
    {
        if (NfqwsPlatform::current()!=='asus-entware' || !is_string($job['backup_id']??null) ||
            !in_array($prior['phase'],['confirmed','rolled_back'],true) ||
            !in_array($job['state'],['confirmed','rolled_back'],true) ||
            $prior['profile_hash']!==$intent['profile_hash'] ||
            ($this->installer->installedArtifact()['sha256']??null)!==$intent['engine_sha']) return;
        $backup=$this->store->snapshot($job['backup_id']);
        $facts=$backup['baseline']['fingerprints']??null;
        $known=$facts['dns_includes']??null;
        if (!is_array($known) || !$known || !is_array($backup['candidate_profile']??null) ||
            AsusSmartDnsProfile::hash($backup['candidate_profile'])!==$intent['profile_hash'] ||
            hash('sha256',json_encode($facts,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES))!==$job['baseline_hash']) return;
        $authorize=function()use($backend,$prior,$intent,$job){
            $view=$this->store->view();
            $active=$view['active'];
            return $view['job']===$job && ($active===null || ($active['profile_hash']===$intent['profile_hash'] &&
                    $active['backup_id']===$job['backup_id'])) &&
                !in_array($view['live_operation']['state']??null,['validating','preview_ready','applying','conflict'],true) &&
                $this->store->intent()===$intent && $backend->state()===$prior &&
                !$backend->liveBusy() && $backend->forwarding()==='external';
        };
        if (!$authorize()) return;
        $baseline=$backend->baseline();
        if ($baseline['conflicts'] && !array_diff($baseline['conflicts'],
            ['native_fallback_unavailable','dns_processes_unavailable','dns_settings_unavailable','dns_sources_unavailable']))
            throw new RuntimeException('baseline_unavailable');
        if (($baseline['includes_need_repair']??false)!==true) return;
        $snapshot=$baseline['snapshot'];
        $current=$snapshot['fingerprints']['dns_includes']??null;
        if ($baseline['conflicts'] || str_contains($snapshot['hook']['value']??'','NFQWS2 SMARTDNS MANAGED') ||
            !is_array($current) || array_keys($known)!==array_keys($current)) throw new RuntimeException('dns_permissions_changed');
        // Paths, bytes and protected modes must all match the confirmed graph.
        // Inode and timestamps may change across boots, never during the repair.
        foreach ($current as $path=>$entry) {
            $saved=$known[$path];
            if (($saved['sha256']??null)!==$entry['sha256']) throw new RuntimeException('dns_permissions_changed');
            foreach (['mode','uid','gid','nlink','size'] as $field)
                if (($saved['file'][$field]??null)!==$entry['file'][$field]) throw new RuntimeException('dns_permissions_changed');
        }
        $backend->repairIncludes($snapshot,$authorize);
    }

    private function recoverColdStock(AsusSmartDnsNativeBackend $backend,bool $stockOnly): void
    {
        $prior=$backend->state();
        $intent=null;
        try {
            $receipt=$backend->coldStock();
        } catch (RuntimeException $error) {
            if ($stockOnly || $error->getMessage()!=='dns_restore_failed' || ($prior['schema']??null)!=='2') throw $error;
            $intent=$this->store->intent();
            $job=$this->store->transaction();
            if ($intent===null || $job===null || $job['request_id']!==$prior['request_id'] ||
                ($job['boot']??null)!==$prior['boot_id'] || !self::ownsIntent($job,$intent)) throw $error;
            $boot=trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id',false,null,0,65));
            if ($boot===$prior['boot_id'] ||
                !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$boot)) throw $error;
            $unchanged=fn()=>$this->store->intent()===$intent &&
                $this->store->transaction()===$job && $backend->state()===$prior;
            $permissionFailure=false;$permissionChecked=false;
            // dnsmasq and WAN resolver files can arrive late on this boot. The
            // native operation proves stock DNS before settling the old journal.
            for ($attempt=1;;$attempt++) {
                if (!$unchanged()) {
                    $this->recordBoot($attempt,$boot,['state'=>'failed','code'=>'stale_state'],$intent,true);
                    throw new RuntimeException('stale_state');
                }
                $retry=$attempt<4 && $error->getMessage()==='dns_restore_failed';
                if (!$retry && $permissionFailure && $error->getMessage()==='dns_restore_failed')
                    $error=new RuntimeException('dns_permissions_changed',0,$error);
                $this->recordBoot($attempt,$boot,['state'=>'failed','code'=>$error->getMessage()],$intent,!$retry);
                if (!$retry) throw $error;
                $this->bootPause($attempt);
                if (!$permissionChecked && $unchanged()) {
                    // Retry a late baseline within the original budget. Never repeat
                    // a write if another service has already reopened the file.
                    $permissionChecked=true;
                    try {$this->repairColdPermissions($backend,$prior,$job,$intent);}
                    catch (RuntimeException $e) {
                        $permissionChecked=$e->getMessage()!=='baseline_unavailable';
                        $permissionFailure=in_array($e->getMessage(),['dns_permissions_changed','existing_dns_rules','unsafe_panel_file'],true);
                    }
                }
                if (!$unchanged()) {
                    $this->recordBoot($attempt,$boot,['state'=>'failed','code'=>'stale_state'],$intent,true);
                    throw new RuntimeException('stale_state');
                }
                try {$receipt=$backend->coldStock();break;}
                catch (RuntimeException $next) {$error=$next;}
            }
        }
        if ($stockOnly && ($receipt===null || $this->store->intent()!==null)) throw new RuntimeException('stale_state');
        if ($receipt!==null && (!$stockOnly || $this->store->directory(false)!==null))
            $this->store->settleColdStock($receipt,$intent);
    }

    /** Boot callers hold the mutation lease and, when there is a store, one
     * resume mutex. Native-only recovery still holds the exact JFFS locks. */
    public function resumeBoot(bool $stockOnly=false): array
    {
        if ($this->backend instanceof AsusSmartDnsNativeBackend) $this->recoverColdStock($this->backend,$stockOnly);
        if ($stockOnly) return ['state'=>'idle','code'=>null];
        $intent=$this->store->intent();
        if ($intent===null) return ['state'=>'idle','code'=>null];
        $boot=trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id',false,null,0,65));
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$boot)) throw new RuntimeException('invalid_state');
        $origin=$this->store->transaction();$native=$this->backend->state();$active=$this->store->active();
        if ($active!==null && $active['profile_hash']!==$intent['profile_hash']) return ['state'=>'action_required','code'=>'stale_state'];
        $oldRestore=$origin!==null && $native!==null && in_array($origin['state'],['confirmed','conflict'],true)
            && self::ownsIntent($origin,$intent)
            && ($origin['boot']??null)!==$boot && ($origin['boot']??null)===$native['boot_id']
            && $native['request_id']===$origin['request_id'] && $native['profile_hash']===$intent['profile_hash'];
        // Reuse the existing native boot budget: four attempts, waits 2/4/6s.
        // Every operation inside resume has its own bounded deadline.
        $dnsRetry=null;
        for ($attempt=1;$attempt<=4;$attempt++) {
            if ($this->store->intent()!==$intent) return ['state'=>'action_required','code'=>'stale_state'];
            $this->recordBoot($attempt,$boot,['state'=>'starting','code'=>null],$intent,false);
            $error=null;$refusal=is_callable([$this->backend,'resumeStockHealthy'])?[]:null;
            try {$result=$this->resumeAttempt($refusal,$dnsRetry);}
            catch (Throwable $e) {$error=$e;$result=['state'=>'failed','code'=>$e->getMessage()];}
            $outcome=$result;
            if (($result['state']??null)==='conflict' && method_exists($this->backend,'restoreFailure') && $this->backend->restoreFailure()==='dns_restart_failed') $outcome['code']='dns_restart_failed';
            $retry=false;$paused=false;
            if ($attempt<4 && $dnsRetry===null && $this->store->intent()===$intent) {
                $job=$this->store->transaction();$current=$this->backend->state();
                // This is a retry of restoring the consent-bound previous boot,
                // never of a new DNS switch. Inspect the native outcome because
                // rollback's conservative public fallback is hook_conflict.
                if ($error===null && $oldRestore && ($result['state']??null)==='conflict'
                    && ($job['request_id']??null)===$origin['request_id'] && ($job['boot']??null)===$origin['boot']
                    && ($job['profile_hash']??null)===$intent['profile_hash']
                    && $current!==null && $current['request_id']===$native['request_id']
                    && $current['profile_hash']===$native['profile_hash'] && $current['boot_id']===$native['boot_id']
                    && $current['phase']==='conflict' && method_exists($this->backend,'restoreFailure')
                    && $this->backend->restoreFailure()==='dns_restart_failed') $retry=true;
                elseif (in_array($result['code']??null,['baseline_unavailable','stale_baseline'],true)
                    && in_array($result['state']??null,['failed','rolled_back'],true) && $this->store->active()===null) {
                    $priorNative=$current===null ? $native===null : $native!==null && $current['phase']==='rolled_back'
                        && $current['request_id']===$native['request_id'] && $current['profile_hash']===$native['profile_hash'] && $current['boot_id']===$native['boot_id'];
                    $priorJob=$job===null ? $origin===null : $job['profile_hash']===$intent['profile_hash']
                        && ((self::ownsIntent($job,$intent) && $job['state']==='rolled_back')
                            || (in_array($job['state'],['failed','preview_ready'],true) && $job['backup_id']===null
                                && ($job['profile_source']??null)==='confirmed' && ($job['source_request_id']??null)===$intent['source_request_id']
                                && ($job['engine_sha']??null)===$intent['engine_sha']));
                    $retry=$priorNative && $priorJob;
                }
                elseif ($error!==null && ($result['code']??null)==='dns_validation_failed' && $refusal &&
                    $this->unchangedDnsRefusal($refusal,$intent,$boot)) {
                    $this->bootPause($attempt);$paused=true;
                    $retry=$this->unchangedDnsRefusal($refusal,$intent,$boot) &&
                        $this->backend->resumeStockHealthy($refusal['preview']['baseline_hash']) &&
                        $this->unchangedDnsRefusal($refusal,$intent,$boot);
                    if ($retry) $dnsRetry=['job'=>$refusal['job'],'preview'=>$refusal['preview']];
                }
            }
            $this->recordBoot($attempt,$boot,$outcome,$intent,!$retry);
            if (!$retry) {if ($error!==null) throw $error;return $result;}
            if (!$paused) $this->bootPause($attempt);
        }
        throw new RuntimeException('invalid_state');
    }
    /** Resume only prior explicit consent, same engine, and a freshly tested profile. */
    public function resume(): array
    { return $this->resumeAttempt(); }

    /** Resume with operation IDs bound to the engine transaction journal. */
    public function resumeForEngineTransition(string $validationId,string $applyId): array
    {
        if ($validationId===$applyId || !preg_match('/^[a-f0-9]{32}$/D',$validationId) || !preg_match('/^[a-f0-9]{32}$/D',$applyId)) {
            throw new RuntimeException('invalid_request');
        }
        $refusal=null;
        return $this->resumeAttempt($refusal,null,['validation'=>$validationId,'apply'=>$applyId]);
    }

    private function resumeAttempt(?array &$refusal=null,?array $retry=null,?array $ids=null): array
    {
        $intent=$this->store->intent();
        if ($intent===null) return ['state'=>'idle','code'=>null];
        $installed=$this->installer->installedArtifact();
        if ($installed===null || !hash_equals($intent['engine_sha'],$installed['sha256'])) return ['state'=>'action_required','code'=>'engine_changed'];
        $job=$this->store->transaction();$connection=new AsusSmartDnsConnection($this->store,$this->backend->dependencies());
        if ($this->backend->healthy() && ($job['state']??null)==='confirmed') {
            if ($job['profile_hash']!==$intent['profile_hash']) return ['state'=>'action_required','code'=>'stale_state'];
            return match ($this->backend->forwarding()) {
                'managed'=>['state'=>'confirmed','code'=>null],
                'external'=>['state'=>'action_required','code'=>'routing_lost'],
                default=>['state'=>'action_required','code'=>'routing_unknown'],
            };
        }
        if ($job!==null && in_array($job['state'],['confirmed','conflict'],true)) {
            if (!self::ownsIntent($job,$intent)) return ['state'=>'action_required','code'=>'stale_state'];
            $restored=$connection->rollback($job['request_id']);
            if ($restored['state']!=='rolled_back') return $restored;
        }
        $jobs=new AsusSmartDnsConfigJobs($this->store,$this->backend,$this->deps['jobs_deps']??[]);$jobs->reconcile();
        if ($jobs->blocksUpdate() || $this->store->active()!==null) return ['state'=>'action_required','code'=>'busy'];
        $previous=$refusal===null?null:$this->store->transaction();
        $native=$refusal===null?null:$this->backend->state();
        // Saved consent is independent of an imported or unfinished draft.
        // Its journal binding is checked again at publication and application.
        $hash=$intent['profile_hash'];$id=$ids['validation']??bin2hex(random_bytes(16));
        if (isset($this->deps['validate'])) ($this->deps['validate'])($id,$hash,'confirmed',$retry);
        else $jobs->start($id,$hash,'confirmed',$retry);
        $end=hrtime(true)+155000000000;
        do {$status=self::readStatus(fn()=>$jobs->status(),$end);if ($status['request_id']!==$id || $status['state']!=='validating') break;usleep(100000);} while (hrtime(true)<$end);
        if ($status['request_id']!==$id) return ['state'=>'action_required','code'=>'stale_state'];
        if ($status['state']!=='preview_ready') return $status;
        $jobs->awaitValidationRelease($status['preview_id']);
        $preview=$this->store->preview($status['preview_id']);
        if ($refusal!==null && $preview['dns_answered']===false) {
            $refusal=['job'=>$this->store->transaction(),'preview'=>$preview,'previous'=>$previous,'native'=>$native];
        }
        $applied=$connection->apply($ids['apply']??bin2hex(random_bytes(16)),$preview['id'],$hash,$preview['baseline_hash'],'confirmed');
        if ($applied['state']!=='awaiting_confirmation') return $applied;
        $confirmed=$connection->confirm($applied['request_id']);
        if ($confirmed['state']==='confirmed') $this->remember();
        return $confirmed;
    }
}
