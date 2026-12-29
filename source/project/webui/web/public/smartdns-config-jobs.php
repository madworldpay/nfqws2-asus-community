<?php
require_once __DIR__.'/smartdns-native.php';
require_once __DIR__.'/update-guard.php';

/** Read-only projection is separate from durable, lease-protected reconciliation. */
final class AsusSmartDnsConfigJobs
{
    private const LAUNCH_RECEIPT='launch.receipt';
    private const LAUNCH_GRACE=10;
    private const RECEIPT_IDENTITY=['dev'=>true,'ino'=>true,'mode'=>true,'uid'=>true,'gid'=>true,'nlink'=>true,
        'size'=>true,'mtime'=>true,'ctime'=>true];
    private NfqwsSmartDnsBackend $backend;
    private int $owner;
    public function __construct(private AsusSmartDnsStore $store,?NfqwsSmartDnsBackend $backend=null,private array $deps=[])
    { $this->backend=$backend??AsusSmartDnsNativeBackend::create($store,new AsusSmartDnsInstaller());$this->owner=$deps['owner']??0; }
    private function now(): float
    { return isset($this->deps['uptime'])?($this->deps['uptime'])():(float)explode(' ',file_get_contents('/proc/uptime'))[0]; }
    private function native(): ?array
    { return isset($this->deps['native'])?($this->deps['native'])():$this->backend->state(); }
    private function healthy(): bool
    { return isset($this->deps['healthy'])?($this->deps['healthy'])()===true:$this->backend->healthy(); }
    private function nativeCode(string $id): ?string
    { return isset($this->deps['native_code'])?($this->deps['native_code'])($id):$this->backend->lastCode($id); }
    private function privateDirectory(string $path,bool $create=false): void
    {
        if ($create && !file_exists($path)) {
            $mask=umask(0077);try {$ok=@mkdir($path,0700);}finally {umask($mask);}
            if (!$ok) throw new RuntimeException('storage_unavailable');
        }
        clearstatcache(true,$path);$s=@lstat($path);
        if (!$s || ($s['mode']&0170000)!==0040000 || $s['uid']!==$this->owner || ($s['mode']&0777)!==0700) throw new RuntimeException('invalid_state');
    }
    private function launch(string $id,string $run,bool $bootStandby=false): void
    {
        if (isset($this->deps['launch'])) {($this->deps['launch'])($id,$bootStandby);return;}
        $bb=AsusDpiRuntime::busybox();
        $environment=['PATH'=>'/opt/bin:/usr/bin:/bin','LANG'=>'C'];
        // The fixed native guard and worker keep their original argv. The HTTP
        // and live validator paths cannot supply this private launch value.
        if ($bootStandby) $environment['NFQWS2_SMARTDNS_BOOT_RETRY']=$id;
        $p=@proc_open([$bb,'start-stop-daemon','-S','-b','-p',$run.'/guard-launch.pid','-x','/bin/sh','--',NfqwsPlatform::translate('/opt/lib/nfqws2-asus/smartdns/config-worker.sh'),$id],
            [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes,'/',$environment);
        if (!is_resource($p) || proc_close($p)!==0) throw new RuntimeException('launch_failed');
    }
    /** Publish the protected launch identity before the store records validating. */
    private function reserveLiveLaunch(string $run,array $operation): void
    {
        $publisher=AsusDpiRuntime::identity(getmypid());
        if ($publisher===null || $publisher['boot_id']!==$operation['boot']) throw new RuntimeException('launch_failed');
        $deadline=number_format($this->now()+self::LAUNCH_GRACE,3,'.','');
        $record=implode("\t",['1',$operation['request_id'],$operation['boot'],$publisher['pid'],$publisher['starttime'],
            $deadline,$operation['profile_hash'],$operation['active_profile_hash']])."\n";
        $mask=umask(0077);
        try {
            if (!@mkdir($run,0700)) throw new RuntimeException(file_exists($run)||is_link($run)?'request_conflict':'storage_unavailable');
            $file=@fopen($run.'/'.self::LAUNCH_RECEIPT,'xb');
        } finally {umask($mask);}
        if (!$file) throw new RuntimeException('storage_unavailable');
        try {
            if (fwrite($file,$record)!==strlen($record) || !fflush($file) || !fsync($file)) throw new RuntimeException('storage_unavailable');
        } finally {fclose($file);}
        foreach ([$run,dirname($run)] as $path) {
            $directory=@fopen($path,'r');
            if (!$directory) throw new RuntimeException('storage_unavailable');
            try {if (!fsync($directory)) throw new RuntimeException('storage_unavailable');}
            finally {fclose($directory);}
        }
    }

    /** Missing receipts are legacy; malformed or replaced receipts prove nothing. */
    private function observeLiveLaunch(string $run,array $job): ?array
    {
        $path=$run.'/'.self::LAUNCH_RECEIPT;
        clearstatcache(true,$path);$meta=@lstat($path);
        if (!$meta) return null;
        $unknown=['state'=>'unknown'];
        if (($meta['mode']&0177777)!==0100600 || $meta['uid']!==$this->owner || $meta['nlink']!==1 || $meta['size']>320) return $unknown;
        $stamp=array_intersect_key($meta,self::RECEIPT_IDENTITY);
        $file=@fopen($path,'rb');if (!$file) return $unknown;
        try {
            $raw=stream_get_contents($file,321);$held=fstat($file);
            clearstatcache(true,$path);$named=@lstat($path);
            if (!is_string($raw) || strlen($raw)!==$meta['size'] || !$held || !$named ||
                array_intersect_key($held,self::RECEIPT_IDENTITY)!==$stamp || array_intersect_key($named,self::RECEIPT_IDENTITY)!==$stamp) return $unknown;
        } finally {fclose($file);}
        $pattern='/\A1\t([a-f0-9]{32})\t([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\t'.
            '([1-9][0-9]{0,9})\t([1-9][0-9]{0,19})\t([0-9]{1,16}\.[0-9]{3})\t([a-f0-9]{64})\t([a-f0-9]{64})\n\z/';
        if (!preg_match($pattern,$raw,$fields)) return $unknown;
        [,$request,$boot,$pid,$start,$deadline,$profile,$active]=$fields;
        $currentBoot=trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id',false,null,0,65));
        if ($request!==$job['request_id'] || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$currentBoot) ||
            (float)$pid<2 || (float)$pid>2147483647 || (isset($job['profile_hash'],$job['active_profile_hash']) &&
                ($profile!==$job['profile_hash'] || $active!==$job['active_profile_hash']))) return $unknown;
        // A prior-boot publisher cannot own a process in this boot, even when
        // PID and start ticks coincide. This proof is only for run cleanup.
        if ($boot!==$currentBoot) return ['state'=>'prior_boot','stamp'=>$stamp,'raw'=>$raw];
        $now=$this->now();$deadline=(float)$deadline;
        if ($deadline>$now+self::LAUNCH_GRACE+0.001) return $unknown;
        $identity=AsusDpiRuntime::identity((int)$pid);
        if ($identity===null && is_dir('/proc/'.$pid)) return $unknown;
        $alive=$identity!==null && $identity['boot_id']===$boot && $identity['starttime']===$start;
        return ['state'=>$alive||$now<$deadline?'pending':'expired','stamp'=>$stamp,'raw'=>$raw];
    }

