<?php
require_once __DIR__.'/smartdns-profile.php';
require_once __DIR__.'/dpi-store.php';

/** Private files and compare-and-swap journal; no process or DNS side effects. */
final class AsusSmartDnsStore
{
    private string $root;
    private const STATES = ['idle','validating','preview_ready','applying','awaiting_confirmation','confirmed','rolling_back','rolled_back','failed','conflict'];
    private const LIVE = ['validating','applying','awaiting_confirmation','rolling_back','conflict'];
    private const LIVE_EDIT_STATES = ['validating','preview_ready','applying','applied','failed','rolled_back','conflict'];
    private const LIVE_EDIT_PUBLIC = ['schema_version','state','request_id','preview_id','profile_hash','active_profile_hash','code'];
    private const LIVE_PREVIEW_LIMIT = 131072;
    private const LIVE_PREVIEW_TTL = 600;
    private const LIVE_OBSERVATION = 'live-observation.json';
    private const DRAFT_WARMUP = 'draft-warmup.json';
    private const APPROVED_WARMUP = 'approved-warmup.json';
    private const IMPORT_WARMUP = 'import-warmup.json';
    private const WARMUP_LIMIT = 8192;
    private const LIVE_PREVIEW_FIELDS = ['schema_version','id','profile_hash','baseline_hash','config','groups',
        'overlaps','checks','expires_uptime','scope','service_success_tested'];
    private const BACKUP_LIMIT = 524288;
    private const PERMISSION_BACKUP_LIMIT = 1572864;
    private const UPGRADE_PERMISSION_BACKUPS = 'upgrade-permission-backups.json';
    private const UPGRADE_PERMISSION_BACKUP_COUNT = 3;
    private const RESUME_BACKUP = 'resume-backup.json';
    public const LAYOUT_LIMIT = 16384;
    public function __construct(?string $root=null, private int $owner=0, private array $deps=[])
    { $this->root = $root ?? AsusDpiStore::optPath('/etc/nfqws-asus-web/smartdns'); }
    private function now(): float { return isset($this->deps['uptime']) ? (float)($this->deps['uptime'])() : (float)explode(' ',file_get_contents('/proc/uptime'))[0]; }
    private function boot(): string { return isset($this->deps['boot']) ? ($this->deps['boot'])() : trim(file_get_contents('/proc/sys/kernel/random/boot_id')); }
    private static function id(mixed $value): bool { return is_string($value) && (bool)preg_match('/^[a-f0-9]{32}$/D',$value); }
    private static function hash(mixed $value): bool { return is_string($value) && (bool)preg_match('/^[a-f0-9]{64}$/D',$value); }
    public function directory(bool $create=false): ?string
    {
        for ($p=$this->root; $p!=='/' && $p!=='.'; $p=dirname($p)) if (is_link($p)) throw new RuntimeException('invalid_state');
        if (!file_exists($this->root)) {
            if (!$create) return null;
            $mask=umask(0077);
            try { if (!@mkdir($this->root,0700,true) && !is_dir($this->root)) throw new RuntimeException('storage_unavailable'); }
            finally { umask($mask); }
        }
        $s=lstat($this->root);
        if (($s['mode']&0170000)!==0040000 || $s['uid']!==$this->owner || ($s['mode']&0777)!==0700) throw new RuntimeException('invalid_state');
        return $this->root;
    }
    private function regular(string $path, int $limit): ?array
    {
        clearstatcache(true,$path); $s=@lstat($path); if (!$s) return null;
        if (($s['mode']&0170000)!==0100000 || $s['uid']!==$this->owner || $s['nlink']!==1 || ($s['mode']&0777)!==0600 || $s['size']>$limit) throw new RuntimeException('invalid_state');
        return $s;
    }
    private function read(string $name, int $limit=262144): ?array
    {
        $path=$this->root.'/'.$name; if ($this->regular($path,$limit)===null) return null;
        $raw=@file_get_contents($path); if (!is_string($raw) || strlen($raw)>$limit) throw new RuntimeException('invalid_state');
        try { $v=json_decode($raw,true,32,JSON_THROW_ON_ERROR); }
        catch (Throwable $e) { throw new RuntimeException('invalid_state'); }
        if (!is_array($v)) throw new RuntimeException('invalid_state'); return $v;
    }
    private function write(string $name, array $value, int $limit=262144, ?callable $beforeRename=null): void
    {
        $this->regular($this->root.'/'.$name,$limit);
        $raw=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if (strlen($raw)>$limit) throw new RuntimeException('output_limit');
        $tmp=$this->root.'/.write-'.bin2hex(random_bytes(16)); $mask=umask(0077);
        try { $f=@fopen($tmp,'xb'); } finally { umask($mask); }
        if (!$f) throw new RuntimeException('insufficient_space');
        try {
            if (@fwrite($f,$raw)!==strlen($raw) || !@fflush($f) || (function_exists('fsync') && !@fsync($f))) throw new RuntimeException('insufficient_space');
            if ($beforeRename!==null) $beforeRename(fstat($f));
            fclose($f); $f=null;
            if (!@rename($tmp,$this->root.'/'.$name)) throw new RuntimeException('invalid_state');
        } finally { if (is_resource($f)) fclose($f); if (is_file($tmp)) unlink($tmp); }
    }
    private function syncDirectory(): void
    {
        if (!function_exists('fsync')) return;
        $directory=@fopen($this->root,'r');
        if (!$directory) throw new RuntimeException('storage_unavailable');
        try { if (!@fsync($directory)) throw new RuntimeException('storage_unavailable'); }
        finally { fclose($directory); }
    }
    private function locked(callable $fn, bool $write=true): mixed
    {
        if ($this->directory($write)===null) return $fn();
        $path=$this->root.'/state.lock'; $exists=$this->regular($path,0)!==null;
        if (!$exists && !$write) return $fn();
        $mask=umask(0077);
        try { $f=@fopen($path,$write?'c':'r'); } finally { umask($mask); }
        if (!$f) throw new RuntimeException('invalid_state');
        // Status polls briefly hold a shared lock. Wait only for acquisition:
        // the journal callback (and every native DNS action outside it) runs once.
        $end=hrtime(true)+1000000000;
        try {
            do {
                if (flock($f,($write?LOCK_EX:LOCK_SH)|LOCK_NB)) return $fn();
                if (hrtime(true)>=$end) throw new RuntimeException('busy');
                usleep(10000);
            } while (true);
        }
        finally { flock($f,LOCK_UN); fclose($f); }
    }
    private function journal(): array
    {
        $j=$this->read('state.json')??['schema_version'=>1,'job'=>null,'history'=>[],'backups'=>[],'active'=>null];
        if (count($j)!==5 || !array_key_exists('job',$j) || !array_key_exists('active',$j) || ($j['schema_version']??null)!==1 || !is_array($j['history']??null) || !array_is_list($j['history']) || count($j['history'])>16 || !is_array($j['backups']??null) || !array_is_list($j['backups']) || count($j['backups'])>8) throw new RuntimeException('invalid_state');
        foreach (array_merge([$j['job']],$j['history']) as $job) if ($job!==null) {
            if (!is_array($job) || !is_string($job['request_id']??null) || !self::id($job['request_id']) || !in_array($job['state']??null,self::STATES,true) || !is_string($job['profile_hash']??null) || !self::hash($job['profile_hash']) || !is_string($job['baseline_hash']??null) || !self::hash($job['baseline_hash']) || !array_key_exists('backup_id',$job) || ($job['backup_id']!==null && (!is_string($job['backup_id']) || !self::id($job['backup_id'])))) throw new RuntimeException('invalid_state');
        }
        foreach ($j['backups'] as $id) if (!is_string($id) || !self::id($id)) throw new RuntimeException('invalid_state');
        if ($j['active']!==null && (!is_array($j['active']) || !is_string($j['active']['profile_hash']??null) || !self::hash($j['active']['profile_hash']) || !is_string($j['active']['backup_id']??null) || !self::id($j['active']['backup_id']))) throw new RuntimeException('invalid_state');
        return $j;
    }
    public function saveDraft(array $profile): string
    {
        [$profile,$names]=AsusSmartDnsProfile::splitWarmup($profile);
        $hash=AsusSmartDnsProfile::hash($profile);
        return $this->locked(function()use($profile,$hash,$names){
            $stored=$this->draftWarmupState();
            // An existing receipt needs a new epoch even for an empty list and an unchanged base.
            if (!$names && $stored===null && $this->regular($this->root.'/'.self::IMPORT_WARMUP,self::WARMUP_LIMIT)===null) {
                $this->write('draft.json',$profile,65536);
                return $hash;
            }
            $old=null;
            if ($stored['slots']??[]) {
                try {$old=self::boundDraftWarmup($stored,$this->draftBase());}
                catch (RuntimeException) { /* A valid editor save can replace an unreadable legacy draft. */ }
            }
            $epoch=bin2hex(random_bytes(16));
            $this->write('draft.json',$profile,65536,function(array|false $stamp)use($hash,$names,$old,$epoch):void{
                if ($stamp===false || $stamp['ino']===0) throw new RuntimeException('storage_unavailable');
                $next=['profile_hash'=>$hash,'dev'=>$stamp['dev'],'ino'=>$stamp['ino'],'mtime'=>$stamp['mtime'],'domains'=>$names];
                // Both inodes are represented until the legacy draft rename is durable.
                $slots=$old===null?[$next]:[$old,$next];
                $this->write(self::DRAFT_WARMUP,['version'=>1,'epoch'=>$epoch,'slots'=>$slots],self::WARMUP_LIMIT);
                $this->syncDirectory();
            });
            $this->syncDirectory();
            return $hash;
        });
    }
    public function draft(): ?array
    { return $this->locked(fn()=>($p=$this->read('draft.json',65536))===null?null:AsusSmartDnsProfile::splitWarmup($p)[0],false); }

