<?php
require_once __DIR__.'/smartdns-profile.php';

/** Private, durable state shared by the engine worker and its recovery entry point. */
final class AsusSmartDnsEngineTransitionJournal
{
    private const LIMIT=131072;
    private const FILE='engine-transition.json';
    private const LOCK='engine-transition.lock';

    public function __construct(private string $root,private int $owner=0,private mixed $syncDirectory=null) {}

    private function path(string $name): string
    {
        for ($path=$this->root;$path!=='/' && $path!=='.';$path=dirname($path)) {
            if (is_link($path)) throw new RuntimeException('invalid_state');
        }
        clearstatcache(true,$this->root);
        $directory=@lstat($this->root);
        if (!$directory || $directory['uid']!==$this->owner || ($directory['mode']&0177777)!==0040700) {
            throw new RuntimeException('invalid_state');
        }
        return $this->root.'/'.$name;
    }

    private function named(string $path,int $limit): ?array
    {
        clearstatcache(true,$path);
        $stat=@lstat($path);
        if (!$stat) return null;
        if ($stat['uid']!==$this->owner || $stat['nlink']!==1 || ($stat['mode']&0177777)!==0100600 || $stat['size']>$limit) {
            throw new RuntimeException('invalid_state');
        }
        return $stat;
    }

    public function locked(callable $run): array
    {
        $path=$this->path(self::LOCK);
        $this->named($path,0);
        $mask=umask(0077);
        try {$lock=@fopen($path,'c+be');} finally {umask($mask);}
        if (!$lock) throw new RuntimeException('invalid_state');
        try {
            if ($this->named($path,0)!==fstat($lock)) throw new RuntimeException('invalid_state');
            if (!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('busy');
            return $run();
        } finally {fclose($lock);}
    }

    public function read(): ?array
    {
        $path=$this->path(self::FILE);
        $before=$this->named($path,self::LIMIT);
        if ($before===null) return null;
        $file=@fopen($path,'rbe');
        if (!$file) throw new RuntimeException('invalid_state');
        try {
            if ($before!==fstat($file)) throw new RuntimeException('invalid_state');
            $bytes=stream_get_contents($file,self::LIMIT+1);
            if (!is_string($bytes) || strlen($bytes)!==$before['size']) throw new RuntimeException('invalid_state');
        } finally {fclose($file);}
        $record=json_decode($bytes,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($record)) throw new RuntimeException('invalid_state');
        return $record;
    }

    public function write(array $record): void
    {
        $path=$this->path(self::FILE);
        $this->named($path,self::LIMIT);
        $bytes=json_encode($record,JSON_THROW_ON_ERROR)."\n";
        if (strlen($bytes)>self::LIMIT || !function_exists('fsync')) throw new RuntimeException('storage_unavailable');
        $temp=$this->root.'/.engine-transition-'.bin2hex(random_bytes(16));
        $mask=umask(0077);
        try {$file=@fopen($temp,'xb');} finally {umask($mask);}
        if (!$file) throw new RuntimeException('storage_unavailable');
        try {
            if (fwrite($file,$bytes)!==strlen($bytes) || !fflush($file) || !fsync($file)) throw new RuntimeException('storage_unavailable');
            fclose($file);
            $file=null;
            $this->named($path,self::LIMIT);
            if (!rename($temp,$path)) throw new RuntimeException('storage_unavailable');
            $this->sync();
        } finally {
            if (is_resource($file)) fclose($file);
            if (file_exists($temp)) unlink($temp);
        }
    }

    public function sync(): void
    {
        $this->path(self::FILE);
        if (!function_exists('fsync')) throw new RuntimeException('storage_unavailable');
        $directory=@fopen($this->root,'rbe');
        if (!$directory) throw new RuntimeException('storage_unavailable');
        try {
            $synced=$this->syncDirectory===null?fsync($directory):($this->syncDirectory)($directory);
            if ($synced!==true) throw new RuntimeException('storage_unavailable');
        } finally {fclose($directory);}
    }
}

/**
 * The privileged caller serializes native operations with the existing updater/writer leases.
 * `observe` returns verified engine, journal job, intent and active flag. `quiesce` only
 * stops the named job and only returns when native restoration has relinquished it.
 * Stage makes the verified catalog bundle durable. Persist syncs the selected
 * engine and confirmed profile before the journal publishes a terminal outcome.
 * `select` uses the ordinary verified-bundle CAS and executes its stock callback before rename.
 * `resume` uses the supplied validation/apply IDs, and `rebind` compares the complete old intent.
 * The engine controls are deliberately reachable only from a privileged local caller.
 */
final class AsusSmartDnsEngineTransition
{
    private const PHASES=['prepared','switching','resuming','restoring','committed','restored'];
    private const TERMINAL=['committed','restored'];
    private const BUSY=['validating','applying','awaiting_confirmation','rolling_back','conflict'];
    private const CODES=['busy','invalid_state','stale_state','engine_changed','dns_restore_failed','dns_unconfirmed',
        'target_dns_unconfirmed','previous_dns_unconfirmed','operation_interrupted','storage_unavailable','transition_failed'];

