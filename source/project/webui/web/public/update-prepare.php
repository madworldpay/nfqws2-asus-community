<?php
require_once __DIR__.'/update-store.php';
require_once __DIR__.'/update-manifest.php';
require_once __DIR__.'/update-transport.php';
require_once __DIR__.'/update-deadline.php';
require_once __DIR__.'/support-report-platform.php';

require_once __DIR__.'/update-package.php';
require_once __DIR__.'/update-snapshot-limits.php';
require_once __DIR__.'/resource-paths.php';

require_once __DIR__.'/update-settings-snapshot.php';

/** Shared local/worker contract, with independent platform implementations. */
interface NfqwsUpdatePreparation
{
    public function environment():array;
    public function check(bool $force=false):array;
    public function cached():?array;
    public function reserveCached(string $revision,string $requestId):array;
    public function completePrepare(string $id,?callable $stage=null):array;
}

/** Preparation has no service/opkg actions. A worker may call it after detaching. */
final class AsusUpdatePrepare implements NfqwsUpdatePreparation
{
    private AsusUpdateStore $store;
    public function __construct(?AsusUpdateStore $store=null,private ?AsusUpdateSource $source=null,private array $environment=[],private ?string $publicKey=null,private ?AsusUpdateDeadline $deadline=null)
    {$this->store=$store??new AsusUpdateStore();}
    public static function code(Throwable $error): string
    {
        $known=['channel_unconfigured','invalid_channel','invalid_manifest','invalid_signature','signature_unavailable','download_failed','download_size','download_hash','timed_out','channel_auth_failed','release_changed','unsupported_abi','unsupported_version','unsupported_package','invalid_package','package_reader_unavailable','missing_dependencies','dependency_change','pending_packages','insufficient_space','settings_changed','invalid_state','output_limit','stale_revision','busy','request_conflict','missing_operation','runtime_changed','runtime_limit','core_stop_failed','core_start_failed','web_start_failed','web_health_failed','intent_mismatch','opkg_busy','install_failed','version_mismatch','launch_failed','interrupted'];
        $known=array_merge($known,['invalid_request','consent_required','check_required','auth_required','csrf_failed','dns_preparation_interrupted','dns_restore_required','dns_restore_failed','dns_permissions_changed','recovery_required','rollback_unavailable','rollback_failed','update_rolled_back','web_stop_failed','dns_resume_stop_failed','rollback_target_unsupported','rollback_current_unsupported']);
        return in_array($error->getMessage(),$known,true)?$error->getMessage():'update_failed';
    }
    public function environment(): array
    {
        $opt=$this->environment['opt']??dirname(AsusDpiStore::optPath('/var'));$opt=rtrim($opt,'/');
        AsusUpdateStore::noLinks($opt);$path=$opt.'/lib/opkg/status';$s=@lstat($path);$owner=$this->environment['owner']??0;
        if(!$s||($s['mode']&0170000)!==0100000||$s['nlink']!==1||$s['uid']!==$owner||$s['size']>2097152)throw new RuntimeException('invalid_state');$status=@file_get_contents($path);if(!is_string($status))throw new RuntimeException('invalid_state');
        $db=AsusUpdatePackage::database($status,true);$installed=$db['nfqws2-asus']['Version']??null;if(!is_string($installed)||!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+-asus[0-9]+\+b[1-9][0-9]*$/D',$installed))throw new RuntimeException('unsupported_version');$pending=preg_match('/^install (?:ok|user) unpacked$/D',$db['nfqws2-asus']['Status']??'')===1;
        $abi=$this->environment['abi']??null;
        if($abi===null){$text='';$configs=array_merge([$opt.'/etc/opkg.conf'],glob($opt.'/etc/opkg/*.conf')?:[]);if(count($configs)>129)throw new RuntimeException('unsupported_abi');
            foreach($configs as $p){AsusUpdateStore::noLinks($p);$s=@lstat($p);if(!$s)continue;if(($s['mode']&0170000)!==0100000||$s['uid']!==$owner||$s['size']>65536)throw new RuntimeException('unsupported_abi');$raw=@file_get_contents($p);if(!is_string($raw))throw new RuntimeException('unsupported_abi');$text.=$raw."\n";}$abi=AsusReportPlatform::abi($text);}
        $machine=$this->environment['machine']??php_uname('m');$family=match($abi){'aarch64-3.10'=>'aarch64-3.10','armv7-2.6','armv7-3.2'=>'armv7',default=>null};
        if($family===null||!($family==='aarch64-3.10'&&$machine==='aarch64'||$family==='armv7'&&in_array($machine,['armv7l','armv8l'],true)))throw new RuntimeException('unsupported_abi');
        return ['opt'=>$opt,'status'=>$status,'abi'=>$abi,'machine'=>$machine,'family'=>$family,'installed'=>$installed,'pending'=>$pending,'owner'=>$owner,'free'=>$this->environment['free']??disk_free_space($this->store->path()),'runtime_bytes'=>$this->environment['runtime_bytes']??33554432];
    }
    /** Rollback reads own potentially incomplete state without relaxing the
     * normal update parser. Foreign records are checked by the sealed snapshot. */
    public function rollbackEnvironment():array
    {
        $opt=rtrim($this->environment['opt']??dirname(AsusDpiStore::optPath('/var')),'/');$owner=$this->environment['owner']??0;AsusUpdateStore::noLinks($opt);$path=$opt.'/lib/opkg/status';AsusUpdateStore::noLinks($path);$s=@lstat($path);
        if(!$s||($s['mode']&0170000)!==0100000||$s['uid']!==$owner||$s['nlink']!==1||$s['size']>2097152)throw new RuntimeException('rollback_failed');$raw=@file_get_contents($path);if(!is_string($raw))throw new RuntimeException('rollback_failed');return ['opt'=>$opt,'owner'=>$owner,'status'=>$raw];
    }
    private function source(): AsusUpdateSource {return $this->source??=new AsusUpdateTransport();}
    private function key(): string
    {
        if($this->publicKey!==null)return $this->publicKey;$p=($this->environment['resources']??'/opt/share/nfqws2-asus').'/update-release-key.pem';if(!is_file($p))$p=dirname(__DIR__,3).'/updates/trusted-release-key.pem';$v=@file_get_contents($p);if(!is_string($v))throw new RuntimeException('signature_unavailable');return $v;
    }
    public function check(bool $force=false): array
    {
        $lease=$this->store->lease('check.lock');try{$boot=AsusUpdateStore::boot();$up=AsusUpdateStore::uptime();$raw=null;$env=null;
            try{$env=$this->environment();$cached=$this->cached();if(!$force&&$cached!==null)return $cached;
                $this->deadline?->begin(15);try{$source=$this->source();$raw=$env['pending']&&method_exists($source,'archive')?$source->archive($env['installed']):$source->manifest();}finally{$this->deadline?->end();}
                $manifest=AsusPackageManifest::verify($raw['json'],$raw['signature'],$this->key());$candidate=AsusPackageManifest::candidate($manifest,$env['family'],$env['installed'],$env['pending']);
                $result=['state'=>$candidate===null?'current':'available','code'=>null,'candidate'=>$candidate,'installed_version'=>$env['installed']];
            }catch(Throwable $e){$code=self::code($e);$result=['state'=>$code==='channel_unconfigured'?'unconfigured':'failed','code'=>$code,'candidate'=>null,'installed_version'=>$env['installed']??null];}
            $this->store->withRetryLock(function()use($result,$raw,$boot,$up,$env){
                if(in_array($result['state'],['available','current'],true)){$this->store->writeFile('manifest.json',$raw['json']);$this->store->writeFile('manifest.sig',$raw['signature']);}
                $this->store->writeFile('check.json',json_encode(['boot_id'=>$boot,'uptime'=>$up,'installed'=>$env['installed']??null,'pending'=>$env['pending']??false,'result'=>$result],JSON_THROW_ON_ERROR));
            });return $result;
        }finally{flock($lease,LOCK_UN);fclose($lease);}
    }
    /** Pure local read; missing or expired metadata never causes network I/O. */
    public function cached(): ?array
    {
        return $this->store->withRetryLock(function(){
            $env=$this->environment();$raw=$this->store->readFile('check.json');if($raw===null)return null;$c=json_decode($raw,true,32,JSON_THROW_ON_ERROR);$up=AsusUpdateStore::uptime();
            if(($c['boot_id']??null)!==AsusUpdateStore::boot()||($c['installed']??null)!==$env['installed']||($c['pending']??false)!==$env['pending']||$up<($c['uptime']??INF)||$up-$c['uptime']>=300)return null;return $c['result'];
        });
    }
    public function reserveCached(string $revision,string $requestId): array
    {
        return $this->store->withLock(function()use($revision,$requestId){
            $state=$this->store->status();foreach(array_merge($state['active']?[$state['active']]:[],$state['history']) as $job)if($job['request_id']===$requestId){if($job['revision']!==$revision)throw new RuntimeException('request_conflict');return $job;}
            $checked=$this->cached();if(($checked['state']??null)!=='available'||$checked['candidate']['revision']!==$revision)throw new RuntimeException('stale_revision');
            if(($state['active']['state']??null)==='prepared'&&$state['active']['revision']!==$revision)$this->store->update($state['active']['id'],['state'=>'interrupted','code'=>'stale_revision']);
            $job=$this->store->reserve($revision,$requestId,$checked['candidate']);
            foreach(['manifest.json','manifest.sig'] as $file)$this->store->writeFile('operations/'.$job['id'].'/'.$file,$this->store->readFile($file)??'');return $job;
        });
    }
    public function reserve(string $revision,string $requestId): array
    {
        $state=$this->store->status();foreach(array_merge($state['active']?[$state['active']]:[],$state['history']) as $job)if($job['request_id']===$requestId){if($job['revision']!==$revision)throw new RuntimeException('request_conflict');return $job;}
        $this->check(true);return $this->reserveCached($revision,$requestId);
    }
    public function prepare(string $revision,string $requestId): array
    {$job=$this->reserve($revision,$requestId);return $job['state']==='preparing'?$this->completePrepare($job['id']):$job;}
    public function completePrepare(string $id,?callable $stage=null): array
    {
        return $this->store->withOperationLock($id,function()use($id,$stage){$job=$this->store->readOperation($id);if($job['state']!=='preparing')return $job;
            try{$base='operations/'.$id;$candidate=json_decode($this->store->readFile($base.'/candidate.json')??'',true,32,JSON_THROW_ON_ERROR);$env=$this->environment();$fresh=$this->check(true);
                if($fresh['state']!=='available'||$fresh['candidate']!==$candidate)throw new RuntimeException('stale_revision');
                $estimate=AsusUpdateSnapshot::requiredSpace($env['opt'],$env['owner']);AsusUpdatePackage::space($env['free'],$candidate['package']['size'],$estimate,$env['runtime_bytes']);
                $this->store->update($id,['phase'=>'downloading']);
                $path=$this->store->path($base.'/package.ipk');$this->deadline?->begin(180);try{$this->source()->download($candidate['package'],$path);}finally{$this->deadline?->end();}
                $this->store->update($id,['phase'=>'checking_package']);
                AsusUpdatePackage::inspect($path,$candidate,$env['status'],$env['abi'],$env['machine'],$env['opt'],$env['owner']);
                $free=$this->environment['free']??disk_free_space($this->store->path());AsusUpdatePackage::space($free,0,$estimate,$env['runtime_bytes']);
                $patch=['state'=>'prepared','prepared_uptime'=>AsusUpdateStore::uptime(),'code'=>null];if($stage!==null){$runtime=$stage($id,$env);if(!is_array($runtime)||!preg_match('/^[a-f0-9]{64}$/D',$runtime['digest']??''))throw new RuntimeException('invalid_state');$patch['runtime_digest']=$runtime['digest'];}
                return $this->store->update($id,$patch);
            }catch(Throwable $e){return $this->store->update($id,['state'=>'failed','code'=>self::code($e)]);}
        });
    }
}