    private function draftBase(): ?array
    {
        $data=$this->read('draft.json',65536);
        if ($data===null) return null;
        $stamp=$this->regular($this->root.'/draft.json',65536);
        if ($stamp===null) throw new RuntimeException('invalid_state');
        [$profile]=AsusSmartDnsProfile::splitWarmup($data);
        return ['profile_hash'=>AsusSmartDnsProfile::hash($profile),'dev'=>$stamp['dev'],'ino'=>$stamp['ino'],
            'mtime'=>$stamp['mtime'],'profile'=>$profile];
    }
    private static function checkedWarmupNames(mixed $names): array
    {
        try {$normalized=AsusSmartDnsProfile::warmupDomains($names);}
        catch (AsusSmartDnsProfileError) {throw new RuntimeException('invalid_state');}
        if ($normalized!==$names) throw new RuntimeException('invalid_state');
        return $normalized;
    }
    private function draftWarmupState(): ?array
    {
        $stored=$this->read(self::DRAFT_WARMUP,self::WARMUP_LIMIT);
        if ($stored===null) return null;
        if (array_keys($stored)!==['version','epoch','slots'] || $stored['version']!==1 || !self::id($stored['epoch']) ||
            !is_array($stored['slots']) || !array_is_list($stored['slots']) || count($stored['slots'])>2) throw new RuntimeException('invalid_state');
        $identities=[];
        foreach ($stored['slots'] as $slot) {
            if (!is_array($slot) || array_keys($slot)!==['profile_hash','dev','ino','mtime','domains'] || !self::hash($slot['profile_hash']) ||
                !is_int($slot['dev']) || !is_int($slot['ino']) || $slot['ino']===0 || !is_int($slot['mtime'])) throw new RuntimeException('invalid_state');
            $key=$slot['dev'].':'.$slot['ino'];
            if (isset($identities[$key])) throw new RuntimeException('invalid_state');
            $identities[$key]=true;
            self::checkedWarmupNames($slot['domains']);
        }
        return $stored;
    }
    private static function boundDraftWarmup(?array $stored,?array $draft): ?array
    {
        if ($draft===null) return null;
        foreach ($stored['slots']??[] as $slot) {
            if ($slot['dev']===$draft['dev'] && $slot['ino']===$draft['ino'] && $slot['mtime']===$draft['mtime'] &&
                $slot['profile_hash']===$draft['profile_hash']) return $slot;
        }
        return null;
    }
    private static function profileWithWarmup(array $profile,array $names): array
    {
        if (!$names || ($profile['performance']['cache']??false)!==true) return $profile;
        $profile['performance']['cache_warmup_domains']=$names;
        return AsusSmartDnsProfile::normalize($profile);
    }
    public function portableDraft(): ?array
    {
        return $this->locked(function():?array{
            $draft=$this->draftBase();
            if ($draft===null) return null;
            try {
                $slot=self::boundDraftWarmup($this->draftWarmupState(),$draft);
                return self::profileWithWarmup($draft['profile'],$slot['domains']??[]);
            } catch (RuntimeException) {return $draft['profile'];}
        },false);
    }
    public static function checkDraftWarmupSnapshot(array $saved): void
    {
        if (array_keys($saved)!==['epoch','profile_hash','domains'] || !self::id($saved['epoch']) ||
            ($saved['profile_hash']!==null && !self::hash($saved['profile_hash'])) ||
            ($saved['profile_hash']===null && $saved['domains']!==[])) throw new RuntimeException('invalid_state');
        self::checkedWarmupNames($saved['domains']);
    }

    /** Restore the saved consent for the exact draft, even if its inode changed. */
    public function restoreDraftWarmup(?array $saved): void
    {
        $path=$this->root.'/'.self::DRAFT_WARMUP;
        if ($saved!==null) self::checkDraftWarmupSnapshot($saved);
        else {
            clearstatcache(true,$path);
            if (@lstat($path)===false) return;
        }
        $this->locked(function()use($saved,$path):void{
            $existing=$this->regular($path,self::WARMUP_LIMIT);
            if ($saved===null) {
                if ($existing!==null) {
                    if (!unlink($path)) throw new RuntimeException('storage_unavailable');
                    $this->syncDirectory();
                }
                return;
            }
            $draft=$this->draftBase();
            if (($draft['profile_hash']??null)!==$saved['profile_hash'] ||
                ($saved['domains'] && ($draft['profile']['performance']['cache']??false)!==true))
                throw new RuntimeException('invalid_state');
            $slots=$draft===null?[]:[['profile_hash'=>$draft['profile_hash'],'dev'=>$draft['dev'],'ino'=>$draft['ino'],
                'mtime'=>$draft['mtime'],'domains'=>$saved['domains']]];
            $next=['version'=>1,'epoch'=>$saved['epoch'],'slots'=>$slots];
            if ($existing!==null) {
                try {
                    $stored=$this->draftWarmupState();
                    $bound=self::boundDraftWarmup($stored,$draft);
                    if ($stored['epoch']===$saved['epoch'] &&
                        ($draft===null ? $stored['slots']===[] : ($bound['domains']??null)===$saved['domains'])) return;
                } catch (RuntimeException) {
                    // A private but damaged receipt can be replaced by the verified snapshot.
                }
            }
            $this->write(self::DRAFT_WARMUP,$next,self::WARMUP_LIMIT);
            $this->syncDirectory();
        });
    }

    /** A separate version lets import prove no intervening editor save, even when functional hashes match. */
    public function snapshotDraftWarmup(): array
    {
        return $this->locked(function():array{
            $draft=$this->draftBase();$stored=$this->draftWarmupState();
            $slot=self::boundDraftWarmup($stored,$draft);
            return ['epoch'=>$stored['epoch']??null,'profile_hash'=>$draft['profile_hash']??null,'domains'=>$slot['domains']??[]];
        },false);
    }
    public function compareAndSetDraftWarmup(?string $expectedEpoch,?string $expectedProfileHash,array $names,string $nextEpoch): bool
    {
        if (($expectedEpoch!==null && !self::id($expectedEpoch)) || !self::id($nextEpoch) || $nextEpoch===$expectedEpoch ||
            ($expectedProfileHash!==null && !self::hash($expectedProfileHash))) throw new RuntimeException('invalid_request');
        $names=AsusSmartDnsProfile::warmupDomains($names);
        return $this->locked(function()use($expectedEpoch,$expectedProfileHash,$names,$nextEpoch):bool{
            $draft=$this->draftBase();$stored=$this->draftWarmupState();
            if (($draft['profile_hash']??null)!==$expectedProfileHash) return false;
            if ($names) {
                if (($draft['profile']['performance']['cache']??false)!==true) throw new RuntimeException('invalid_request');
                self::profileWithWarmup($draft['profile'],$names);
            }
            $epoch=$stored['epoch']??null;
            if ($epoch===$nextEpoch) {
                $current=self::boundDraftWarmup($stored,$draft);
                return $draft===null?$stored['slots']===[]:($current!==null && $current['domains']===$names);
            }
            if ($epoch!==$expectedEpoch) return false;
            $slots=$draft===null?[]:[['profile_hash'=>$draft['profile_hash'],'dev'=>$draft['dev'],'ino'=>$draft['ino'],
                'mtime'=>$draft['mtime'],'domains'=>$names]];
            $this->write(self::DRAFT_WARMUP,['version'=>1,'epoch'=>$nextEpoch,'slots'=>$slots],self::WARMUP_LIMIT);
            $this->syncDirectory();
            return true;
        });
    }
    public function importWarmupReceipt(): ?array
    { return $this->locked(fn()=>$this->read(self::IMPORT_WARMUP,self::WARMUP_LIMIT),false); }
    public function writeImportWarmupReceipt(array $receipt): void
    {
        $this->locked(function()use($receipt):void{
            $this->write(self::IMPORT_WARMUP,$receipt,self::WARMUP_LIMIT);
            $this->syncDirectory();
        });
    }