    public function __construct(private AsusSmartDnsEngineTransitionJournal $journal,private array $runtime) {}

    private static function newId(): string {return bin2hex(random_bytes(16));}
    private static function ids(): array {return ['validation'=>self::newId(),'apply'=>self::newId()];}
    private static function id(mixed $value): bool {return is_string($value) && preg_match('/^[a-f0-9]{32}$/D',$value)===1;}
    private static function hash(mixed $value): bool {return is_string($value) && preg_match('/^[a-f0-9]{64}$/D',$value)===1;}
    private static function reverse(string $action): string {return $action==='upgrade'?'rollback':'upgrade';}

    private static function intent(mixed $value): bool
    {
        return is_array($value) && count($value)===5 && ($value['schema_version']??null)===1 &&
            self::id($value['source_request_id']??null) && self::hash($value['profile_hash']??null) && self::hash($value['engine_sha']??null) &&
            is_array($value['profile']??null) && hash_equals($value['profile_hash'],AsusSmartDnsProfile::hash($value['profile']));
    }

    private static function checked(array $record): array
    {
        $keys=array_keys($record);
        sort($keys);
        if ($keys!==['action','code','id','original_intent','phase','prior_restore_job','restore_ids','restore_started',
                'schema_version','source','target','target_ids'] || ($record['schema_version']??null)!==1 || !self::id($record['id']??null) ||
            !in_array($record['action']??null,['upgrade','rollback'],true) || !in_array($record['phase']??null,self::PHASES,true) ||
            !self::hash($record['source']??null) || !self::hash($record['target']??null) || $record['source']===$record['target'] ||
            !self::intent($record['original_intent']??null) || $record['original_intent']['engine_sha']!==$record['source'] ||
            !is_bool($record['restore_started']??null)) throw new RuntimeException('invalid_state');
        $ids=[$record['id'],$record['original_intent']['source_request_id']];
        foreach (['target_ids','restore_ids'] as $name) {
            $pair=$record[$name]??null;
            if (!is_array($pair) || array_keys($pair)!==['validation','apply'] || !self::id($pair['validation']) || !self::id($pair['apply'])) throw new RuntimeException('invalid_state');
            array_push($ids,$pair['validation'],$pair['apply']);
        }
        if ($record['prior_restore_job']!==null) {
            if (!self::id($record['prior_restore_job'])) throw new RuntimeException('invalid_state');
            $ids[]=$record['prior_restore_job'];
        }
        if (count(array_unique($ids))!==count($ids) || ($record['code']!==null && !in_array($record['code'],self::CODES,true))) throw new RuntimeException('invalid_state');
        return $record;
    }

    private function read(): ?array
    {
        $record=$this->journal->read();
        return $record===null?null:self::checked($record);
    }

    private function save(array $record): void {$this->journal->write(self::checked($record));}

    private static function result(array $record): array
    {
        return ['id'=>$record['id'],'action'=>$record['action'],'state'=>$record['phase'],'code'=>$record['code']];
    }

    private function replay(array $record): array
    {
        // A terminal rename could have survived an interrupted fsync. Do not
        // acknowledge it until the journal directory is demonstrably synced.
        if (in_array($record['phase'],self::TERMINAL,true)) $this->journal->sync();
        return self::result($record);
    }

    private function observe(): array
    {
        $view=($this->runtime['observe'])();
        if (!is_array($view) || !self::hash($view['engine']??null) || !is_bool($view['active']??null) ||
            !array_key_exists('job',$view) || !array_key_exists('intent',$view)) throw new RuntimeException('stale_state');
        $job=$view['job'];
        if ($job!==null && (!is_array($job) || !self::id($job['request_id']??null) || !self::hash($job['profile_hash']??null) ||
            !in_array($job['state']??null,['validating','preview_ready','applying','awaiting_confirmation','confirmed','rolling_back','rolled_back','failed','conflict'],true))) {
            throw new RuntimeException('stale_state');
        }
        if ($view['intent']!==null && !self::intent($view['intent'])) throw new RuntimeException('stale_state');
        return $view;
    }