    private function retainedRuns(): array
    {
        $job=$this->store->transaction();$native=$this->native();$live=$this->store->liveOperation();
        return array_filter([$job['request_id']??null,$native['request_id']??null,$job['runtime_request_id']??null,
            $native['runtime_request_id']??null,$live['request_id']??null]);
    }

    /** Bounded cleanup only by a mutator; unknown files/owners are retained. */
    public function cleanup(): void
    {
        $root=$this->store->directory(false);if ($root===null || !file_exists($root.'/jobs')) return;
        $this->privateDirectory($root.'/jobs');$entries=@scandir($root.'/jobs');
        if (!is_array($entries) || count($entries)>130) throw new RuntimeException('output_limit');
        $keep=$this->retainedRuns();
        $eligible=[];
        foreach ($entries as $id) {
            if (!preg_match('/^[a-f0-9]{32}$/D',$id) || in_array($id,$keep,true)) continue;
            $path=$root.'/jobs/'.$id;
            try {$this->privateDirectory($path);}catch (Throwable $e) {continue;}
            $owner=$this->validationOwner(['request_id'=>$id]);
            $launch=$owner['launch']??null;
            if (!self::validationOwnerGone($owner) || ($launch!==null && !in_array($launch['state'],['expired','prior_boot'],true))) continue;
            $names=@scandir($path);if (!is_array($names) || count($names)>80) continue;
            $files=[];$dirs=[];$safe=true;
            foreach (array_diff($names,['.','..']) as $name) {
                if (preg_match('/^attempt-[1-9][0-9]{0,2}$/D',$name)) {
                    $child=$path.'/'.$name;
                    try {$this->privateDirectory($child);}catch (Throwable $e) {$safe=false;break;}
                    $children=@scandir($child);
                    if (!is_array($children) || array_diff($children,['.','..','candidate.conf','candidate.pid'])) {$safe=false;break;}
                    foreach (array_diff($children,['.','..']) as $file) $files[]=$child.'/'.$file;
                    $dirs[]=$child;continue;
                }
                if (!in_array($name,['guard','anchor','worker','done','outcome','.guard','.anchor','.outcome','runtime.conf','runtime.pid','engine.digest','live.intent','profile.json','guard-launch.pid','guardian-launch.pid',self::LAUNCH_RECEIPT],true)) {$safe=false;break;}
                $files[]=$path.'/'.$name;
            }
            foreach ($files as $file) {
                $s=@lstat($file);
                if (!$s || ($s['mode']&0170000)!==0100000 || $s['uid']!==$this->owner || ($s['mode']&0777)!==0600 || $s['nlink']!==1 || $s['size']>65536) {$safe=false;break;}
            }
            if ($safe) $eligible[]=['path'=>$path,'files'=>$files,'dirs'=>$dirs,'mtime'=>filemtime($path),'id'=>$id,'launch'=>$launch];
        }
        usort($eligible,fn($a,$b)=>$b['mtime']<=>$a['mtime']);
        foreach (array_slice($eligible,3) as $run) {
            if ($run['launch']!==null) {
                $owner=$this->validationOwner(['request_id'=>$run['id']]);
                if (!self::validationOwnerGone($owner) || ($owner['launch']??null)!==$run['launch'] ||
                    in_array($run['id'],$this->retainedRuns(),true)) continue;
            }
            foreach ($run['files'] as $file) if (!@unlink($file)) throw new RuntimeException('storage_unavailable');
            foreach ($run['dirs'] as $dir) if (!@rmdir($dir)) throw new RuntimeException('storage_unavailable');
            if (!@rmdir($run['path'])) throw new RuntimeException('storage_unavailable');
        }
    }
    /** The HTTP lease is handed off to the native guardian before returning. */
    public function start(string $id,string $hash,string $source='draft',?array $retry=null): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || !preg_match('/^[a-f0-9]{64}$/D',$hash) || !in_array($source,['draft','confirmed'],true)) throw new RuntimeException('invalid_request');
        $lease=isset($this->deps['lease'])?($this->deps['lease'])():(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
        try {
            $this->reconcile();$receipt=$this->store->receipt($id);
            if ($receipt!==null) {
                if ($receipt['job']['profile_hash']!==$hash || !array_key_exists('preview_id',$receipt['job']) || $receipt['job']['backup_id']!==null) throw new RuntimeException('request_conflict');
                if (($receipt['job']['profile_source']??'draft')!==$source) throw new RuntimeException('request_conflict');
                if ($source==='confirmed') $this->store->candidate($receipt['job']);
                return $receipt['status'];
            }
            if ($this->store->active()!==null) throw new RuntimeException('restore_required');
            $baseline=isset($this->deps['baseline'])?($this->deps['baseline'])():$this->backend->baseline();
            $root=$this->store->directory(true);$this->privateDirectory($root.'/jobs',true);
            $this->cleanup();
            $run=$root.'/jobs/'.$id;
            // Never adopt or replay a preexisting run, including stale proofs.
            if (file_exists($run) || is_link($run)) throw new RuntimeException('invalid_state');
            $result=$this->store->beginValidation($id,$hash,$baseline['hash'],$source,$retry);
            try {
                $bootStandby=$source==='confirmed' && $retry!==null && NfqwsPlatform::current()==='asus-entware' &&
                    ($retry['preview']['checks'][0]['family_status']??null)===['A'=>'servfail','AAAA'=>'servfail'];
                $this->privateDirectory($run,true);$this->launch($id,$run,$bootStandby);
                $end=hrtime(true)+3000000000;
                do {
                    $job=$this->store->transaction();
                    if (($job['request_id']??null)!==$id) throw new RuntimeException('invalid_state');
                    if ($job['state']!=='validating') return $this->status();
                    $proof=$this->validationOwner($job);
                    if ($proof['guard_alive'] && $proof['anchor_alive']) return $this->status();
                    usleep(10000);
                } while (hrtime(true)<$end);
                throw new RuntimeException('launch_failed');
            } catch (Throwable $e) {
                $job=$this->store->transaction();$proof=$this->validationOwner($job);
                if ($proof['known'] && !$proof['guard_alive'] && !$proof['anchor_alive'] && !$proof['worker_alive'] && $job['state']==='validating')
                    $this->store->transition($id,['validating'],['state'=>'failed','code'=>'launch_failed']);
                throw new RuntimeException('launch_failed');
            }
        } finally {if (is_resource($lease)) {flock($lease,LOCK_UN);fclose($lease);}}
    }
    /** The caller owns the panel mutation lease while handing off to the native validator. */
    public function startLive(string $id,string $hash,string $activeHash,?array $native=null): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('invalid_request');
        $job=$this->store->transaction();$prior=$this->store->liveOperation();
        if (($job['state']??null)!=='confirmed' || ($job['profile_hash']??null)!==$activeHash ||
            ($job['request_id']??null)===$id || ($job['runtime_request_id']??null)===$id) {
            throw new RuntimeException('stale_state');
        }
        $root=$this->store->directory(true);
        $run=$root.'/jobs/'.$id;
        $this->privateDirectory($root.'/jobs',true);
        if (file_exists($run) || is_link($run)) {
            if (($prior['request_id']??null)!==$id) throw new RuntimeException('request_conflict');
            $same=$this->store->beginLive($id,$hash,$activeHash,null,$native);
            if ($same['state']!=='validating') return $same;
            $owner=$this->validationOwner($same);
            if (!$owner['known']) throw new RuntimeException('busy');
            if (!self::validationOwnerGone($owner)) return $same;
            $failure=$this->validatorFailure($owner);
            if ($failure===null && isset($owner['launch'])) {
                if (in_array($owner['launch']['state'],['unknown','prior_boot'],true)) throw new RuntimeException('busy');
                return $same;
            }
            $this->store->failLiveValidation($same,$failure??'interrupted');
            return $this->store->liveOperation()??throw new RuntimeException('stale_state');
        }

        $this->cleanup();
        $reserved=false;
        $operation=$this->store->beginLive($id,$hash,$activeHash,function(array $operation)use($run,&$reserved):void{
            $this->reserveLiveLaunch($run,$operation);
            $reserved=true;
        },$native);
        if (!$reserved) return $operation;
        try {
            $this->launch($id,$run);
            $end=hrtime(true)+3000000000;
            do {
                $current=$this->store->liveOperation();
                if (($current['request_id']??null)!==$id) throw new RuntimeException('stale_state');
                $owner=$this->validationOwner(['request_id'=>$id]);
                if ($current['state']!=='validating' || $owner['guard_alive'] && $owner['anchor_alive']) return $current;
                usleep(10000);
            } while (hrtime(true)<$end);
            throw new RuntimeException('launch_failed');
        } catch (Throwable $error) {
            $owner=$this->validationOwner(['request_id'=>$id]);$operation=$this->store->liveOperation();
            if (($operation['request_id']??null)===$id && $operation['state']==='validating' && self::validationOwnerGone($owner)) {
                $this->store->failLiveValidation($operation,'launch_failed');
            }
            throw $error;
        }
    }

    /** A published preview can precede the validator releasing its lease.
     * Observe its fixed owners before starting another guard; never replay a
     * validation, signal a process, or change the DNS journal while waiting. */
    public function awaitValidationRelease(string $previewId,float $budget=8): void
    {
        $end=hrtime(true)+min(8,max(0,$budget))*1000000000;
        do {
            try {$job=$this->store->transaction();}
            catch (RuntimeException $error) {
                if ($error->getMessage()!=='busy' || hrtime(true)>=$end) throw $error;
                usleep(100000);continue;
            }
            if ($job===null || $job['state']!=='preview_ready' || ($job['preview_id']??null)!==$previewId) return;
            $owner=$this->validationOwner($job);
            if ($owner['known'] && !$owner['guard_alive'] && !$owner['anchor_alive'] && !$owner['worker_alive']) return;
            if (hrtime(true)>=$end) throw new RuntimeException('busy');
            usleep(100000);
        } while (true);
    }
    private function validationOwner(array $job): array
    {
        if (isset($this->deps['validation_owner'])) return ($this->deps['validation_owner'])($job);
        $result=['known'=>true,'guard_alive'=>false,'anchor_alive'=>false,'worker_alive'=>false,'code'=>null];
        $root=$this->store->directory(false);if ($root===null) return $result;
        $run=$root.'/jobs/'.$job['request_id'];
        foreach ([$root.'/jobs',$run] as $dir) {
            $s=@lstat($dir);if (!$s) return $result;
            if (($s['mode']&0170000)!==0040000 || $s['uid']!==$this->owner || ($s['mode']&0777)!==0700) { $result['known']=false;return $result; }
        }
        $result['launch']=$this->observeLiveLaunch($run,$job);
        foreach (['guard'=>4,'anchor'=>3,'worker'=>3] as $name=>$fields) {
            $path=$run.'/'.$name;$s=@lstat($path);if (!$s) continue;
            if (($s['mode']&0170000)!==0100000 || $s['uid']!==$this->owner || $s['nlink']!==1 || ($s['mode']&0777)!==0600 || $s['size']>512) {$result['known']=false;continue;}
            $raw=@file_get_contents($path);$v=is_string($raw)?explode(' ',trim($raw)):[];
            if (count($v)!==$fields || !preg_match('/^[1-9][0-9]{0,9}$/D',$v[0]??'') || !preg_match('/^[1-9][0-9]{0,19}$/D',$v[1]??'') || !preg_match('/^[a-f0-9-]{36}$/D',$v[2]??'')) {$result['known']=false;continue;}
            if ($name==='guard' && preg_match('/^[0-9]{1,16}\.[0-9]{3}$/D',$v[3]) &&
                $v[2]===trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id',false,null,0,65))) {
                $result['deadline']=(float)$v[3];
            }
            $identity=AsusDpiRuntime::identity((int)$v[0]);
            if ($identity!==null && $identity['boot_id']===$v[2] && $identity['starttime']===$v[1]) {
                $status=@file_get_contents('/proc/'.$v[0].'/status');
                if (is_string($status) && preg_match('/^Uid:\s+'.$this->owner.'\s+'.$this->owner.'\s+'.$this->owner.'\s+'.$this->owner.'\s*$/m',$status)) $result[$name.'_alive']=true;
                else $result['known']=false;
            }
        }
        if ($result['guard_alive'] || $result['anchor_alive'] || $result['worker_alive']) $result['known']=true;
        $path=$run.'/outcome';$s=@lstat($path);
        if ($s) {
            if (($s['mode']&0170000)!==0100000 || $s['uid']!==$this->owner || $s['nlink']!==1 || ($s['mode']&0777)!==0600 || $s['size']>32) $result['known']=false;
            else {$code=trim((string)@file_get_contents($path));if (!in_array($code,['finished','worker_lost','interrupted','timed_out'],true)) $result['known']=false;else $result['code']=$code==='timed_out'?'timed_out':'interrupted';}
        }
        return $result;
    }
    private static function validationOwnerGone(array $owner): bool
    {
        return $owner['known'] && !$owner['guard_alive'] && !$owner['anchor_alive'] && !$owner['worker_alive'];
    }
    private function liveValidationFailure(array $operation): ?string
    {
        if (($operation['state']??null)!=='validating' || $this->store->pendingLiveValidation()!==$operation ||
            $this->backend instanceof AsusSmartDnsNativeBackend && $this->backend->liveBusy()) return null;
        return $this->validatorFailure($this->validationOwner($operation));
    }
    private function validatorFailure(array $owner): ?string
    {
        if (!self::validationOwnerGone($owner)) return null;
        if ($owner['code']!==null) return $owner['code'];
        if (isset($owner['deadline'])) return $this->now()>=$owner['deadline']?'interrupted':null;
        return ($owner['launch']['state']??null)==='expired'?'interrupted':null;
    }
    /** Status reflects a dead validator without writing DNS or validation state. */
    public function liveStatus(): ?array
    {
        $operation=$this->store->liveOperation();
        if (($operation['state']??null)!=='validating') return $operation;
        $prior=$this->store->priorBootLiveObservation();
        $failure=($prior['operation']??null)===$operation?'interrupted':$this->liveValidationFailure($operation);
        return $failure===null?$operation:array_replace($operation,['state'=>'failed','code'=>$failure]);
    }
    private function projection(): array
    {
        $view=$this->store->view();$status=$view['status'];$job=$view['job'];$patch=null;
        try {$native=$this->native();}catch (Throwable $e) {
            $status['state']='conflict';$status['code']='invalid_state';
            return ['status'=>$status,'job'=>$job,'patch'=>$job===null?null:['state'=>'conflict','code'=>'invalid_state']];
        }
        if ($job===null) {
            if ($native!==null && $native['phase']!=='rolled_back') {$status['state']='conflict';$status['code']='invalid_state';$status['request_id']=$native['request_id'];}
            return ['status'=>$status,'job'=>null,'patch'=>null];
        }
        if ($job['state']==='validating') {
            $owner=$this->validationOwner($job);
            // Uptime resets at reboot; a dead previous-boot owner has no grace period left.
            $boot=trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id',false,null,0,65));
            $previousBoot=$boot!=='' && is_string($job['boot']??null) && $job['boot']!==$boot;
            if (!$owner['known']) $status['code']='invalid_state';
            elseif (self::validationOwnerGone($owner) && ($previousBoot || $this->now()-(float)($job['started_uptime']??$this->now())>=10)) {
                $status['state']='failed';$status['code']=$owner['code']??'interrupted';$patch=['state'=>'failed','code'=>$status['code']];
            }
            return ['status'=>$status,'job'=>$job,'patch'=>$patch];
        }
        if (!in_array($job['state'],['applying','awaiting_confirmation','confirmed','rolling_back','conflict'],true)) return ['status'=>$status,'job'=>$job,'patch'=>null];
        $live=$view['live_operation'];
        $hasLiveCommit=($native['schema']??null)==='2' && ($native['phase']??null)==='confirmed' &&
            $native['request_id']===$job['request_id'];
        if ($hasLiveCommit && ($live['state']??null)==='applying' && $job['state']==='confirmed'
            && $live['active_profile_hash']===$job['profile_hash'] && $native['profile_hash']===$live['profile_hash']
            && $native['runtime_request_id']===$live['request_id']) {
            // The guardian has moved the native slot. The separate edit receipt
            // remains applying until the owner settings are published as well.
            return ['status'=>$status,'job'=>$job,'patch'=>null];
        }
        if ($native===null || $native['request_id']!==$job['request_id'] || $native['profile_hash']!==$job['profile_hash']) {
            // During initial preparation no new native record exists yet.
            if ($job['state']==='applying' && $native!==null && $native['phase']==='rolled_back') return ['status'=>$status,'job'=>$job,'patch'=>null];
            $patch=['state'=>'conflict','code'=>'invalid_state'];
        } else {
            $phase=$native['phase'];
            if ($phase==='rolled_back') $patch=['state'=>'rolled_back','active'=>null,'code'=>$this->nativeCode($job['request_id'])??$job['code']??null];
            elseif ($phase==='awaiting_confirmation' || $phase==='confirmed') {
                if (!$this->healthy()) $patch=['state'=>'conflict','code'=>'guard_unavailable'];
                elseif ($phase==='awaiting_confirmation') $patch=['state'=>$phase,'code'=>null,'deadline_uptime'=>(float)$native['deadline']];
                else {
                    try {
                        if ($hasLiveCommit && $native['runtime_request_id']===($job['runtime_request_id']??null)) {
                            $profile=$view['active']['profile']??null;
                        } else {
                            $snapshot=$this->store->snapshot($job['backup_id']);$profile=$snapshot['candidate_profile']??null;
                        }
                        if (!is_array($profile) || !hash_equals($job['profile_hash'],AsusSmartDnsProfile::hash($profile))) throw new RuntimeException('invalid_state');
                        $patch=['state'=>'confirmed','code'=>null,'active'=>['profile'=>$profile,'profile_hash'=>$job['profile_hash'],'backup_id'=>$job['backup_id']]];
                    } catch (Throwable $e) {$patch=['state'=>'conflict','code'=>'invalid_state'];}
                }
            } elseif ($phase==='rolling_back') $patch=['state'=>'rolling_back','code'=>$this->nativeCode($job['request_id'])??$job['code']??null];
            elseif ($phase==='conflict') $patch=['state'=>'conflict','code'=>$this->nativeCode($job['request_id'])??$job['code']??'connection_failed'];
            elseif ($job['state']!=='applying') $patch=['state'=>'conflict','code'=>'invalid_state'];
        }
        if ($patch!==null) {
            $status['state']=$patch['state'];$status['code']=$patch['code'];
            if (array_key_exists('active',$patch)) $status['active_profile_hash']=$patch['active']['profile_hash']??null;
            $status['deadline_remaining_s']=$patch['state']==='awaiting_confirmation'?max(0,(int)ceil($patch['deadline_uptime']-$this->now())):null;
        }
        return ['status'=>$status,'job'=>$job,'patch'=>$patch];
    }
    public function status(): array { return $this->projection()['status']; }
    /** Caller owns the shared mutation lease (or the updater's exclusive lease). */
    public function reconcile(): array
    {
        $p=$this->projection();$job=$p['job'];$patch=$p['patch'];
        if ($job!==null && $patch!==null) {
            $changed=false;
            foreach ($patch as $key=>$value) {
                if ($key==='active') {$current=$this->store->active();if ($current!==$value) $changed=true;}
                elseif (!array_key_exists($key,$job) || $job[$key]!==$value) $changed=true;
            }
            if ($changed) $this->store->transition($job['request_id'],[$job['state']],$patch);
        }
        $prior=$this->store->priorBootLiveObservation();
        if ($prior!==null) $this->store->interruptPriorBootLiveObservation($prior);
        $validation=$this->store->pendingLiveValidation();
        if ($validation!==null && ($failure=$this->liveValidationFailure($validation))!==null) {
            $this->store->failLiveValidation($validation,$failure);
        }
        return $this->status();
    }
    /** Narrow, read-only diagnosis. A failed assessment still blocks the update. */
    public function preparedRollbackId(): ?string
    {
        if (!$this->backend instanceof AsusSmartDnsNativeBackend) return null;
        try {return $this->backend->pendingPreparation();}
        catch (Throwable $e) {return null;}
    }
    public function blocksUpdate(): bool
    {
        $job=$this->store->transaction();
        if ($job!==null && in_array($job['state'],['validating','applying','awaiting_confirmation','rolling_back','conflict'],true)) return true;
        try {
            $live=$this->store->liveOperation();
            $liveState=$live['state']??null;
            if (($liveState==='validating' && ($this->store->priorBootLiveObservation()['operation']??null)!==$live) ||
                in_array($liveState,['applying','conflict'],true) ||
                $this->backend instanceof AsusSmartDnsNativeBackend && $this->backend->liveBusy()) return true;
            $native=$this->native();
        }catch (Throwable $e) {return true;}
        if ($native===null) return ($job['state']??null)==='confirmed';
        if ($native['phase']==='rolled_back') return ($job['state']??null)==='confirmed';
        return $native['phase']!=='confirmed' || ($job['state']??null)!=='confirmed' || $native['request_id']!==$job['request_id'] || $native['profile_hash']!==$job['profile_hash'] || !$this->healthy();
    }
}