    /** Layout is editor metadata. It neither changes the profile hash nor activates DNS. */
    public static function normalizeLayout(array $layout): array
    {
        $groups=$layout['groups']??null;
        if (count($layout)!==2 || ($layout['version']??null)!==1 ||
            !is_array($groups) || !array_is_list($groups) || count($groups)>16) {
            throw new RuntimeException('invalid_request');
        }
        $result=[];$seenGroups=[];$seenUpstreams=[];
        foreach ($groups as $group) {
            if (!is_array($group) || count($group)!==3 || !isset($group['id'],$group['name'],$group['upstreams']) ||
                !self::id($group['id']) || isset($seenGroups[$group['id']]) || !is_string($group['name']) ||
                !is_array($group['upstreams']) || !array_is_list($group['upstreams'])) {
                throw new RuntimeException('invalid_request');
            }
            $name=trim($group['name']);
            if (!preg_match('/^[^\p{Cc}\p{Zl}\p{Zp}]{1,64}$/uD',$name)) throw new RuntimeException('invalid_request');
            $seenGroups[$group['id']]=true;
            foreach ($group['upstreams'] as $id) {
                if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D',$id) ||
                    isset($seenUpstreams[$id]) || count($seenUpstreams)>=32) {
                    throw new RuntimeException('invalid_request');
                }
                $seenUpstreams[$id]=true;
            }
            $result[]=['id'=>$group['id'],'name'=>$name,'upstreams'=>$group['upstreams']];
        }
        return ['version'=>1,'groups'=>$result];
    }
    public function layout(): array
    {
        return $this->locked(function(){
            $saved=$this->read('layout.json',self::LAYOUT_LIMIT);
            return self::normalizeLayout($saved??['version'=>1,'groups'=>[]]);
        },false);
    }
    public function saveLayout(array $layout): array
    {
        $layout=self::normalizeLayout($layout);
        $this->locked(fn()=>$this->write('layout.json',$layout,self::LAYOUT_LIMIT));
        return $layout;
    }
    /** The enabled Keenetic resolver keeps its profile even while another draft is edited. */
    public function keeneticProfile(): ?array
    {
        return $this->locked(fn()=>$this->enabledKeeneticProfile(),false);
    }

    private function enabledKeeneticProfile(): ?array
    {
        $profile=$this->read('keenetic-enabled.json',65536)['profile']??null;
        return $profile===null ? null : AsusSmartDnsProfile::normalize($profile);
    }
    public function setKeeneticProfile(?array $profile): void
    {
        $this->locked(fn()=>$this->write('keenetic-enabled.json',
            ['profile'=>$profile===null ? null : AsusSmartDnsProfile::splitWarmup($profile)[0]],65536));
    }
    /** Resolve a journal-bound source without ever replacing the editor draft. */
    private function selectedProfile(array $binding,string $error): array
    {
        $source=$binding['profile_source']??'draft';
        if ($source==='draft') $profile=$this->read('draft.json',65536);
        elseif ($source==='confirmed') {
            $raw=$this->read('resume-intent.json',131072);$intent=$raw===null?null:self::checkedIntent($raw);
            if ($intent===null || ($binding['source_request_id']??null)!==$intent['source_request_id'] ||
                ($binding['engine_sha']??null)!==$intent['engine_sha']) throw new RuntimeException($error);
            $profile=$intent['profile'];
        } else throw new RuntimeException('invalid_state');
        if ($profile===null || !self::hash($binding['profile_hash']??null) ||
            !hash_equals(AsusSmartDnsProfile::hash($profile),$binding['profile_hash'])) throw new RuntimeException($error);
        return AsusSmartDnsProfile::splitWarmup($profile)[0];
    }
    public function candidate(array $binding): array
    { return $this->locked(fn()=>$this->selectedProfile($binding,($binding['profile_source']??'draft')==='draft'?'stale_draft':'stale_preview'),false); }
    private static function sourceFields(array $binding): array
    { return array_intersect_key($binding,array_flip(['profile_source','source_request_id','engine_sha'])); }
    /** Import/undo changes only the draft, including restoring its absence. */
    public function replaceDraft(?array $profile, ?string $expectedHash): ?string
    {
        if ($expectedHash!==null && !self::hash($expectedHash)) throw new RuntimeException('invalid_request');
        if ($profile!==null) $profile=AsusSmartDnsProfile::splitWarmup($profile)[0];
        $hash=$profile===null?null:AsusSmartDnsProfile::hash($profile);
        return $this->locked(function()use($profile,$hash,$expectedHash){
            $old=$this->read('draft.json',65536);
            $actual=$old===null?null:AsusSmartDnsProfile::hash(AsusSmartDnsProfile::normalize($old));
            if ($actual!==$expectedHash) throw new RuntimeException('stale_draft');
            if ($profile!==null) $this->write('draft.json',$profile,65536);
            elseif ($this->regular($this->root.'/draft.json',65536)!==null && !@unlink($this->root.'/draft.json')) throw new RuntimeException('storage_unavailable');
            return $hash;
        });
    }
    public function savePreview(array $preview): void
    {
        if (!self::id($preview['id']??null) || !self::hash($preview['profile_hash']??null) || !self::hash($preview['baseline_hash']??null) || !is_numeric($preview['expires_uptime']??null) || !is_finite((float)$preview['expires_uptime'])) throw new RuntimeException('invalid_request');
        $preview['boot']=$this->boot();
        $this->locked(function()use($preview){
            $job=$this->journal()['job'];
            // Only a root-started validation journal can select saved consent.
            if (isset($preview['profile_source'])) throw new RuntimeException('invalid_request');
            if (($job['state']??null)==='validating') $preview+=self::sourceFields($job);
            $this->selectedProfile($preview,'stale_preview');
            if ($job!==null && in_array($job['state'],self::LIVE,true)) {
                if ($job['state']!=='validating') throw new RuntimeException('busy');
                if ($job['profile_hash']!==$preview['profile_hash'] || $job['baseline_hash']!==$preview['baseline_hash']) throw new RuntimeException('stale_preview');
                $preview['validation_request_id']=$job['request_id'];
            }
            $this->write('preview.json',$preview,131072);
        });
    }
    private function checkedPreview(string $id): array
    {
        $p=$this->read('preview.json',131072);
        if ($p===null || !self::id($id) || ($p['id']??null)!==$id || ($p['boot']??null)!==$this->boot() || !self::hash($p['profile_hash']??null) || !self::hash($p['baseline_hash']??null) || !is_numeric($p['expires_uptime']??null) || !is_finite((float)$p['expires_uptime']) || $this->now()>=(float)$p['expires_uptime']) throw new RuntimeException('stale_preview');
        $this->selectedProfile($p,'stale_preview');
        if (isset($p['validation_request_id'])) {
            $job=$this->journal()['job'];
            if (($job['state']??null)!=='preview_ready' || ($job['request_id']??null)!==$p['validation_request_id'] || ($job['preview_id']??null)!==$id) throw new RuntimeException('stale_preview');
        }
        return self::withDnsAnswer($p);
    }

    private static function withDnsAnswer(array $p): array
    {
        $p['dns_answered']=false;
        foreach ($p['checks']??[] as $check) {
            if (($check['stage']??null)==='profile' && ($check['name']??null)==='example.com' && ($check['ok']??null)===true) {
                $p['dns_answered']=true;
                break;
            }
        }
        return $p;
    }
    public function preview(string $id): array { return $this->locked(fn()=>$this->checkedPreview($id),false); }
    private function publicStatus(array $j, ?array $job=null): array
    {
        $v=$job??$j['job']; $left=null;
        if (($v['state']??'')==='awaiting_confirmation' && isset($v['deadline_uptime'])) $left=max(0,(int)ceil((float)$v['deadline_uptime']-$this->now()));
        return ['schema_version'=>1,'state'=>$v['state']??'idle','request_id'=>$v['request_id']??null,'code'=>$v['code']??null,
            'preview_id'=>($v['state']??'')==='preview_ready'?($v['preview_id']??null):null,
            'active_profile_hash'=>$j['active']['profile_hash']??null,'deadline_remaining_s'=>$left,'checks'=>$v['checks']??[],'conflicts'=>$v['conflicts']??[]];
    }
    public function beginValidation(string $requestId, string $profileHash, string $baselineHash,string $source='draft',?array $retry=null): array
    {
        if (!self::id($requestId) || !self::hash($profileHash) || !self::hash($baselineHash) || !in_array($source,['draft','confirmed'],true)) throw new RuntimeException('invalid_request');
        return $this->locked(function()use($requestId,$profileHash,$baselineHash,$source,$retry){
            $j=$this->journal();
            // The one boot retry must not consume any preview published after its stock proof.
            if ($retry!==null && ($source!=='confirmed' || $j['active']!==null || $j['job']!==$retry['job'] ||
                $baselineHash!==$retry['preview']['baseline_hash'] || $profileHash!==$retry['preview']['profile_hash'] ||
                in_array($this->liveEdit()['state']??null,['validating','applying','conflict'],true) ||
                $this->checkedPreview($retry['preview']['id'])!==$retry['preview'])) throw new RuntimeException('stale_preview');
            $binding=['profile_hash'=>$profileHash];
            if ($source==='confirmed') {
                $raw=$this->read('resume-intent.json',131072);$intent=$raw===null?null:self::checkedIntent($raw);
                if ($intent===null) throw new RuntimeException('stale_preview');
                $binding+=['profile_source'=>'confirmed','source_request_id'=>$intent['source_request_id'],'engine_sha'=>$intent['engine_sha']];
            }
            $this->selectedProfile($binding,$source==='draft'?'stale_draft':'stale_preview');
            foreach (array_filter(array_merge([$j['job']],$j['history'])) as $job) if ($job['request_id']===$requestId) {
                if ($job['profile_hash']!==$profileHash || $job['baseline_hash']!==$baselineHash || self::sourceFields($job)!==self::sourceFields($binding)) throw new RuntimeException('request_conflict');
                return $this->publicStatus($j,$job);
            }
            if ($j['job']!==null && in_array($j['job']['state'],self::LIVE,true)) throw new RuntimeException('busy');
            // Invalidate first: a failed journal write must never leave an old
            // preview eligible after a new validation attempt.
            if ($this->regular($this->root.'/preview.json',131072)!==null && !unlink($this->root.'/preview.json')) throw new RuntimeException('invalid_state');
            if ($j['job']!==null) {array_unshift($j['history'],$j['job']);$j['history']=array_slice($j['history'],0,16);}
            $j['job']=['request_id'=>$requestId,'state'=>'validating','code'=>null,'profile_hash'=>$profileHash,'baseline_hash'=>$baselineHash,'preview_id'=>null,'boot'=>$this->boot(),'started_uptime'=>$this->now(),'backup_id'=>null]+self::sourceFields($binding);
            $this->write('state.json',$j); return $this->publicStatus($j);
        });
    }
    public function begin(string $requestId, string $profileHash, string $baselineHash): array
    {
        if (!self::id($requestId) || !self::hash($profileHash) || !self::hash($baselineHash)) throw new RuntimeException('invalid_request');
        return $this->locked(function()use($requestId,$profileHash,$baselineHash){
            $j=$this->journal();
            foreach (array_filter(array_merge([$j['job']],$j['history'])) as $job) if ($job['request_id']===$requestId) {
                if ($job['profile_hash']!==$profileHash || $job['baseline_hash']!==$baselineHash) throw new RuntimeException('request_conflict');
                return $this->publicStatus($j,$job);
            }
            if ($j['job']!==null && in_array($j['job']['state'],self::LIVE,true)) throw new RuntimeException('busy');
            $p=$this->read('preview.json',131072); if ($p===null) throw new RuntimeException('stale_preview');
            $p=$this->checkedPreview($p['id']);
            if ($p['profile_hash']!==$profileHash || $p['baseline_hash']!==$baselineHash) throw new RuntimeException('stale_preview');
            if ($j['job']!==null) {array_unshift($j['history'],$j['job']);$j['history']=array_slice($j['history'],0,16);}
            $j['job']=['request_id'=>$requestId,'state'=>'applying','code'=>null,'profile_hash'=>$profileHash,'baseline_hash'=>$baselineHash,'preview_id'=>$p['id'],'boot'=>$this->boot(),'started_uptime'=>$this->now(),'backup_id'=>null]+self::sourceFields($p);
            $this->write('state.json',$j); return $this->publicStatus($j);
        });
    }
    private function liveEdit(): ?array
    {
        $v=$this->read('live-operation.json',4096);
        if ($v===null) return null;
        $fields=array_merge(self::LIVE_EDIT_PUBLIC,['validation_request_id','baseline_hash','boot']);
        if (array_keys($v)!==$fields || $v['schema_version']!==1 || !in_array($v['state'],self::LIVE_EDIT_STATES,true)
            || !self::id($v['request_id']) || !self::id($v['validation_request_id']) || !self::hash($v['profile_hash'])
            || !self::hash($v['active_profile_hash']) || ($v['preview_id']!==null && !self::id($v['preview_id']))
            || ($v['baseline_hash']!==null && !self::hash($v['baseline_hash'])) || !is_string($v['boot'])
            || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v['boot'])
            || ($v['code']!==null && (!is_string($v['code']) || !preg_match('/^[a-z0-9_]{1,64}$/D',$v['code'])))
            || (($v['preview_id']===null)!==($v['baseline_hash']===null))
            || (in_array($v['state'],['preview_ready','applying','applied','rolled_back','conflict'],true) && $v['preview_id']===null)) {
            throw new RuntimeException('invalid_state');
        }
        return $v;
    }

    private static function publicLive(array $v): array
    {
        return array_intersect_key($v,array_flip(self::LIVE_EDIT_PUBLIC));
    }

    public function liveOperation(): ?array
    {
        return $this->locked(fn()=>($v=$this->liveEdit())===null?null:self::publicLive($v),false);
    }

    private function isPendingLiveValidation(?array $v): bool
    {
        return ($v['state']??null)==='validating' && $v['request_id']===$v['validation_request_id'] && $v['boot']===$this->boot();
    }

    public function pendingLiveValidation(): ?array
    {
        return $this->locked(function():?array{
            $v=$this->liveEdit();
            return $this->isPendingLiveValidation($v)?self::publicLive($v):null;
        },false);
    }

    private function priorBootObservation(?array $v): ?array
    {
        if (($v['state']??null)!=='validating' || $v['request_id']!==$v['validation_request_id'] || !self::observationOnly($v)) return null;
        $boot=$this->boot();
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$boot) || $v['boot']===$boot) return null;
        return ['operation'=>self::publicLive($v),'boot'=>$v['boot']];
    }

    /** A previous-boot observation cannot retain a validator or a native lease. */
    public function priorBootLiveObservation(): ?array
    { return $this->locked(fn()=>$this->priorBootObservation($this->liveEdit()),false); }

    public function interruptPriorBootLiveObservation(array $expected): void
    {
        $this->locked(function()use($expected):void{
            $v=$this->liveEdit();
            if ($this->priorBootObservation($v)===$expected) $this->markLiveValidationFailed($v,'interrupted');
        });
    }

    /** Only the authenticated worker may settle its observed diagnostic failure. */
    public function failLiveObservation(array $expected,string $code): void
    {
        if (!preg_match('/^[a-z0-9_]{1,64}$/D',$code)) throw new RuntimeException('invalid_request');
        $this->locked(function()use($expected,$code):void{
            $v=$this->liveEdit();
            if (!$this->isPendingLiveValidation($v) || !self::observationOnly($v) || self::publicLive($v)!==$expected) return;
            $this->markLiveValidationFailed($v,$code);
        });
    }

    /** Mark just the exact interrupted validation without changing the selected profile. */
    public function failLiveValidation(array $expected,string $code): void
    {
        if (!in_array($code,['interrupted','timed_out','launch_failed'],true)) throw new RuntimeException('invalid_request');
        $this->locked(function()use($expected,$code):void{
            $v=$this->liveEdit();
            if (!$this->isPendingLiveValidation($v) || self::publicLive($v)!==$expected) return;
            if (!self::observationOnly($v)) {
                $j=$this->journal();
                if (($j['job']['state']??null)!=='confirmed' ||
                    ($j['job']['profile_hash']??null)!==$v['active_profile_hash'] ||
                    ($j['active']['profile_hash']??null)!==$v['active_profile_hash']) return;
            }
            $this->markLiveValidationFailed($v,$code);
        });
    }

    private function markLiveValidationFailed(array $v,string $code): void
    {
        $v['state']='failed';$v['code']=$code;
        $this->write('live-operation.json',$v,4096);
    }

    /** A profile hash survives a restart. These verified native fields identify one runtime. */
    public static function liveRuntimeKey(?array $native): ?string
    {
        if (($native['schema']??null)!=='2' || ($native['phase']??null)!=='confirmed' ||
            !self::id($native['request_id']??null) || !self::id($native['runtime_request_id']??null) ||
            !self::hash($native['profile_hash']??null) || !in_array($native['runtime_port']??null,['6054','6055'],true)) return null;
        $fields=['boot_id'=>'/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',
            'guard_pid'=>'/^[1-9][0-9]{0,9}$/D','guard_ticks'=>'/^[1-9][0-9]{0,19}$/D',
            'runtime_pid'=>'/^[1-9][0-9]{0,9}$/D','runtime_ticks'=>'/^[1-9][0-9]{0,19}$/D',
            'runtime_pointer'=>'/^(?:0|[1-9][0-9]{0,19}):[1-9][0-9]{0,19}:[a-f0-9]{64}$/D',
            'runtime_exe'=>'~^/[^\x00\t\r\n]{1,4095}$~D'];
        foreach ($fields as $key=>$format) {
            if (!is_string($native[$key]??null) || !preg_match($format,$native[$key])) return null;
        }
        foreach (['guard_pid','runtime_pid'] as $key) if ((float)$native[$key]<2 || (float)$native[$key]>2147483647) return null;
        $values=[];
        foreach (['request_id','runtime_request_id','profile_hash','runtime_port',...array_keys($fields)] as $key) $values[]=$native[$key];
        return hash('sha256',implode("\t",$values));
    }

    private static function observationOnly(array $operation): bool
    { return $operation['profile_hash']===$operation['active_profile_hash']; }

    private function confirmedObservation(array $operation,?array $native): array
    {
        $key=self::liveRuntimeKey($native);$j=$this->journal();$job=$j['job'];$active=$j['active'];
        if ($key===null || $native['boot_id']!==$this->boot() || ($job['state']??null)!=='confirmed' ||
            ($job['request_id']??null)!==$native['request_id'] ||
            ($job['runtime_request_id']??$job['request_id'])!==$native['runtime_request_id'] ||
            ($job['profile_hash']??null)!==$native['profile_hash'] || ($active['profile_hash']??null)!==$native['profile_hash'] ||
            ($job['backup_id']??null)!==($active['backup_id']??null) || $native['profile_hash']!==$operation['active_profile_hash'] ||
            !is_array($active['profile']??null)) throw new RuntimeException('stale_state');
        try {$profile=AsusSmartDnsProfile::normalize($active['profile']);}
        catch (AsusSmartDnsProfileError) {throw new RuntimeException('stale_state');}
        if (!hash_equals($operation['profile_hash'],AsusSmartDnsProfile::hash($profile))) throw new RuntimeException('stale_state');
        return ['profile'=>$profile,'binding'=>['validation_request_id'=>$operation['validation_request_id'],'runtime_key'=>$key]];
    }

    private function liveSource(array $operation,?array $native,string $draftError): array
    {
        if (!self::observationOnly($operation)) return $this->selectedProfile($operation,$draftError);
        $source=$this->confirmedObservation($operation,$native);
        $held=$this->read(self::LIVE_OBSERVATION,self::LIVE_PREVIEW_LIMIT);
        if (!is_array($held) || array_keys($held)!==['binding','preview_record'] || $held['binding']!==$source['binding']) {
            throw new RuntimeException('stale_state');
        }
        return $source['profile'];
    }

    private function hasApplicableLivePreview(?array $operation,string $activeHash): bool
    {
        if (($operation['state']??null)!=='preview_ready' || self::observationOnly($operation) ||
            $operation['active_profile_hash']!==$activeHash) return false;
        try {
            $this->selectedProfile($operation,'stale_draft');
            $this->requireLiveDnsAnswer($operation,$operation['preview_id'],true);
            return true;
        } catch (RuntimeException $error) {
            if (in_array($error->getMessage(),['stale_draft','stale_preview','dns_validation_failed'],true)) return false;
            throw $error;
        }
    }

    /** Live edits have their own journal so validation never replaces a running job. */
    public function beginLive(string $id,string $profileHash,string $activeHash,?callable $reserveLaunch=null,?array $native=null): array
    {
        if (!self::id($id) || !self::hash($profileHash) || !self::hash($activeHash)) throw new RuntimeException('invalid_request');
        return $this->locked(function()use($id,$profileHash,$activeHash,$reserveLaunch,$native){
            $v=$this->liveEdit();
            if (($v['validation_request_id']??null)===$id) {
                if ($v['profile_hash']!==$profileHash || $v['active_profile_hash']!==$activeHash) throw new RuntimeException('request_conflict');
                if (self::observationOnly($v)) $this->liveSource($v,$native,'stale_state');
                return self::publicLive($v);
            }
            if (in_array($v['state']??null,['validating','applying','conflict'],true)) throw new RuntimeException('busy');
            if (($this->journal()['active']['profile_hash']??null)!==$activeHash) throw new RuntimeException('stale_state');
            if ($profileHash===$activeHash && $this->hasApplicableLivePreview($v,$activeHash)) throw new RuntimeException('busy');
            $v=['schema_version'=>1,'state'=>'validating','request_id'=>$id,'preview_id'=>null,'profile_hash'=>$profileHash,
                'active_profile_hash'=>$activeHash,'code'=>null,'validation_request_id'=>$id,'baseline_hash'=>null,'boot'=>$this->boot()];
            $observation=self::observationOnly($v)?$this->confirmedObservation($v,$native):null;
            if ($observation===null) $this->selectedProfile($v,'stale_draft');
            if ($reserveLaunch!==null) $reserveLaunch($v);
            if ($observation!==null) {
                // Keep both the journal schema and the regular apply preview readable by older panels.
                $this->write(self::LIVE_OBSERVATION,['binding'=>$observation['binding'],'preview_record'=>null],self::LIVE_PREVIEW_LIMIT);
            }
            $this->write('live-operation.json',$v,4096);
            return self::publicLive($v);
        });
    }

    public function livePreviewReady(string $id,string $previewId,string $baselineHash): array
    {
        if (!self::id($id) || !self::id($previewId) || !self::hash($baselineHash)) throw new RuntimeException('invalid_request');
        return $this->locked(function()use($id,$previewId,$baselineHash){
            $v=$this->liveValidation($id);
            $this->liveSource($v,null,'stale_draft');
            return $this->markLivePreviewReady($v,$previewId,$baselineHash);
        });
    }

    private function liveValidation(string $id,bool $allowReady=false): array
    {
        $v=$this->liveEdit();
        if ($v===null || $v['request_id']!==$id || $v['validation_request_id']!==$id || $v['boot']!==$this->boot() ||
            ($v['state']!=='validating' && !($allowReady && $v['state']==='preview_ready')) ||
            ($this->journal()['active']['profile_hash']??null)!==$v['active_profile_hash']) {
            throw new RuntimeException('stale_state');
        }
        return $v;
    }

    public function liveCandidate(string $id,?array $native=null): array
    { return $this->locked(fn()=>$this->liveSource($this->liveValidation($id),$native,'stale_draft'),false); }

    private function markLivePreviewReady(array $v,string $previewId,string $baselineHash): array
    {
        $v['state']='preview_ready';$v['preview_id']=$previewId;$v['baseline_hash']=$baselineHash;
        $this->write('live-operation.json',$v,4096);
        return self::publicLive($v);
    }

    private static function isLivePreview(array $preview): bool
    {
        if (($preview['schema_version']??null)!==1 || !self::id($preview['id']??null) ||
            !self::hash($preview['profile_hash']??null) || !self::hash($preview['baseline_hash']??null) ||
            !is_string($preview['config']??null) || ($preview['service_success_tested']??null)!==false ||
            !in_array($preview['scope']??null,['configuration_only','dns_only'],true) ||
            !is_numeric($preview['expires_uptime']??null) || !is_finite((float)$preview['expires_uptime'])) {
            return false;
        }
        foreach (['groups','overlaps','checks'] as $field) {
            if (!is_array($preview[$field]??null) || !array_is_list($preview[$field])) return false;
        }
        return true;
    }

    public function saveLivePreview(string $validationId,array $preview,?array $native=null): array
    {
        if (!self::id($validationId) || !self::isLivePreview($preview)) throw new RuntimeException('invalid_request');
        $preview=array_intersect_key($preview,array_flip(self::LIVE_PREVIEW_FIELDS));
        $preview['expires_uptime']=(float)$preview['expires_uptime'];
        return $this->locked(function()use($validationId,$preview,$native){
            $v=$this->liveValidation($validationId,true);
            $this->liveSource($v,$native,'stale_draft');
            if ($v['profile_hash']!==$preview['profile_hash']) throw new RuntimeException('stale_preview');
            $now=$this->now();
            if ($preview['expires_uptime']>$now+self::LIVE_PREVIEW_TTL) throw new RuntimeException('invalid_request');
            if ($preview['expires_uptime']<=$now) throw new RuntimeException('stale_preview');
            if ($v['state']==='preview_ready') {
                $saved=$this->checkedLivePreview($v,$preview['id'],true);
                if (json_encode($saved,JSON_THROW_ON_ERROR)!==json_encode($preview,JSON_THROW_ON_ERROR)) {
                    throw new RuntimeException('request_conflict');
                }
                return self::publicLive($v);
            }
            $record=['schema_version'=>1,'validation_request_id'=>$validationId,'active_profile_hash'=>$v['active_profile_hash'],
                'boot'=>$v['boot'],'preview'=>$preview];
            // Until the live operation refers to this payload, readers cannot use it.
            if (self::observationOnly($v)) {
                $observation=$this->read(self::LIVE_OBSERVATION,self::LIVE_PREVIEW_LIMIT);
                $observation['preview_record']=$record;
                $this->write(self::LIVE_OBSERVATION,$observation,self::LIVE_PREVIEW_LIMIT);
            } else $this->write('live-preview.json',$record,self::LIVE_PREVIEW_LIMIT);
            return $this->markLivePreviewReady($v,$preview['id'],$preview['baseline_hash']);
        });
    }

    private function checkedLivePreview(array $v,string $previewId,bool $fresh): array
    {
        $record=self::observationOnly($v)
            ? ($this->read(self::LIVE_OBSERVATION,self::LIVE_PREVIEW_LIMIT)['preview_record']??null)
            : $this->read('live-preview.json',self::LIVE_PREVIEW_LIMIT);
        $preview=$record['preview']??null;
        if ($v['preview_id']!==$previewId || $v['boot']!==$this->boot() ||
            ($record['schema_version']??null)!==1 || ($record['boot']??null)!==$v['boot'] ||
            ($record['validation_request_id']??null)!==$v['validation_request_id'] ||
            ($record['active_profile_hash']??null)!==$v['active_profile_hash'] ||
            !is_array($preview) || !self::isLivePreview($preview) || $preview['id']!==$previewId ||
            $preview['profile_hash']!==$v['profile_hash'] || $preview['baseline_hash']!==$v['baseline_hash']) {
            throw new RuntimeException('stale_preview');
        }
        if ($fresh) {
            $now=$this->now();
            $deadline=(float)$preview['expires_uptime'];
            if ($deadline<=$now || $deadline>$now+self::LIVE_PREVIEW_TTL) throw new RuntimeException('stale_preview');
        }
        return array_intersect_key($preview,array_flip(self::LIVE_PREVIEW_FIELDS));
    }

    private function requireLiveDnsAnswer(array $v,string $previewId,bool $fresh): void
    {
        if (!self::withDnsAnswer($this->checkedLivePreview($v,$previewId,$fresh))['dns_answered']) {
            throw new RuntimeException('dns_validation_failed');
        }
    }

    public function livePreview(string $previewId,string $activeHash,?array $native=null): array
    {
        if (!self::id($previewId) || !self::hash($activeHash)) throw new RuntimeException('invalid_request');
        return $this->locked(function()use($previewId,$activeHash,$native){
            $v=$this->liveEdit();
            if ($v===null || $v['state']!=='preview_ready' || $v['active_profile_hash']!==$activeHash ||
                ($this->journal()['active']['profile_hash']??null)!==$activeHash) throw new RuntimeException('stale_preview');
            if (self::observationOnly($v)) $this->liveSource($v,$native,'stale_preview');
            $preview=$this->checkedLivePreview($v,$previewId,true);
            if (!self::observationOnly($v)) $this->liveSource($v,$native,'stale_preview');
            return self::withDnsAnswer($preview);
        },false);
    }

    public function claimLive(string $id,string $previewId,string $profileHash,string $baselineHash,string $activeHash,
        bool $requireStoredPreview=false): array
    {
        if (!self::id($id) || !self::id($previewId) || !self::hash($profileHash) || !self::hash($baselineHash)
            || !self::hash($activeHash) || hash_equals($profileHash,$activeHash)) throw new RuntimeException('invalid_request');
        return $this->locked(function()use($id,$previewId,$profileHash,$baselineHash,$activeHash,$requireStoredPreview){
            $v=$this->liveEdit();
            if ($v===null || $v['preview_id']!==$previewId || $v['profile_hash']!==$profileHash
                || $v['baseline_hash']!==$baselineHash || $v['active_profile_hash']!==$activeHash) throw new RuntimeException('stale_preview');
            if ($v['request_id']===$id && !in_array($v['state'],['validating','preview_ready'],true)) {
                if ($requireStoredPreview) $this->requireLiveDnsAnswer($v,$previewId,false);
                return self::publicLive($v);
            }
            if ($v['state']!=='preview_ready' || $v['boot']!==$this->boot()
                || ($this->journal()['active']['profile_hash']??null)!==$activeHash) throw new RuntimeException('stale_state');
            $this->selectedProfile($v,'stale_draft');
            if ($requireStoredPreview) $this->requireLiveDnsAnswer($v,$previewId,true);
            $v['state']='applying';$v['request_id']=$id;
            $this->write('live-operation.json',$v,4096);
            return self::publicLive($v);
        });
    }

    /** Read consent for an exact, same-boot apply that was already claimed. */
    public function claimedLiveApply(?string $requestId=null): ?array
    {
        if ($requestId!==null && !self::id($requestId)) throw new RuntimeException('invalid_request');
        return $this->locked(function()use($requestId){
            $v=$this->liveEdit();
            if ($v===null || self::observationOnly($v) || $v['state']!=='applying' || $v['boot']!==$this->boot() ||
                ($requestId!==null && $v['request_id']!==$requestId)) return null;
            $journal=$this->journal();
            if (($journal['job']['state']??null)!=='confirmed' ||
                ($journal['active']['profile_hash']??null)!==$v['active_profile_hash']) return null;
            $this->requireLiveDnsAnswer($v,$v['preview_id'],false);
            return self::publicLive($v);
        },false);
    }

    /** The caller reads the native receipt before projecting the result. */
    public function finishLive(string $id,string $state,?string $code): array
    {
        if (!self::id($id) || !in_array($state,['applied','failed','rolled_back','conflict'],true)
            || ($code!==null && !preg_match('/^[a-z0-9_]{1,64}$/D',$code))) throw new RuntimeException('invalid_request');
        return $this->locked(function()use($id,$state,$code){
            $v=$this->liveEdit();
            if ($v===null || $v['request_id']!==$id || $v['boot']!==$this->boot()) throw new RuntimeException('stale_state');
            if ($v['state']===$state && $v['code']===$code) return self::publicLive($v);
            if ($v['state']!=='applying' && ($state!=='failed' || !in_array($v['state'],['validating','preview_ready'],true))) {
                throw new RuntimeException('stale_state');
            }
            $active=$this->journal()['active']['profile_hash']??null;
            if (($state==='applied' && $active!==$v['profile_hash'])
                || (in_array($state,['failed','rolled_back'],true) && $active!==$v['active_profile_hash'])) throw new RuntimeException('stale_state');
            $v['state']=$state;$v['code']=$code;
            $this->write('live-operation.json',$v,4096);
            return self::publicLive($v);
        });
    }

    /** Publish the profile proved by the native commit. Keep the original firmware fallback. */
    public function commitLive(string $id,array $profile,array $native): array
    {
        if (!self::id($id)) throw new RuntimeException('invalid_request');
        [$profile]=AsusSmartDnsProfile::splitWarmup($profile);
        $hash=AsusSmartDnsProfile::hash($profile);
        return $this->locked(function()use($id,$profile,$hash,$native){
            $v=$this->liveEdit();$j=$this->journal();$job=$j['job'];$active=$j['active'];
            if ($v===null || $v['request_id']!==$id || !in_array($v['state'],['applying','applied'],true)
                || $v['boot']!==$this->boot() || $v['profile_hash']!==$hash || ($job['state']??null)!=='confirmed'
                || ($native['schema']??null)!=='2' || ($native['phase']??null)!=='confirmed'
                || ($native['boot_id']??null)!==$v['boot'] || ($native['runtime_request_id']??null)!==$id
                || ($native['request_id']??null)!==$job['request_id'] || ($native['profile_hash']??null)!==$hash
                || !in_array($native['runtime_port']??null,['6054','6055'],true) || $active===null
                || $active['backup_id']!==$job['backup_id']) {
                throw new RuntimeException('stale_state');
            }
            $already=$active['profile_hash']===$hash && $job['profile_hash']===$hash && ($job['runtime_request_id']??null)===$id;
            if (!$already) {
                if ($v['state']!=='applying' || $active['profile_hash']!==$v['active_profile_hash']
                    || $job['profile_hash']!==$v['active_profile_hash']) throw new RuntimeException('stale_state');
                $j['active']=['profile'=>$profile,'profile_hash'=>$hash,'backup_id'=>$active['backup_id']];
                $j['job']=array_replace($job,['profile_hash'=>$hash,'runtime_request_id'=>$id]);
                $this->write('state.json',$j);
            }
            if ($v['state']!=='applied') {
                $v['state']='applied';$v['code']=null;
                $this->write('live-operation.json',$v,4096);
            }
            return self::publicLive($v);
        });
    }

    public function status(): array { return $this->locked(fn()=>$this->publicStatus($this->journal()),false); }
    /** One consistent internal read; raw job/profile metadata never goes to HTTP. */
    public function view(): array
    {
        return $this->locked(function(){
            $j=$this->journal();$live=$this->liveEdit();
            return ['status'=>$this->publicStatus($j),'job'=>$j['job'],'active'=>$j['active'],
                'live_operation'=>$live===null?null:self::publicLive($live)];
        },false);
    }
    /** Internal replay lookup: never replace a newer job to answer a lost reply. */
    public function receipt(string $requestId): ?array
    {
        if (!self::id($requestId)) throw new RuntimeException('invalid_request');
        return $this->locked(function()use($requestId){
            $j=$this->journal();
            foreach (array_filter(array_merge([$j['job']],$j['history'])) as $job) if ($job['request_id']===$requestId)
                return ['job'=>$job,'status'=>$this->publicStatus($j,$job)];
            return null;
        },false);
    }
    /** Internal trusted owner metadata, not exposed by HTTP status. */
    public function transaction(): ?array { return $this->locked(fn()=>$this->journal()['job'],false); }
    public function transition(string $requestId, array $expectedStates, array $patch): array
    {
        return $this->locked(function()use($requestId,$expectedStates,$patch){
            $j=$this->journal(); $v=$j['job'];
            if ($v===null || $v['request_id']!==$requestId || !in_array($v['state'],$expectedStates,true)) throw new RuntimeException('stale_state');
            $allowed=['state','code','checks','conflicts','deadline_uptime','identity','guard_identity','backup_id','engine_sha','active','preview_id'];
            foreach ($patch as $key=>$value) if (!in_array($key,$allowed,true)) throw new RuntimeException('invalid_request');
            if (array_key_exists('preview_id',$patch) && !self::id($patch['preview_id'])) throw new RuntimeException('invalid_request');
            if (isset($patch['state']) && !in_array($patch['state'],self::STATES,true)) throw new RuntimeException('invalid_request');
            if (isset($patch['code']) && (!is_string($patch['code']) || !preg_match('/^[a-z0-9_]{1,64}$/D',$patch['code']))) throw new RuntimeException('invalid_request');
            if (array_key_exists('active',$patch)) {
                $a=$patch['active'];
                if ($a!==null && (!is_array($a) || !self::hash($a['profile_hash']??'') || !self::id($a['backup_id']??'') || !hash_equals(AsusSmartDnsProfile::hash($a['profile']??[]),$a['profile_hash']))) throw new RuntimeException('invalid_state');
                if ($a!==null) [$a['profile']]=AsusSmartDnsProfile::splitWarmup($a['profile']);
                $j['active']=$a; unset($patch['active']);
            }
            $j['job']=array_replace($v,$patch); $this->write('state.json',$j); return $this->publicStatus($j);
        });
    }
    public function backup(array $snapshot): string
    {
        return $this->saveBackup($snapshot,false);
    }
    /** Keep the latest automatic rollback image beside the ordinary backup history. */
    public function backupForResume(string $requestId, array $snapshot): string
    {
        return $this->locked(function() use ($requestId,$snapshot) {
            $journal=$this->journal(); $job=$journal['job'];
            if (($job['request_id']??null)!==$requestId || $job['state']!=='applying' ||
                ($job['profile_source']??null)!=='confirmed' || $job['backup_id']!==null || $journal['active']!==null) {
                throw new RuntimeException('stale_state');
            }
            $slot=$this->read(self::RESUME_BACKUP,1024);
            if ($slot!==null) {
                if (array_keys($slot)!==['id'] || !self::id($slot['id'])) throw new RuntimeException('invalid_state');
                if (!in_array($slot['id'],$journal['backups'],true)) {
                    $previous=$this->root.'/backup-'.$slot['id'].'.json';
                    if ($this->regular($previous,self::BACKUP_LIMIT)!==null && !unlink($previous)) {
                        throw new RuntimeException('storage_unavailable');
                    }
                }
            }
            $id=bin2hex(random_bytes(16)); $name='backup-'.$id.'.json';
            if (in_array($id,$journal['backups'],true) || $this->regular($this->root.'/'.$name,self::BACKUP_LIMIT)!==null) {
                throw new RuntimeException('invalid_state');
            }
            // Reserve the ID before writing, so interrupted runs can retire their own file.
            $this->write(self::RESUME_BACKUP,['id'=>$id],1024);
            $this->syncDirectory();
            $this->write($name,$snapshot,self::BACKUP_LIMIT);
            $this->syncDirectory();
            $journal['job']['backup_id']=$id;
            $this->write('state.json',$journal);
            $this->syncDirectory();
            return $id;
        });
    }
    /** Save every source before mode changes, without binding it as the DNS rollback image. */
    public function backupPermissions(array $files): string
    {
        return $this->saveBackup(self::permissionSnapshot($files),true);
    }

    /** Keep automatic upgrade repairs separate from user and connection backups. */
    public function backupUpgradePermissions(array $files): void
    {
        $snapshot=self::permissionSnapshot($files);
        $limit=self::PERMISSION_BACKUP_LIMIT;
        if (strlen(json_encode($snapshot,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))>$limit) {
            throw new RuntimeException('output_limit');
        }
        $historyLimit=self::UPGRADE_PERMISSION_BACKUP_COUNT*$limit+self::UPGRADE_PERMISSION_BACKUP_COUNT+1;
        $this->locked(function() use ($snapshot,$historyLimit): void {
            $history=$this->read(self::UPGRADE_PERMISSION_BACKUPS,$historyLimit)??[];
            if (!array_is_list($history) || count($history)>self::UPGRADE_PERMISSION_BACKUP_COUNT) {
                throw new RuntimeException('invalid_state');
            }
            array_unshift($history,$snapshot);
            $this->write(self::UPGRADE_PERMISSION_BACKUPS,array_slice($history,0,self::UPGRADE_PERMISSION_BACKUP_COUNT),$historyLimit);
            $this->syncDirectory();
        });
    }

    private static function permissionSnapshot(array $files): array
    {
        $snapshot=['schema_version'=>1,'purpose'=>'dns_include_permissions','files'=>[]];
        foreach ($files as $path=>$entry) {
            $snapshot['files'][$path]=['base64'=>base64_encode($entry['value']),'fingerprint'=>$entry['fingerprint']];
        }
        return $snapshot;
    }
    private function saveBackup(array $snapshot,bool $permissions): string
    {
        return $this->locked(function()use($snapshot,$permissions){
            $j=$this->journal(); $id=bin2hex(random_bytes(16));
            $this->write('backup-'.$id.'.json',$snapshot,$permissions?self::PERMISSION_BACKUP_LIMIT:self::BACKUP_LIMIT);
            array_unshift($j['backups'],$id);
            if (!$permissions && $j['job']!==null && in_array($j['job']['state'],self::LIVE,true) && $j['job']['backup_id']===null) $j['job']['backup_id']=$id;
            $keep=array_unique(array_filter(array_merge(array_slice($j['backups'],0,3),[$j['job']['backup_id']??null,$j['active']['backup_id']??null])));
            $remove=array_diff($j['backups'],$keep); $j['backups']=array_values(array_intersect($j['backups'],$keep));
            $this->write('state.json',$j);
            if ($permissions && function_exists('fsync')) {
                $directory=@fopen($this->root,'r');
                if (!$directory) throw new RuntimeException('storage_unavailable');
                try { if (!@fsync($directory)) throw new RuntimeException('storage_unavailable'); }
                finally { fclose($directory); }
            }
            foreach ($remove as $old) {if (!self::id($old)) throw new RuntimeException('invalid_state'); $path=$this->root.'/backup-'.$old.'.json';if ($this->regular($path,self::PERMISSION_BACKUP_LIMIT)!==null) unlink($path);}
            return $id;
        });
    }
    public function snapshot(string $id): array
    { if (!self::id($id)) throw new RuntimeException('invalid_request'); return $this->locked(fn()=>$this->read('backup-'.$id.'.json',self::BACKUP_LIMIT)??throw new RuntimeException('invalid_state'),false); }
    public function active(): ?array { return $this->locked(fn()=>$this->journal()['active'],false); }
    private static function confirmedWarmupProfile(array $journal,string $hash): ?array
    {
        $job=$journal['job'];$active=$journal['active'];
        if (($job['state']??null)!=='confirmed' || ($job['profile_hash']??null)!==$hash ||
            ($active['profile_hash']??null)!==$hash || $job['backup_id']!==$active['backup_id'] ||
            !is_array($active['profile']??null)) return null;
        [$profile]=AsusSmartDnsProfile::splitWarmup($active['profile']);
        return AsusSmartDnsProfile::hash($profile)===$hash?$profile:null;
    }
    private function approvedWarmupState(): ?array
    {
        $stored=$this->read(self::APPROVED_WARMUP,self::WARMUP_LIMIT);
        if ($stored===null) return null;
        if (array_keys($stored)!==['version','profile_hash','domains'] || $stored['version']!==1 ||
            !self::hash($stored['profile_hash'])) throw new RuntimeException('invalid_state');
        self::checkedWarmupNames($stored['domains']);
        return $stored;
    }
    private function approvedNames(array $journal,string $hash): array
    {
        try {
            $profile=self::confirmedWarmupProfile($journal,$hash);
            if (($profile['performance']['cache']??false)!==true) return [];
            $stored=$this->approvedWarmupState();
            if (($stored['profile_hash']??null)!==$hash) return [];
            self::profileWithWarmup($profile,$stored['domains']);
            return $stored['domains'];
        } catch (RuntimeException) {return [];}
    }
    public function approvedWarmup(string $hash): array
    {
        if (!self::hash($hash)) throw new RuntimeException('invalid_request');
        return $this->locked(fn()=>$this->approvedNames($this->journal(),$hash),false);
    }
    public function saveApprovedWarmup(string $hash,array $names): void
    {
        if (!self::hash($hash)) throw new RuntimeException('invalid_request');
        $names=AsusSmartDnsProfile::warmupDomains($names);
        $this->locked(function()use($hash,$names):void{
            $profile=self::confirmedWarmupProfile($this->journal(),$hash);
            if ($profile===null) throw new RuntimeException('stale_state');
            if ($names) {
                if (($profile['performance']['cache']??false)!==true) throw new RuntimeException('invalid_request');
                self::profileWithWarmup($profile,$names);
            }
            $this->approvedWarmupState();
            $this->write(self::APPROVED_WARMUP,['version'=>1,'profile_hash'=>$hash,'domains'=>$names],self::WARMUP_LIMIT);
            $this->syncDirectory();
        });
    }
    public function portableActive(): ?array
    {
        return $this->locked(function():?array{
            $journal=$this->journal();$active=$journal['active'];
            if ($active===null || !is_array($active['profile']??null)) return null;
            [$profile]=AsusSmartDnsProfile::splitWarmup($active['profile']);
            return self::profileWithWarmup($profile,$this->approvedNames($journal,$active['profile_hash']));
        },false);
    }
    /** Local association. It is never included in an exported SmartDNS profile. */
    public function nfqwsLink(): ?array
    {
        return $this->locked(function():?array {
            $value=$this->read('nfqws-link.json',4096);
            if ($value===null || $value===['version'=>1,'enabled'=>false]) return null;
            if (($value['version']??null)!==1 || ($value['enabled']??null)!==true ||
                count($value)!==5 || !self::id($value['group_id']??null) ||
                !self::hash($value['profile_hash']??null) || !self::hash($value['config_hash']??null)) {
                throw new RuntimeException('invalid_state');
            }
            return $value;
        },false);
    }

    public function saveNfqwsLink(?array $selection): void
    {
        $this->locked(function()use($selection):void {
            if ($selection===null) {
                $this->write('nfqws-link.json',['version'=>1,'enabled'=>false],4096);
            } else {
                if (NfqwsPlatform::current()==='keenetic-entware') {
                    $profile=$this->enabledKeeneticProfile();
                    $activeHash=$profile===null?null:AsusSmartDnsProfile::hash($profile);
                } else {
                    $journal=$this->journal();
                    $activeHash=($journal['job']['state']??null)==='confirmed'?
                        ($journal['active']['profile_hash']??null):null;
                }
                if (count($selection)!==3 || !self::id($selection['group_id']??null) ||
                    !self::hash($selection['profile_hash']??null) || !self::hash($selection['config_hash']??null) ||
                    $activeHash!==$selection['profile_hash']) {
                    throw new RuntimeException('stale_state');
                }
                $this->write('nfqws-link.json',['version'=>1,'enabled'=>true]+$selection,4096);
            }
            $this->syncDirectory();
        });
    }

    public function bootReport(): ?array
    { return $this->directory(false)===null?null:$this->read('boot-status.json',4096); }
    public static function resumeReceipt(array $intent): string
    { return hash('sha256',$intent['source_request_id'].':'.$intent['profile_hash'].':'.$intent['engine_sha']); }
    private static function checkedIntent(array $value): array
    {
        $keys=array_keys($value);sort($keys);$expected=['schema_version','profile','profile_hash','engine_sha','source_request_id'];sort($expected);
        if ($keys!==$expected || $value['schema_version']!==1 || !self::hash($value['profile_hash']) || !self::hash($value['engine_sha']) || !self::id($value['source_request_id']) || !is_array($value['profile'])) throw new RuntimeException('invalid_state');
        [$value['profile']]=AsusSmartDnsProfile::splitWarmup($value['profile']);
        if (!hash_equals($value['profile_hash'],AsusSmartDnsProfile::hash($value['profile']))) throw new RuntimeException('invalid_state');
        return $value;
    }
    public function intent(): ?array
    { return $this->locked(fn()=>($v=$this->read('resume-intent.json',131072))===null?null:self::checkedIntent($v),false); }

    /** Settle only the old job named in a verified native cold-stock receipt. */
    public function settleColdStock(array $proof,?array $expectedIntent=null): bool
    {
        return $this->locked(function()use($proof,$expectedIntent){
            if ($proof['current_boot']!==$this->boot() || $proof['old_boot']===$this->boot()) throw new RuntimeException('stale_state');
            $journal=$this->journal();$job=$journal['job'];$active=$journal['active'];$live=$this->liveEdit();
            $intent=$this->read('resume-intent.json',131072);
            if ($intent!==null) $intent=self::checkedIntent($intent);
            if ($expectedIntent!==null && $intent!==self::checkedIntent($expectedIntent)) throw new RuntimeException('stale_state');
            if ($job!==null && ($job['request_id']!==$proof['guard_id'] || ($job['boot']??null)!==$proof['old_boot'])) {
                throw new RuntimeException('stale_state');
            }
            $claim=$proof['claim'];
            $tornCommit=$claim!==null && $proof['runtime_request_id']===$claim['request_id'] && $proof['profile_hash']===$claim['profile_hash'];
            $interrupt=$live!==null && in_array($live['state'],['validating','preview_ready','applying','conflict'],true);
            if ($interrupt && ($live['boot']!==$proof['old_boot'] ||
                ($claim!==null && $live['request_id']!==$claim['request_id']))) throw new RuntimeException('stale_state');
            if ($job!==null && $job['profile_hash']!==$proof['profile_hash'] &&
                (!$tornCommit || $job['profile_hash']!==$claim['base_hash'])) throw new RuntimeException('stale_state');
            if ($active!==null && ($job===null || $active['profile_hash']!==$job['profile_hash'])) throw new RuntimeException('stale_state');
            $sameIntent=$intent!==null && $job!==null && ($intent['source_request_id']===$job['request_id'] ||
                (($job['profile_source']??null)==='confirmed' && ($job['source_request_id']??null)===$intent['source_request_id'] &&
                    ($job['engine_sha']??null)===$intent['engine_sha']));
            $resume=$sameIntent && ($intent['profile_hash']===$job['profile_hash'] ||
                ($tornCommit && $intent['profile_hash']===$claim['base_hash']));
            if ($intent!==null && !$resume) {
                // Preserve the saved profile for inspection without reissuing its unproven consent.
                $this->write('resume-intent-unverified.json',$intent,131072);
                if (!@unlink($this->root.'/resume-intent.json')) throw new RuntimeException('storage_unavailable');
            }
            if ($interrupt) {
                $live['state']=$live['preview_id']===null?'failed':'rolled_back';$live['code']='interrupted';
                $this->write('live-operation.json',$live,4096);
            }
            if ($job!==null && ($job['state']!=='rolled_back' || $active!==null)) {
                $journal['job']['state']='rolled_back';$journal['job']['code']='interrupted';$journal['active']=null;
                $this->write('state.json',$journal);
            }
            return $resume;
        });
    }

    /** Compare the saved consent before an engine transaction rebinds it. */
    public function compareIntent(?array $expected,array $replacement): void
    {
        if ($expected!==null) $expected=self::checkedIntent($expected);
        $replacement=self::checkedIntent($replacement);
        if ($expected!==null && ($expected['profile_hash']!==$replacement['profile_hash'] || $expected['profile']!==$replacement['profile'])) {
            throw new RuntimeException('stale_state');
        }
        $this->locked(function()use($expected,$replacement){
            $stored=$this->read('resume-intent.json',131072);
            if (($stored===null?null:self::checkedIntent($stored))!==$expected) throw new RuntimeException('stale_state');
            $this->write('resume-intent.json',$replacement,131072);
            $this->syncDirectory();
        });
    }

    public function saveIntent(?array $value): void
    {
        if ($value===null && $this->directory(false)===null) return;
        if ($value!==null) $value=self::checkedIntent($value);
        $this->locked(function()use($value){
            if ($value!==null) {$this->write('resume-intent.json',$value,131072);return;}
            if ($this->regular($this->root.'/resume-intent.json',131072)!==null && !@unlink($this->root.'/resume-intent.json')) throw new RuntimeException('storage_unavailable');
        });
    }
}