    private static function targetIntent(array $record): array
    {
        return array_replace($record['original_intent'],['engine_sha'=>$record['target']]);
    }

    private function owned(array $record): array
    {
        $view=$this->observe();
        $original=$record['original_intent'];
        $target=self::targetIntent($record);
        $job=$view['job'];
        $jobId=$job['request_id']??null;
        $originId=$original['source_request_id'];
        $ownerIds=[$originId,$record['target_ids']['validation'],$record['target_ids']['apply'],
            $record['restore_ids']['validation'],$record['restore_ids']['apply']];
        if ($record['prior_restore_job']!==null) $ownerIds[]=$record['prior_restore_job'];
        if (!in_array($view['engine'],[$record['source'],$record['target']],true) ||
            !in_array($jobId,$ownerIds,true) || ($job['profile_hash']??null)!==$original['profile_hash'] ||
            !in_array($view['intent'],[$original,$target,array_replace($target,['source_request_id'=>$record['target_ids']['apply']]),
                array_replace($original,['source_request_id'=>$record['restore_ids']['apply']])],true)) throw new RuntimeException('stale_state');
        if ($view['active']) {
            $wantedEngine=$jobId===$record['target_ids']['apply']?$record['target']:$record['source'];
            if (!in_array($jobId,[$originId,$record['target_ids']['apply'],$record['restore_ids']['apply']],true) || $view['engine']!==$wantedEngine) {
                throw new RuntimeException('stale_state');
            }
        }
        return $view;
    }

    private function activeProof(array $record,array $view,string $engine,string $request): bool
    {
        $intent=array_replace($record['original_intent'],['engine_sha'=>$engine,'source_request_id'=>$request]);
        return $view['active'] && $view['engine']===$engine && ($view['job']['state']??null)==='confirmed' &&
            $view['job']['request_id']===$request && $view['intent']===$intent &&
            ($this->runtime['activeProof'])($engine,$intent['profile_hash'],$request)===true && $this->owned($record)===$view;
    }

    private function assertStock(array $record,string $engine): array
    {
        $view=$this->owned($record);
        if ($view['active'] || $view['engine']!==$engine || in_array($view['job']['state'],self::BUSY,true) || $view['job']['state']==='confirmed') {
            throw new RuntimeException('busy');
        }
        if (($this->runtime['stockProof'])()!==true || $this->owned($record)!==$view) throw new RuntimeException('dns_unconfirmed');
        return $view;
    }

    private function select(array $record,string $action,string $source,string $target): void
    {
        ($this->runtime['select'])(self::newId(),$action,['source'=>$source,'target'=>$target],
            function()use($record,$source):void {$this->assertStock($record,$source);});
        $selected=$this->owned($record);
        if ($selected['engine']!==$target || $selected['active']) throw new RuntimeException('engine_changed');
    }

    private static function errorCode(Throwable $error): string
    {
        return in_array($error->getMessage(),self::CODES,true)?$error->getMessage():'transition_failed';
    }

    private function finish(array $record,string $phase,string $engine,string $request): array
    {
        ($this->runtime['persist'])($engine,$record['original_intent']['profile_hash'],$request);
        $record['phase']=$phase;
        $this->save($record);
        return self::result($record);
    }

    public function terminalResult(string $id): ?array
    {
        $record=$this->read();
        if (($record['id']??null)!==$id || !in_array($record['phase'],self::TERMINAL,true)) return null;
        $this->journal->sync();
        return self::result($record);
    }

    public function pending(): bool
    {
        $record=$this->read();
        return $record!==null && !in_array($record['phase'],self::TERMINAL,true);
    }

    public function start(string $id,string $action): array
    {
        if (!self::id($id) || !in_array($action,['upgrade','rollback'],true)) throw new RuntimeException('invalid_request');
        return $this->journal->locked(function()use($id,$action):array {
            $last=$this->read();
            if (($last['id']??null)===$id) {
                if ($last['action']!==$action) throw new RuntimeException('request_conflict');
                return $this->replay($last);
            }
            if ($last!==null && !in_array($last['phase'],self::TERMINAL,true)) throw new RuntimeException('busy');
            $pair=($this->runtime['plan'])($action);
            $view=$this->observe();
            $intent=$view['intent'];
            if (!$view['active'] || ($view['job']['state']??null)!=='confirmed' || !self::intent($intent) ||
                $intent['source_request_id']!==$view['job']['request_id'] || $intent['profile_hash']!==$view['job']['profile_hash'] ||
                $view['engine']!==($pair['source']??null) || $intent['engine_sha']!==$view['engine']) throw new RuntimeException('stale_state');
            $record=self::checked(['schema_version'=>1,'id'=>$id,'action'=>$action,'phase'=>'prepared',
                'source'=>$pair['source'],'target'=>$pair['target'],'original_intent'=>$intent,'target_ids'=>self::ids(),
                'restore_ids'=>self::ids(),'restore_started'=>false,'prior_restore_job'=>null,'code'=>null]);
            ($this->runtime['stage'])($id,$action);
            if (!$this->activeProof($record,$view,$record['source'],$intent['source_request_id'])) throw new RuntimeException('stale_state');
            // Durable before restoring stock DNS, the first externally visible change.
            $admit=$this->runtime['admit']??static fn(callable $save)=>$save();
            $admit(function()use($record,$view):void {
                if ($this->owned($record)!==$view) throw new RuntimeException('stale_state');
                $this->save($record);
            });
            try {
                ($this->runtime['quiesce'])($intent['source_request_id']);
                $record['phase']='switching';$this->save($record);
                $this->select($record,$action,$record['source'],$record['target']);
                $targetIntent=self::targetIntent($record);
                ($this->runtime['rebind'])($intent,$targetIntent);
                $record['phase']='resuming';$this->save($record);
                $ids=$record['target_ids'];
                ($this->runtime['resume'])($ids['validation'],$ids['apply']);
                if (!$this->activeProof($record,$this->owned($record),$record['target'],$ids['apply'])) {
                    throw new RuntimeException('target_dns_unconfirmed');
                }
                return $this->finish($record,'committed',$record['target'],$ids['apply']);
            } catch (Throwable $error) {
                $persisted=$this->read();
                if (($persisted['id']??null)!==$id) throw new RuntimeException('stale_state');
                if ($persisted['phase']==='committed') return $this->replay($persisted);
                return $this->restore($persisted,self::errorCode($error));
            }
        });
    }

    public function recover(): array
    {
        return $this->journal->locked(function():array {
            $record=$this->read();
            if ($record===null) return ['state'=>'idle','code'=>null];
            if (in_array($record['phase'],self::TERMINAL,true)) return $this->replay($record);
            return $this->restore($record,$record['code']??'operation_interrupted');
        });
    }

    private function restore(array $record,string $cause): array
    {
        $record['phase']='restoring';$record['code']=$cause;$this->save($record);
        try {
            if (isset($this->runtime['beforeRecovery'])) ($this->runtime['beforeRecovery'])($record);
            $view=$this->owned($record);
            $original=$record['original_intent'];
            $jobId=$view['job']['request_id'];
            if (in_array($jobId,[$original['source_request_id'],$record['restore_ids']['apply']],true) &&
                $this->activeProof($record,$view,$record['source'],$jobId)) return $this->finish($record,'restored',$record['source'],$jobId);
            if ($view['active'] || $view['job']['state']==='confirmed' || in_array($view['job']['state'],self::BUSY,true)) {
                ($this->runtime['quiesce'])($jobId);
                $view=$this->owned($record);
            }
            if ($view['engine']===$record['target']) {
                $this->select($record,self::reverse($record['action']),$record['target'],$record['source']);
            }
            $view=$this->assertStock($record,$record['source']);
            if ($view['intent']!==$original) ($this->runtime['rebind'])($view['intent'],$original);
            if ($record['restore_started']) {
                if (in_array($view['job']['request_id'],$record['restore_ids'],true)) $record['prior_restore_job']=$view['job']['request_id'];
                $record['restore_ids']=self::ids();
            }
            $record['restore_started']=true;$this->save($record);
            $ids=$record['restore_ids'];
            ($this->runtime['resume'])($ids['validation'],$ids['apply']);
            if (!$this->activeProof($record,$this->owned($record),$record['source'],$ids['apply'])) throw new RuntimeException('previous_dns_unconfirmed');
            return $this->finish($record,'restored',$record['source'],$ids['apply']);
        } catch (Throwable $error) {
            // Pending recovery keeps the last durable owned state and can try again.
            // Native restoration or consent changes are never guessed here.
            return array_replace(self::result($record),['state'=>'restore_required','recovery_code'=>self::errorCode($error)]);
        }
    }
}
