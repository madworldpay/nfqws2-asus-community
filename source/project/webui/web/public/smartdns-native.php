<?php
require_once __DIR__.'/smartdns-connect.php';
require_once __DIR__.'/smartdns-baseline.php';
require_once __DIR__.'/smartdns-candidate.php';

/** Shared transaction boundary; each platform owns its resolver and processes. */
interface NfqwsSmartDnsBackend
{
    public function state():?array;
    public function prepare(array $job,array $snapshot):void;
    public function baseline():array;
    public function healthy():bool;
    public function forwarding():string;
    public function lastCode(string $id):?string;
    public function guard(array $job,array $profile):array;
    public function forward(array $job):array;
    public function dns():bool;
    public function confirm(array $job):bool;
    public function restore(array $job,array $snapshot):bool;
    public function stop(array $job):bool;
    public function dependencies():array;
}

/** Trusted native recovery files. Paths/dependencies are local fixtures only. */
final class AsusSmartDnsNativeBackend implements NfqwsSmartDnsBackend
{
    public static function create(AsusSmartDnsStore $store,AsusSmartDnsInstaller $installer):NfqwsSmartDnsBackend
    {
        if(NfqwsPlatform::native()){require_once __DIR__.'/openwrt-smartdns-backend.php';return new NfqwsOpenWrtSmartDnsBackend($store,$installer);}
        return new self($store,$installer,[],['live_bootstrap'=>fn()=>self::pilotEnabled()]);
    }

    /** The combined native live runtime is enabled only by its explicit pilot package. */
    public static function pilotEnabled(): bool
    {
        if (NfqwsPlatform::current()!=='asus-entware' || !self::supportsPilotKernel(php_uname('m'), php_uname('r'))) return false;
        $path=AsusDpiStore::optPath('/share/nfqws2-asus/smartdns-live-pilot');
        $owner=@lstat($path);
        return is_array($owner) && ($owner['mode']&0177777)===0100644 && $owner['uid']===0 &&
            $owner['nlink']===1 && $owner['size']===2 && @file_get_contents($path)==="1\n";
    }

    private static function supportsPilotKernel(string $machine, string $release): bool
    {
        // The static ARM process owner declares Linux 3.2 as its kernel ABI minimum.
        return $machine === 'aarch64' || (in_array($machine, ['armv7l', 'armv8l'], true)
            && preg_match('/^\d+\.\d+\.\d+(?=$|[-+.])/', $release, $version) === 1
            && version_compare($version[0], '3.2.0', '>='));
    }

    private array $paths;
    private int $owner;
    private ?string $restoreFailure=null;
    private const FIELDS=['schema','request_id','boot_id','phase','deadline','guard_pid','guard_ticks','runtime_pid','runtime_ticks','runtime_exe','hook_created','profile_hash'];
    private const LIVE_FIELDS=['runtime_port','runtime_request_id','runtime_pointer'];
    private const RECOVERY_FILE_LIMIT=262144;
    private const LIVE_GUARD_START_SECONDS=20;
    private const RECOVERY_HELPER_LIMITS=['dns-probe'=>131072,'stat-proof'=>131072,'live-process-owner'=>1048576];
    private const CODE=['native-state.sh','native-common.sh','primary-dns.sh','recovery.sh','lifecycle.sh','forwarding.awk','hook-edit.awk'];
    private const LIVE_CODE=[
        'live-bootstrap.sh','live-journal.sh','live-recover.sh','live-migration.sh','live-runtime.sh','live-child.sh',
        'live-engine-proof.sh','live-engine-record.sh','live-request.sh','live-context.sh','live-probes.sh',
        'live-switch.sh','live-promote.sh','live-controller.sh','live-terminal.sh','live-reconcile.sh',
        'live-admission.sh','live-guardian.sh','live-leases.sh','live-owner-channel.sh','live-ack.sh',
        'live-retire.sh','live-cleanup.sh','live-unchanged.sh','live-watch.sh','live-restore.sh','live-old-boot.sh',
    ];
    public function __construct(private AsusSmartDnsStore $store,private AsusSmartDnsInstaller $installer,array $paths=[],private array $deps=[])
    {
        $this->paths=$paths+['native'=>'/jffs/nfqws2-asus-smartdns','hook'=>'/jffs/scripts/dnsmasq.postconf','config'=>'/tmp/etc/dnsmasq.conf'];
        $library=$paths['library']??AsusDpiStore::optPath('/lib/nfqws2-asus/smartdns');
        $this->paths['library']=realpath($library)?:$library;
        $this->owner=$deps['owner']??0;
    }
    private function safePath(string $path): void
    {
        for ($p=$path;$p!=='/' && $p!=='.';$p=dirname($p)) if (is_link($p)) throw new RuntimeException('invalid_state');
    }
    private function regular(string $path,int $limit,bool $private=false,bool $atomic=false): array
    {
        for ($attempt=0;$attempt<8;$attempt++) {
            $this->safePath($path);clearstatcache(true,$path);$s=@lstat($path);
            if (!$s || ($s['mode']&0170000)!==0100000 || $s['uid']!==$this->owner || ($s['mode']&0022)!==0 || ($private && ($s['mode']&0777)!==0600) || $s['size']>$limit) break;
            if ($s['nlink']===1) return $s;
            if (!$atomic || $s['nlink']!==0) break;
            // lstat can still see the unlinked predecessor during a rename.
            // Discard it and recheck all metadata on the published path.
            if ($attempt<7) usleep(2000);
        }
        throw new RuntimeException('invalid_state');
    }
    private function readExact(string $path,int $limit): string
    {
        $before=$this->regular($path,$limit);$raw=@file_get_contents($path,false,null,0,$limit+1);
        if (!is_string($raw) || strlen($raw)!==$before['size']) throw new RuntimeException('storage_unavailable');
        $after=$this->regular($path,$limit);
        foreach (['dev','ino','size'] as $key) if ($after[$key]!==$before[$key]) throw new RuntimeException('invalid_state');
        return $raw;
    }
    private static function recoveryFileLimit(string $name): int
    { return self::RECOVERY_HELPER_LIMITS[$name]??self::RECOVERY_FILE_LIMIT; }
    private function directory(string $path,bool $create=false,bool $private=true): void
    {
        $this->safePath($path);
        if ($create && !file_exists($path)) {
            $mask=umask(0077);try {$ok=@mkdir($path,0700);}finally {umask($mask);}
            if (!$ok) throw new RuntimeException('insufficient_space');
        }
        $s=@lstat($path);
        if (!$s || ($s['mode']&0170000)!==0040000 || $s['uid']!==$this->owner || ($s['mode']&0022)!==0 || ($private && ($s['mode']&0777)!==0700)) throw new RuntimeException('invalid_state');
    }
    /** Explicit panel repair for the shared hook recreated as 0777 by addons.
     * Preserve commands, owner and inode; keep the original in the existing store.
     * Other permission/ownership problems still require their own resolution.
     */
    public function repairHookPermissions(): array
    {
        $job=$this->store->transaction();
        if ($job!==null && in_array($job['state'],['validating','applying','awaiting_confirmation','rolling_back','conflict'],true)) throw new RuntimeException('busy');
        $path=$this->paths['hook'];$this->safePath($path);$this->directory(dirname($path),false,false);
        $metadata=static function($s): array {
            if (!is_array($s)) throw new RuntimeException('hook_permissions');
            return array_intersect_key($s,array_flip(['dev','ino','mode','uid','gid','nlink','size','mtime','ctime']));
        };
        clearstatcache(true,$path);$before=$metadata(@lstat($path));
        if (($before['mode']&0170000)!==0100000 || $before['uid']!==$this->owner || $before['nlink']!==1 || $before['size']>262144 || !in_array($before['mode']&07777,[0755,0777],true)) throw new RuntimeException('hook_permissions');
        if (($before['mode']&07777)===0755) return ['repaired'=>false,'backup_id'=>null];
        $f=@fopen($path,'rb');if (!$f) throw new RuntimeException('hook_permissions');
        try {
            if (!flock($f,LOCK_EX|LOCK_NB)) throw new RuntimeException('busy');
            if ($metadata(fstat($f))!==$before) throw new RuntimeException('stale_state');
            $raw=stream_get_contents($f,262145);
            if (!is_string($raw) || strlen($raw)!==$before['size']) throw new RuntimeException('storage_unavailable');
            $backup=$this->store->backup(['schema_version'=>1,'purpose'=>'shared_hook_permissions','hook'=>['path'=>$path,'metadata'=>$before,'sha256'=>hash('sha256',$raw),'base64'=>base64_encode($raw)]]);
            // chmod through the held kernel FD: a replaced pathname is never edited.
            $fds=glob('/proc/self/fd/*');$held=null;
            if (is_array($fds) && count($fds)<=1024) foreach ($fds as $fd) {
                clearstatcache(true,$fd);$s=@stat($fd);
                if ($s && $s['dev']===$before['dev'] && $s['ino']===$before['ino']) {$held=$fd;break;}
            }
            clearstatcache(true,$path);rewind($f);
            if ($held===null || $metadata(fstat($f))!==$before || $metadata(@lstat($path))!==$before || stream_get_contents($f,262145)!==$raw) throw new RuntimeException('stale_state');
            if (!@chmod($held,0755)) throw new RuntimeException('hook_permissions');
            clearstatcache(true,$path);$after=$metadata(fstat($f));$named=$metadata(@lstat($path));rewind($f);
            foreach (['dev','ino','uid','gid','nlink','size','mtime'] as $key) if ($after[$key]!==$before[$key]) throw new RuntimeException('stale_state');
            if (($after['mode']&07777)!==0755 || $named!==$after || stream_get_contents($f,262145)!==$raw) throw new RuntimeException('stale_state');
            return ['repaired'=>true,'backup_id'=>$backup];
        } finally {flock($f,LOCK_UN);fclose($f);}
    }
    private static function validState(array $s): bool
    {
        $schema=$s['schema']??null;
        if (!in_array($schema,['1','2'],true)) return false;
        $keys=array_keys($s);sort($keys);$want=self::FIELDS;
        if ($schema==='2') $want=array_merge($want,self::LIVE_FIELDS);
        sort($want);
        if ($keys!==$want) return false;
        foreach ($s as $v) if (!is_string($v) || strpbrk($v,"\0\t\r\n")!==false) return false;
        if ($schema==='2' && (!in_array($s['runtime_port'],['6054','6055'],true) || !preg_match('/^[a-f0-9]{32}$/D',$s['runtime_request_id'])
            || ($s['runtime_pointer']==='' ? in_array($s['phase'],['awaiting_confirmation','confirmed'],true)
                : !preg_match('/^(?:0|[1-9][0-9]{0,19}):[1-9][0-9]{0,19}:[a-f0-9]{64}$/D',$s['runtime_pointer'])))) return false;
        if (!preg_match('/^[a-f0-9]{32}$/D',$s['request_id']) || !preg_match('/^[a-f0-9]{64}$/D',$s['profile_hash']) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$s['boot_id'])) return false;
        if (!in_array($s['phase'],['prepared','awaiting_confirmation','confirmed','rolling_back','rolled_back','conflict'],true) || !preg_match('/^[0-9]{1,16}\.[0-9]{3}$/D',$s['deadline']) || !in_array($s['hook_created'],['0','1'],true)) return false;
        foreach (['guard','runtime'] as $name) {
            $pid=$s[$name.'_pid'];$ticks=$s[$name.'_ticks'];
            if (!preg_match('/^(?:0|[1-9][0-9]{0,9})$/D',$pid) || (float)$pid>2147483647 || $pid==='1' || !preg_match('/^[0-9]{1,20}$/D',$ticks) || ($pid==='0' && $ticks!=='0') || ($pid!=='0' && $ticks==='0')) return false;
        }
        if ($s['runtime_pid']==='0' ? $s['runtime_exe']!=='' : (!str_starts_with($s['runtime_exe'],'/') || strlen($s['runtime_exe'])>4096)) return false;
        if (in_array($s['phase'],['awaiting_confirmation','confirmed'],true) && ($s['runtime_pid']==='0' || $s['guard_pid']==='0')) return false;
        return true;
    }
    public function state(): ?array
    {
        $root=$this->paths['native'];$this->safePath($root);
        if (!file_exists($root)) return null;
        $this->directory($root);$this->regular($root.'/state',16384,true,atomic:true);
        $raw=@file_get_contents($root.'/state');
        if (!is_string($raw) || !str_ends_with($raw,"\n") || str_contains($raw,"\0")) throw new RuntimeException('invalid_state');
        $values=[];
        foreach (explode("\n",substr($raw,0,-1)) as $line) {
            $parts=explode("\t",$line);
            if (count($parts)!==2 || array_key_exists($parts[0],$values)) throw new RuntimeException('invalid_state');
            $values[$parts[0]]=$parts[1];
        }
        if (!self::validState($values)) throw new RuntimeException('invalid_state');
        return $values;
    }
    private function write(string $path,string $raw,int $mode): void
    {
        $this->safePath($path);
        if (file_exists($path)) $this->regular($path,self::recoveryFileLimit(basename($path)));
        $tmp=dirname($path).'/.native-'.bin2hex(random_bytes(12));$mask=umask(0077);
        try {$f=@fopen($tmp,'xb');}finally {umask($mask);}
        if (!$f) throw new RuntimeException('insufficient_space');
        try {
            if (@fwrite($f,$raw)!==strlen($raw) || !@fflush($f) || function_exists('fsync') && !@fsync($f) || !@chmod($tmp,$mode)) throw new RuntimeException('insufficient_space');
            fclose($f);$f=null;
            if (!@rename($tmp,$path)) throw new RuntimeException('invalid_state');
        } finally {if (is_resource($f)) fclose($f);if (is_file($tmp)) unlink($tmp);}
    }
    private function packagedTools(): array
    {
        $library=$this->paths['library'];$this->directory($library,false,false);
        try {$tools=json_decode($this->readExact($library.'/tools.json',4096),true,8,JSON_THROW_ON_ERROR);}
        catch (Throwable $e) {throw new RuntimeException('unsupported_binary');}
        if (!is_array($tools)) throw new RuntimeException('unsupported_binary');
        return $tools;
    }
    private function verifiedProbe(array $tools): string
    {
        $probe=$this->readExact($this->paths['library'].'/dns-probe',self::recoveryFileLimit('dns-probe'));
        if (($tools['schema_version']??null)!==1 || !is_string($tools['dns_probe_sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$tools['dns_probe_sha256']) || !hash_equals($tools['dns_probe_sha256'],hash('sha256',$probe))) throw new RuntimeException('unsupported_binary');
        return $probe;
    }
    private function files(bool $live=false): array
    {
        $library=$this->paths['library'];$tools=$this->packagedTools();$probe=$this->verifiedProbe($tools);
        $files=['dns-probe'=>$probe,'owned-block'=>AsusSmartDnsHook::BLOCK,'state.lock'=>''];
        foreach (array_merge(self::CODE,$live?self::LIVE_CODE:[]) as $name) {
            $code=$this->readExact($library.'/'.$name,self::recoveryFileLimit($name));
            if ($code==='' || str_contains($code,"\0") || str_ends_with($name,'.sh') && !str_starts_with($code,"#!/bin/sh\n")) throw new RuntimeException('unsupported_binary');
            $files[$name]=$code;
        }
        if ($live) {
            $files['live-handoff.lock']='';
            foreach (['stat-proof','live-process-owner'] as $name) {
                $content=$this->readExact($library.'/'.$name,self::recoveryFileLimit($name));
                $expected=$tools[str_replace('-','_',$name).'_sha256']??null;
                if (!is_string($expected) || !hash_equals($expected,hash('sha256',$content))) {
                    throw new RuntimeException('unsupported_binary');
                }
                $files[$name]=$content;
            }
        }
        return $files;
    }
    private function recoveryStorage(string $parent): bool
    {
        if (isset($this->deps['recovery_storage'])) return ($this->deps['recovery_storage'])()===true;
        $canonical=realpath($parent);$raw=isset($this->deps['mounts'])?($this->deps['mounts'])():@file_get_contents('/proc/mounts');$selected=null;
        if ($canonical===false || !is_string($raw) || strlen($raw)>262144) return false;
        foreach (explode("\n",$raw) as $line) {
            $v=preg_split('/\s+/',trim($line));if (count($v)<4) continue;
            $decode=static fn($s)=>preg_replace_callback('/\\\\(040|011|012|134)/',static fn($m)=>chr(octdec($m[1])),$s);
            $path=$decode($v[1]);
            if (($canonical===$path || str_starts_with($canonical,rtrim($path,'/').'/')) && ($selected===null || strlen($path)>strlen($selected['path'])))
                $selected=['path'=>$path,'device'=>$decode($v[0]),'type'=>$v[2],'options'=>explode(',',$v[3])];
        }
        if ($selected===null || !in_array('rw',$selected['options'],true) || in_array('ro',$selected['options'],true)) return false;
        if (in_array($selected['type'],['jffs2','ubifs'],true)) return true;
        $device=isset($this->deps['canonical_device'])?($this->deps['canonical_device'])($selected['device']):(realpath($selected['device'])?:$selected['device']);
        return in_array($selected['type'],['ext2','ext3','ext4','f2fs'],true) && is_string($device) && (bool)preg_match('~^/dev/mmcblk[0-9]+p[0-9]+$~D',$device);
    }
    public function prepare(array $job,array $snapshot): void
    {
        $id=$job['request_id']??null;$hash=$job['profile_hash']??null;$profile=$snapshot['candidate_profile']??null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id) || !is_string($hash) || !is_array($profile) || !hash_equals(AsusSmartDnsProfile::hash($profile),$hash)) throw new RuntimeException('invalid_state');
        $root=$this->paths['native'];$prior=$this->state();
        if ($prior!==null && ($prior['phase']!=='rolled_back' || $this->liveBusy())) throw new RuntimeException('busy');
        if ($prior!==null) {
            $this->awaitStockRelease($prior['request_id']);
        }
        $live=isset($this->deps['live_bootstrap']) && ($this->deps['live_bootstrap'])()===true;
        $files=$this->files($live);
        $hook=$snapshot['baseline']['hook']??null;
        if (!is_array($hook) || !in_array($hook['state']??null,['available','missing'],true) || !is_string($hook['value']??null)) throw new RuntimeException('invalid_state');
        AsusSmartDnsHook::install($hook['value']);$files['hook-original']=$hook['value'];
        $config=$snapshot['baseline']['config']??null;
        if (!is_array($config) || ($config['state']??null)!=='available' || !is_string($config['value']??null)) throw new RuntimeException('invalid_state');
        if (!AsusSmartDnsHook::profileRouting(AsusSmartDnsHook::forwarding($config['value'],$snapshot['baseline']['server_files']??[]),$profile)) throw new RuntimeException('existing_dns_rules');
        $parent=dirname($root);$this->safePath($parent);
        if (!$this->recoveryStorage($parent)) throw new RuntimeException('recovery_unavailable');
        $space=isset($this->deps['space'])?($this->deps['space'])($parent):@disk_free_space($parent);
        if (!is_numeric($space) || $space<array_sum(array_map('strlen',$files))+262144) throw new RuntimeException('insufficient_space');
        // The caller explicitly requested Connect. Test the original DNS
        // before creating any recovery state, launching an engine or hook.
        $baselineReady=isset($this->deps['baseline_dns'])?($this->deps['baseline_dns'])()===true:$this->loopbackAnswer(53,'udp');
        if (!$baselineReady) throw new RuntimeException('native_fallback_unavailable');
        if (isset($this->deps['primary_dns'])) $primaryReady=($this->deps['primary_dns'])()===true;
        else {
            $primary=$this->run(['/bin/sh',$this->paths['library'].'/primary-dns.sh','identity'],3);
            $primaryReady=$primary['exit']===0 && (bool)preg_match('/^[1-9][0-9]{0,9} [1-9][0-9]{0,19}\n$/D',$primary['out']);
        }
        if (!$primaryReady) throw new RuntimeException('primary_dns_unverified');
        $state=['schema'=>$live?'2':'1','request_id'=>$id,'boot_id'=>trim(file_get_contents('/proc/sys/kernel/random/boot_id')),'phase'=>'prepared','deadline'=>'0.000',
            'guard_pid'=>'0','guard_ticks'=>'0','runtime_pid'=>'0','runtime_ticks'=>'0','runtime_exe'=>'',
            'hook_created'=>($snapshot['baseline']['hook']['state']??null)==='missing'?'1':'0','profile_hash'=>$hash];
        if ($live) $state+=['runtime_port'=>'6054','runtime_request_id'=>$id,'runtime_pointer'=>''];
        if (!self::validState($state)) throw new RuntimeException('invalid_state');
        $files['state']='';foreach ($state as $key=>$value) $files['state'].=$key."\t".$value."\n";
        $stage=$root.'.prepare-'.$id;
        if (file_exists($stage) || is_link($stage)) throw new RuntimeException('invalid_state');
        $this->directory($stage,true);
        try {
            foreach ($files as $name=>$raw) $this->write($stage.'/'.$name,$raw,str_ends_with($name,'.sh') || in_array($name,['dns-probe','stat-proof','live-process-owner'],true)?0700:0600);
            if ($prior===null) {
                if (file_exists($root) || is_link($root) || !@rename($stage,$root)) throw new RuntimeException('invalid_state');
            } else {
                // Prior DNS is already restored. Install state last; an
                // interrupted code refresh cannot mark forwarding as active.
                foreach (array_keys($files) as $name) {
                    if ($name==='state.lock') continue;
                    $existing=$root.'/'.$name;
                    if (file_exists($existing) || is_link($existing)) $this->regular($existing,self::recoveryFileLimit($name));
                }
                foreach (array_keys($files) as $name) {
                    if ($name==='state.lock') continue;
                    if (!@rename($stage.'/'.$name,$root.'/'.$name)) throw new RuntimeException('invalid_state');
                }
            }
        } finally {
            if (is_dir($stage) && !is_link($stage)) {
                foreach (array_keys($files) as $name) if (is_file($stage.'/'.$name) && !is_link($stage.'/'.$name)) unlink($stage.'/'.$name);
                @rmdir($stage);
            }
        }
    }
    private function identity(array $state,string $kind): ?array
    {
        $pid=(int)$state[$kind.'_pid'];$v=AsusDpiRuntime::identity($pid);
        if ($v===null || $v['boot_id']!==$state['boot_id'] || $v['starttime']!==$state[$kind.'_ticks']) return null;
        $status=@file_get_contents('/proc/'.$pid.'/status');
        if (!is_string($status) || !preg_match('/^Uid:\s+'.$this->owner.'\s+'.$this->owner.'\s+'.$this->owner.'\s+'.$this->owner.'\s*$/m',$status)) return null;
        if ($kind==='runtime' && $v['exe']!==$state['runtime_exe'] && $v['exe']!==$state['runtime_exe'].' (deleted)') return null;
        return $v;
    }
    public function baseline(): array
    {
        if (isset($this->deps['baseline'])) return ($this->deps['baseline'])();
        return (new AsusSmartDnsBaseline(new AsusReportIO(),$this->installer,['managed_identity'=>function(){
            $state=$this->state();
            if ($state===null || $state['phase']==='rolled_back' || $state['runtime_exe']!==$this->installer->binaryDirectory().'/smartdns') return null;
            return $this->identity($state,'runtime');
        }]))->collect();
    }
    private function loopbackAnswer(int $port,string $transport): bool
    {
        $reply=$this->run([$this->paths['library'].'/dns-probe','127.0.0.1',(string)$port,'example.com','A',$transport,'2500'],3);
        try {$dns=json_decode($reply['out'],true,12,JSON_THROW_ON_ERROR);}catch (Throwable $e) {return false;}
        $answers=$dns['answers']??null;
        if ($reply['exit']!==0 || ($dns['ok']??null)!==true || ($dns['rcode']??null)!==0 ||
            ($dns['truncated']??null)!==false || !is_array($answers) || !array_is_list($answers) || !$answers || count($answers)>64) return false;
        foreach ($answers as $address) if (!is_string($address) || ($packed=@inet_pton($address))===false || strlen($packed)!==4) return false;
        return true;
    }

    /** Fill the already confirmed runtime's RAM cache after startup recovery. */
    public function prefillRestoredCache(string $requestId): void
    {
        $initial=$this->state();
        if (($initial['phase']??null)!=='confirmed' ||
            ($initial['runtime_request_id']??$initial['request_id'])!==$requestId) return;
        $root=$this->store->directory(false);
        if ($root===null) return;
        $path=$root.'/config.lock';
        $this->regular($path,0,true);
        $lock=@fopen($path,'r');
        if (!is_resource($lock)) return;
        $nativeLock=null;
        try {
            // The guardian releases its startup lease on the next confirmed tick.
            $leaseDeadline=self::clock()+1.15;
            while (!flock($lock,LOCK_SH|LOCK_NB)) {
                if (self::clock()>=$leaseDeadline || $this->state()!==$initial) return;
                usleep(20000);
            }
            flock($lock,LOCK_UN);

            $view=$this->store->view();
            $intent=$this->store->intent();
            $active=$view['active']??null;
            $profile=$active['profile']??[];
            $hash=$initial['profile_hash'];
            $names=$this->store->approvedWarmup($hash);
            if (!$names || ($profile['performance']['cache']??false)!==true ||
                ($view['status']['state']??null)!=='confirmed' ||
                ($view['status']['request_id']??null)!==$requestId ||
                in_array($view['live_operation']['state']??null,['validating','applying','conflict'],true) ||
                ($intent['source_request_id']??null)!==$requestId ||
                ($intent['profile_hash']??null)!==$hash || ($active['profile_hash']??null)!==$hash ||
                !hash_equals($hash,AsusSmartDnsProfile::hash($profile))) return;

            $this->verifiedProbe($this->packagedTools());
            $probe=$this->paths['library'].'/dns-probe';
            [$pid,$ticks]=explode(' ',trim($this->primaryIdentity()));
            $primary=AsusDpiRuntime::identity((int)$pid);
            if (($primary['starttime']??null)!==$ticks) return;
            $nativePath=$this->paths['native'].'/state.lock';
            $this->regular($nativePath,0,true);
            $nativeLock=@fopen($nativePath,'r');
            if (!is_resource($nativeLock)) return;
            $deadline=self::clock()+2.8;
            foreach ($names as $name) {
                foreach (['A','AAAA'] as $family) {
                    foreach (['udp','tcp'] as $transport) {
                        if (self::clock()>=$deadline || $this->store->intent()!==$intent ||
                            $this->store->view()!==$view) return;
                        if (!flock($lock,LOCK_SH|LOCK_NB)) return;
                        // Rollback can bypass config.lock. Hold its native lock
                        // only for one short query and yield on contention.
                        try {
                            if (!flock($nativeLock,LOCK_SH|LOCK_NB)) return;
                            if (!$this->samePrefillLock($path,$lock) || !$this->samePrefillLock($nativePath,$nativeLock) ||
                                $this->state()!==$initial || $this->store->approvedWarmup($hash)!==$names ||
                                $this->liveBusy() || !$this->healthy() ||
                                $this->forwarding()!=='managed' || AsusDpiRuntime::identity((int)$pid)!==$primary ||
                                !AsusSmartDnsCandidate::ownsPorts((int)$pid,53,true)) return;
                            $timeout=min(350,(int)(($deadline-self::clock())*1000));
                            if ($timeout<1) return;
                            // Keep routing exceptions and local names within dnsmasq's ordinary policy.
                            $reply=$this->run([$probe,'127.0.0.1','53',$name,$family,$transport,(string)$timeout],
                                $timeout/1000+0.15);
                        } finally {flock($nativeLock,LOCK_UN);flock($lock,LOCK_UN);}
                        $dns=json_decode($reply['out'],true,12);
                        if (($dns['truncated']??false)!==true) break;
                    }
                }
            }
        } finally {
            if (is_resource($nativeLock)) fclose($nativeLock);
            flock($lock,LOCK_UN);fclose($lock);
        }
    }
    private function samePrefillLock(string $path,$stream): bool
    {
        $named=$this->regular($path,0,true);$held=fstat($stream);
        return is_array($held) && $named['dev']===$held['dev'] && $named['ino']===$held['ino'];
    }

    /** A restored route can precede the exact guardian's final tick. */
    public function awaitStockRelease(string $request): void
    {
        $state=$this->state();
        if (($state['phase']??null)!=='rolled_back' || $state['request_id']!==$request) throw new RuntimeException('stale_state');
        $end=self::clock()+3;
        while ($this->identity($state,'guard')!==null) {
            if (self::clock()>=$end) throw new RuntimeException('busy');
            usleep(20000);
        }
        if ($this->state()!==$state || $this->identity($state,'runtime')!==null) throw new RuntimeException('stale_state');
    }

    // A validated draft can outlive an interrupted native prepare. Never
    // attribute that native request to the newer draft or use its backup.
    private function preparedTicket(array $state): ?string
    {
        if ($state['phase']!=='prepared' || $state['guard_pid']!=='0' || $state['runtime_pid']!=='0' ||
            $state['deadline']!=='0.000' || ($state['runtime_pointer']??'')!=='' ||
            ($state['runtime_request_id']??$state['request_id'])!==$state['request_id'] ||
            ($state['runtime_port']??'6054')!=='6054' || $this->liveBusy()) return null;
        $view=$this->store->view();$job=$view['job'];
        if (($job['state']??null)!=='preview_ready' || $job['backup_id']!==null ||
            $view['active']!==null || $this->store->intent()!==null ||
            in_array($view['live_operation']['state']??null,['validating','applying','conflict'],true)) return null;
        // Bind the explicit rollback to both generations, including their boot IDs.
        return substr(hash('sha256',json_encode(['prepared',$state,$job],JSON_THROW_ON_ERROR)),0,32);
    }
    public function pendingPreparation(): ?string
    {
        $state=$this->state();
        return $state===null?null:$this->preparedTicket($state);
    }

    /** Caller holds the updater lease and the panel writer. No DNS rewrite or restart. */
    public function finishPreparation(string $ticket): void
    {
        $root=$this->paths['native'];$config=$this->store->directory(false);
        if ($config===null) throw new RuntimeException('stale_state');
        $locks=[];
        try {
            foreach ([$config.'/config.lock',$root.'/state.lock'] as $path) {
                $this->regular($path,0,true);
                $lock=@fopen($path,'r');
                if (!$lock) throw new RuntimeException('invalid_state');
                $locks[$path]=$lock;
                if (!flock($lock,LOCK_EX|LOCK_NB) || !$this->samePrefillLock($path,$lock)) throw new RuntimeException('busy');
            }
            $state=$this->state();
            if ($state===null || $this->preparedTicket($state)!==$ticket) throw new RuntimeException('stale_state');
            AsusSmartDnsCandidate::freePort(6054);
            if ($state['schema']==='2') AsusSmartDnsCandidate::freePort(6055);
            $baseline=$this->baseline();
            if (!$this->stockVerified($state,$baseline['hash'])) throw new RuntimeException('native_fallback_unavailable');
            foreach ($locks as $path=>$lock) if (!$this->samePrefillLock($path,$lock)) throw new RuntimeException('stale_state');
            if ($this->preparedTicket($state)!==$ticket || $this->state()!==$state) throw new RuntimeException('stale_state');
            // Do not write to the router's DNS settings, script or draft.
            // Retain every native field and the backup for the normal next prepare.
            $state['phase']='rolled_back';
            if (!self::validState($state)) throw new RuntimeException('invalid_state');
            $raw='';
            foreach ($state as $key=>$value) $raw.=$key."\t".$value."\n";
            $this->write($root.'/state',$raw,0600);
            if ($this->state()!==$state) throw new RuntimeException('invalid_state');
        } finally {foreach (array_reverse($locks) as $lock) fclose($lock);}
    }

    /** Read-only fallback proof before retrying a rejected boot preview. */
    public function resumeStockHealthy(string $baselineHash): bool
    {
        try {
            $state=$this->state();
            if ($state!==null && ($state['phase']!=='rolled_back' || $this->identity($state,'guard')!==null ||
                $this->identity($state,'runtime')!==null)) return false;
            return $this->stockVerified($state,$baselineHash);
        } catch (Throwable $e) {return false;}
    }
    private function stockVerified(?array $state,string $baselineHash): bool
    {
        if ($this->liveBusy() || $this->forwarding()!=='external') return false;
        $primary=$this->primaryIdentity();$baseline=$this->baseline();
        if ($baseline['hash']!==$baselineHash || $baseline['conflicts'] || ($baseline['includes_need_repair']??false) ||
            str_contains($baseline['snapshot']['hook']['value'],'NFQWS2 SMARTDNS MANAGED')) return false;
        $tools=$this->packagedTools();$probe=$this->verifiedProbe($tools);
        return $this->loopbackAnswer(53,'udp') && $this->loopbackAnswer(53,'tcp') && $this->verifiedProbe($tools)===$probe &&
            $this->primaryIdentity()===$primary && $this->baseline()===$baseline && $this->state()===$state && !$this->liveBusy();
    }
    /** The approved source must be the same root-owned main config and include graph. */
    public function repairIncludes(array $snapshot,?callable $bootAuthorized=null): void
    {
        $path=$this->paths['config'];$before=$this->regular($path,262144);
        $config=$this->readExact($path,262144);
        $expected=$snapshot['fingerprints']??[];
        $expectedConfig=$expected['dnsmasq_config']??[];
        $identity=['mode'=>$before['mode']&07777,'uid'=>$before['uid'],'links'=>$before['nlink'],
            'device'=>$before['dev'],'inode'=>$before['ino']];
        if (($expectedConfig['state']??null)!=='available' || ($expectedConfig['file']??null)!==$identity ||
            ($expectedConfig['sha256']??null)!==hash('sha256',$config))
            throw new RuntimeException('stale_baseline');
        $observed=AsusSmartDnsConfig::collect($config,$this->owner,true);
        if (($expected['dns_includes']??null)!==$observed['fingerprints'])
            throw new RuntimeException('stale_baseline');
        $identity=$this->primaryIdentity();
        $verify=function()use($config,$before,$identity,$bootAuthorized):void{
            $this->assertSamePrimaryConfig($config,$before);
            if ($this->primaryIdentity()!==$identity) throw new RuntimeException('stale_baseline');
            if ($bootAuthorized!==null && !$bootAuthorized()) throw new RuntimeException('stale_state');
        };
        $backup=function(array $files)use($verify,$bootAuthorized):void{
            $verify();
            if ($bootAuthorized!==null) $this->store->backupUpgradePermissions($files);
            else $this->store->backupPermissions($files);
            $verify();
        };
        AsusSmartDnsConfig::repair($config,$backup,$this->owner,$observed);
        $verify();
    }
    /** Only the bound confirmed/rolled-back job may repair its DNS sources during an upgrade. */
    public function repairUpgradeIncludes(array $job,array $fingerprints,bool $restored): void
    {
        $state=$this->checkedJob($job);
        if ($state['phase']!==($restored?'rolled_back':'confirmed') ||
            $state['boot_id']!==trim((string)file_get_contents('/proc/sys/kernel/random/boot_id')))
            throw new RuntimeException('stale_baseline');
        $path=$this->paths['config'];$before=$this->regular($path,262144);
        $config=$this->readExact($path,262144);
        $identity=$this->primaryIdentity();
        $verify=function()use($job,$state,$config,$before,$identity):void{
            $this->assertSamePrimaryConfig($config,$before);
            if ($this->checkedJob($job)!==$state || $this->primaryIdentity()!==$identity)
                throw new RuntimeException('stale_baseline');
        };
        $backup=function(array $files)use($verify):void{
            $verify();
            $this->store->backupUpgradePermissions($files);
            $verify();
        };
        AsusSmartDnsConfig::repair($config,$backup,$this->owner);
        if (!$restored) {
            // The managed generator can flatten the includes in the running
            // configuration. Use the previous protected graph for those files.
            AsusSmartDnsConfig::repairKnown($fingerprints,$backup,$this->owner);
        }
        $verify();
    }
    private function primaryIdentity(): string
    {
        $path=$this->paths['library'].'/primary-dns.sh';
        $this->regular($path,65536);
        $result=$this->run(['/bin/sh',$path,'identity'],3);
        if ($result['exit']!==0 || !preg_match('/^[1-9][0-9]{0,9} [1-9][0-9]{0,19}\n$/D',$result['out']))
            throw new RuntimeException('primary_dns_unverified');
        return $result['out'];
    }
    private function assertSamePrimaryConfig(string $config,array $before): void
    {
        $path=$this->paths['config'];$after=$this->regular($path,262144);
        foreach (['dev','ino','mode','uid','gid','nlink','size','mtime','ctime'] as $key) {
            if ($before[$key]!==$after[$key]) throw new RuntimeException('stale_baseline');
        }
        if ($this->readExact($path,262144)!==$config)
            throw new RuntimeException('stale_baseline');
    }
    public function healthy(): bool
    {
        $s=$this->state();
        if ($s===null || !in_array($s['phase'],['awaiting_confirmation','confirmed'],true) || !is_executable($s['runtime_exe'])) return false;
        $runtime=$this->identity($s,'runtime');
        $port=(int)($s['runtime_port']??6054);
        return $runtime!==null && $this->guardianIdentity($s)!==null && AsusSmartDnsCandidate::ownsPorts($runtime['pid'],$port);
    }
    private function guardianIdentity(array $state): ?array
    {
        $guard=$this->identity($state,'guard');
        if ($guard===null) return null;
        $cmd=explode("\0",rtrim((string)@file_get_contents('/proc/'.$guard['pid'].'/cmdline'),"\0"));
        return $cmd===['/bin/sh',$this->paths['native'].'/recovery.sh','guard',$state['request_id']]?$guard:null;
    }
    /** Require the same confirmed runtime, executable and DNS route before and after real probes. */
    public function engineResponseHealthy(string $engine,string $profileHash,string $requestId): bool
    {
        try {
            $installed=$this->installer->installedArtifact();
            $state=$this->state();
            if ($installed===null || !hash_equals($installed['sha256'],$engine) || $state===null ||
                $state['phase']!=='confirmed' || $state['profile_hash']!==$profileHash || $state['request_id']!==$requestId ||
                $state['runtime_exe']!==$this->installer->binaryDirectory().'/smartdns' || !$this->healthy() ||
                $this->liveBusy() || $this->forwarding()!=='managed') return false;
            $runtime=$this->identity($state,'runtime');
            if ($runtime===null || $runtime['exe']!==$state['runtime_exe']) return false;
            $exe='/proc/'.$runtime['pid'].'/exe';
            $binary=$installed['files']['smartdns'];
            $stat=@stat($exe);
            if (!$stat || $stat['size']!==$binary['size'] || @hash_file('sha256',$exe)!==$binary['sha256']) return false;
            $primary=$this->primaryIdentity();
            $probe=$this->verifiedProbe($this->packagedTools());
            $port=(int)($state['runtime_port']??6054);
            foreach ([$port,53] as $listener) {
                foreach (['udp','tcp'] as $transport) {
                    if (!$this->loopbackAnswer($listener,$transport)) return false;
                }
            }
            clearstatcache(true,$exe);$after=@stat($exe);
            $keys=array_flip(['dev','ino','mode','nlink','uid','gid','size','mtime','ctime']);
            if (!$after || array_intersect_key($after,$keys)!==array_intersect_key($stat,$keys)) return false;
            return $this->state()===$state && $this->identity($state,'runtime')===$runtime &&
                $this->primaryIdentity()===$primary && $this->forwarding()==='managed' &&
                $this->verifiedProbe($this->packagedTools())===$probe &&
                @hash_file('sha256',$exe)===$binary['sha256'] && !$this->liveBusy();
        } catch (Throwable $e) {return false;}
    }

    public function syncConfirmedEngineState(string $request,string $profileHash): void
    {
        $state=$this->state();
        if (($state['phase']??null)!=='confirmed' || $state['request_id']!==$request || $state['profile_hash']!==$profileHash ||
            !$this->healthy() || $this->forwarding()!=='managed' || !function_exists('fsync')) throw new RuntimeException('stale_state');
        $root=$this->paths['native'];
        foreach ([$root.'/state',$root] as $path) {
            $this->safePath($path);$named=@lstat($path);$file=@fopen($path,'rbe');
            if (!$named || !$file) throw new RuntimeException('storage_unavailable');
            try {
                $held=fstat($file);
                if (!$held || $held['dev']!==$named['dev'] || $held['ino']!==$named['ino'] || !@fsync($file)) {
                    throw new RuntimeException('storage_unavailable');
                }
            } finally {fclose($file);}
        }
        if ($this->state()!==$state || !$this->healthy() || $this->forwarding()!=='managed') throw new RuntimeException('stale_state');
    }

    /** Block another mutation until the native guardian has finished its handoff. */
    public function liveBusy(?string $restoreRequestId=null): bool
    {
        $root=$this->paths['native'];
        $this->safePath($root);
        if (!file_exists($root)) return false;
        $this->directory($root);
        foreach (['live-request','live-request.claimed','live-context','live-handoff','live-result','live-ack','live-cleanup','live-restore'] as $name) {
            clearstatcache(true,$root.'/'.$name);
            if (@lstat($root.'/'.$name)===false) continue;
            if ($restoreRequestId===null) return true;
            try {
                $state=$this->state();
                if (($state['schema']??null)!=='2' || $state['request_id']!==$restoreRequestId ||
                    $state['boot_id']!==AsusUpdateStore::boot()) return true;
                if ($this->guardianIdentity($state)===null)
                    return !$this->orphanStockMatchesJournal($state) ||
                        !$this->orphanStockCommand($state,'orphan-check') || $this->state()!==$state;
                // With a live guardian, allow only its exact failed restore.
                return $name!=='live-restore' || $state['phase']!=='conflict' ||
                    $this->restoreStamp($state)===null || $this->state()!==$state;
            } catch (RuntimeException $error) {
                return true;
            }
        }
        return false;
    }

    private function orphanStockMatchesJournal(array $state): bool
    {
        if (!in_array($state['phase'],['confirmed','rolling_back','conflict'],true)) return false;
        $job=$this->store->transaction();
        return ($job['request_id']??null)===$state['request_id'] &&
            ($job['boot']??null)===$state['boot_id'] && $job['profile_hash']===$state['profile_hash'];
    }

    private function orphanStockCommand(array $state,string $command): bool
    {
        // Use the packaged command with the existing protected JFFS data and
        // primitives. An interrupted runtime can still have an older JFFS dispatcher.
        $script=$this->paths['library'].'/recovery.sh';
        $this->regular($script,self::RECOVERY_FILE_LIMIT);
        return $this->run(['/bin/sh',$script,$command,$state['request_id'],$state['boot_id'],$state['profile_hash']],
            $command==='orphan-check'?3:35)['exit']===0;
    }

    public function needsRestoreBeforeNewConfiguration(string $requestId): bool
    {
        $state=$this->state();
        if (($state['phase']??null)!=='conflict' || $this->liveBusy($state['request_id'])) return false;
        $job=$this->store->transaction();
        return ($job['request_id']??null)===$state['request_id'] && $job['boot']===$state['boot_id'] &&
            $job['profile_hash']===$state['profile_hash'] &&
            in_array($job['state'],['applying','awaiting_confirmation','confirmed','rolling_back','conflict'],true) &&
            $this->store->receipt($requestId)===null && $this->state()===$state;
    }

    /** Package operations can recover only their exact owned DNS request. */
    public function packageRecoveryMode(array $job): ?string
    {
        $state=$this->ownedPackageState($job);
        if ($state===null) return null;
        $live=$this->store->liveOperation();
        if (in_array($live['state']??null,['validating','applying','conflict'],true)) return null;
        if ($state['boot_id']!==AsusUpdateStore::boot()) {
            return $state['schema']==='2' && in_array($state['phase'],['confirmed','conflict'],true)
                && $this->ownedPackageState($job)===$state?'previous_boot':null;
        }
        if ($state['phase']==='rolled_back') return 'restored';

        // A dead runtime can put the web journal into conflict before its
        // native guardian starts or finishes restoring the firmware resolver.
        if ($state['phase']==='rolling_back' ||
            ($state['phase']==='confirmed' && $this->identity($state,'runtime')===null)) {
            if ($this->guardianIdentity($state)!==null) return 'observe';
        }
        if (!in_array($state['phase'],['confirmed','conflict'],true)) return null;
        $busy=$this->liveBusy($state['request_id']);
        $current=$this->ownedPackageState($job);
        if ($current===null) return null;
        if ($current!==$state) return 'observe';
        return $busy?null:'current_boot';
    }

    private function ownedPackageState(array $job): ?array
    {
        $state=$this->state();
        return $state!==null && $job['request_id']===$state['request_id'] && $job['boot']===$state['boot_id'] &&
            $job['profile_hash']===$state['profile_hash'] && $this->store->transaction()===$job?$state:null;
    }

    /** A terminal journal entry alone cannot authorize package removal. */
    public function verifyPackageStock(array $job): void
    {
        $state=$this->ownedPackageState($job);
        if (($state['phase']??null)!=='rolled_back' || $state['boot_id']!==AsusUpdateStore::boot())
            throw new RuntimeException('stale_state');
        $this->awaitStockRelease($state['request_id']);
        $baseline=$this->baseline();
        if (!$this->resumeStockHealthy($baseline['hash']) || $this->ownedPackageState($job)!==$state)
            throw new RuntimeException('dns_restore_failed');
    }

    /** Restore verified firmware DNS before interpreting a previous live edit. */
    public function coldStock(): ?array
    {
        $before=$this->state();
        $boot=trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id',false,null,0,65));
        if (($before['schema']??null)!=='2' || $before['boot_id']===$boot) return null;
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$boot)) throw new RuntimeException('invalid_state');
        $root=$this->paths['native'];
        $recovery=$root.'/recovery.sh';
        if (($this->regular($recovery,262144)['mode']&0777)!==0700) throw new RuntimeException('invalid_state');
        $exit=$this->run(['/bin/sh',$recovery,'cold-stock',$before['request_id']],90);
        $prefix=implode("\t",['1',$before['boot_id'],$boot,$before['request_id'],$before['runtime_request_id'],$before['profile_hash']]);
        if ($exit['exit']!==0 || !preg_match('/\A'.preg_quote($prefix,'/').'\t([a-f0-9]{64})\n\z/',$exit['out'],$proof)) {
            throw new RuntimeException('dns_restore_failed');
        }
        $receipt=$root.'/live-stock.receipt';$complete=$root.'/live-stock.complete';
        $this->regular($receipt,16384,true);$this->regular($complete,128,true);
        $bytes=$this->readExact($receipt,16384);
        $after=$before;$after['phase']='rolled_back';
        if (!hash_equals($proof[1],hash('sha256',$bytes)) || $this->readExact($complete,128)!=="1\t{$proof[1]}\n"
            || $this->state()!==$after || $this->liveBusy()) throw new RuntimeException('invalid_state');
        $claim=null;
        if (preg_match('/^claim\t([^\n]+)$/m',$bytes,$row)!==1) throw new RuntimeException('invalid_state');
        if ($row[1]!=='-') {
            $fields=explode("\t",$row[1]);
            if (count($fields)!==11 || $fields[0]!=='1' || $fields[1]!==$before['boot_id'] ||
                $fields[2]!==$before['request_id'] || !preg_match('/^[a-f0-9]{32}$/D',$fields[3]) ||
                !preg_match('/^[a-f0-9]{64}$/D',$fields[4]) || !preg_match('/^[a-f0-9]{64}$/D',$fields[5])) {
                throw new RuntimeException('invalid_state');
            }
            $claim=['request_id'=>$fields[3],'base_hash'=>$fields[4],'profile_hash'=>$fields[5]];
        }
        return ['old_boot'=>$before['boot_id'],'current_boot'=>$boot,'guard_id'=>$before['request_id'],
            'runtime_request_id'=>$before['runtime_request_id'],'profile_hash'=>$before['profile_hash'],'claim'=>$claim];
    }

    /** Read-only and separate from the guardian/process identity check. */
    public function forwarding(): string
    {
        try {
            $config=$this->readExact($this->paths['config'],262144);
            $file=AsusSmartDnsHook::LIVE_SERVERS_FILE;
            $pointer=null;
            if (preg_match('/^[ \t]*servers-file='.preg_quote($file,'/').'[ \t\r]*$/m',$config)) {
                $state=$this->state();
                if (($state['schema']??null)!=='2') return 'external';
                $this->directory(dirname($file),false,false);
                $stamp=$this->regular($file,64);
                if (($stamp['mode']&0777)!==0644) return 'external';
                $pointer=$this->readExact($file,64);
                $after=$this->regular($file,64);
                foreach (['dev','ino','size','mode','mtime','ctime'] as $field) if ($stamp[$field]!==$after[$field]) return 'external';
                if ($pointer!=="server=127.0.0.1#{$state['runtime_port']}\n"
                    || $stamp['dev'].':'.$stamp['ino'].':'.hash('sha256',$pointer)!==$state['runtime_pointer']) return 'external';
            }
            return AsusSmartDnsHook::isForwarded($config,$pointer)?'managed':'external';
        } catch (Throwable $e) {return 'unknown';}
    }
    public function lastCode(string $id): ?string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('invalid_request');
        $path=$this->paths['native'].'/recovery.log';
        if (!file_exists($path) && !is_link($path)) return null;
        $raw=$this->readExact($path,65536);$code=null;
        $allowed=['timed_out','runtime_lost','interrupted','hook_conflict','primary_dns_unverified','dns_restart_failed','dns_validation_failed','runtime_stop_failed','invalid_state'];
        foreach (explode("\n",$raw) as $line) if (preg_match('/^[0-9]+\.[0-9]{3} ([a-f0-9]{32}) ([a-z_]{1,64})$/D',$line,$m) && $m[1]===$id && in_array($m[2],$allowed,true)) $code=$m[2];
        return $code;
    }
    private function checkedJob(array $job): array
    {
        $s=$this->state();
        if ($s===null || $s['request_id']!==($job['request_id']??null) || $s['profile_hash']!==($job['profile_hash']??null)) throw new RuntimeException('invalid_state');
        return $s;
    }
    private function run(array $arguments,float $seconds=35,array $environment=[]): array
    {
        $p=@proc_open($arguments,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,'/',['PATH'=>'/usr/bin:/bin','LANG'=>'C']+$environment);
        if (!is_resource($p)) throw new RuntimeException('guard_unavailable');
        foreach ($pipes as $pipe) stream_set_blocking($pipe,false);
        $end=self::clock()+$seconds;$out='';$err='';$done=false;$exit=null;
        try {
            do {
                $out.=stream_get_contents($pipes[1],8193-strlen($out));$err.=stream_get_contents($pipes[2],8193-strlen($err));
                if (strlen($out)>8192 || strlen($err)>8192) throw new RuntimeException('output_limit');
                $s=proc_get_status($p);
                if (!$s['running']) {$exit=$s['exitcode'];$done=true;break;}
                if (self::clock()>=$end) throw new RuntimeException('timed_out');
                usleep(10000);
            } while (true);
            $out.=stream_get_contents($pipes[1],8193-strlen($out));
            if (strlen($out)>8192) throw new RuntimeException('output_limit');
            return ['exit'=>$exit,'out'=>$out];
        } finally {
            if (!$done) {proc_terminate($p,15);usleep(100000);$s=proc_get_status($p);if ($s['running']) proc_terminate($p,9);}
            foreach ($pipes as $pipe) fclose($pipe);
            proc_close($p);
        }
    }
    private static function clock(): float { $time=hrtime();return $time[0]+$time[1]/1e9; }
    private function control(string $operation,array $job,?float $restoreUntil=null): array
    {
        if (!in_array($operation,['forward','confirm','rollback','dns'],true)) throw new RuntimeException('invalid_request');
        $this->checkedJob($job);
        $end=self::clock()+($operation==='rollback'?15:2);
        $command=['/bin/sh',$this->paths['native'].'/recovery.sh',$operation,$job['request_id']];
        $environment=$restoreUntil===null?[]:['NFQWS_SMARTDNS_RESTORE_UNTIL'=>sprintf('%.3F',$restoreUntil)];
        do {
            $seconds=$restoreUntil===null?35:$restoreUntil-AsusUpdateStore::uptime();
            if ($seconds<=0) throw new RuntimeException('timed_out');
            $r=$this->run($command,$seconds,$environment);
            // Exit3 means the native state lock was not acquired; no state,
            // hook or service action has run. Never replay another exit code.
            if ($r['exit']!==3 || self::clock()>=$end) return $r;
            usleep(10000);
        } while (true);
    }
    public function guard(array $job,array $profile): array
    {
        $state=$this->checkedJob($job);
        if ($state['phase']!=='prepared' || $state['guard_pid']!=='0' || $state['runtime_pid']!=='0') throw new RuntimeException('invalid_state');
        try {
            $bundle=$this->installer->binaryDirectory();$digest=basename($bundle);
            if (!preg_match('/^[a-f0-9]{64}$/D',$digest) || !hash_equals($job['profile_hash'],AsusSmartDnsProfile::hash($profile))) throw new RuntimeException('invalid_state');
            $jobs=$this->store->directory(true).'/jobs';$this->directory($jobs,true);$run=$jobs.'/'.$job['request_id'];
            if (file_exists($run) || is_link($run)) throw new RuntimeException('invalid_state');
            $port=(int)($state['runtime_port']??6054);
            $config=AsusSmartDnsProfile::withPrivateCachePath(AsusSmartDnsProfile::render($profile,$port)['config'],$run);
            if ($state['schema']==='2') {
                $canaryFile=$this->paths['library'].'/live-canary.php';
                $this->regular($canaryFile,16384);
                require_once $canaryFile;
                $canary=new AsusSmartDnsLiveCanary($state['runtime_request_id'],$port);
                $config=rtrim($config,"\n")."\n".$canary->directive()."\n";
            }
            $this->directory($run,true);$this->write($run.'/runtime.conf',$config,0600);$this->write($run.'/engine.digest',$digest."\n",0600);
            if (isset($this->deps['launch'])) ($this->deps['launch'])($job['request_id']);
            else {
                $r=$this->run([AsusDpiRuntime::BUSYBOX,'start-stop-daemon','-S','-b','-p',$run.'/guardian-launch.pid','-x','/bin/sh','--',$this->paths['native'].'/recovery.sh','guard',$job['request_id']],3);
                if ($r['exit']!==0) throw new RuntimeException('guard_unavailable');
            }
            // The live owner handshake can already use three seconds and the
            // runtime five polls before the guardian publishes its proof.
            // Leave room for protected filesystem operations on this backend.
            $seconds=$state['schema']==='2' && NfqwsPlatform::current()==='asus-entware'?
                self::LIVE_GUARD_START_SECONDS:8;
            return $this->waitForGuardian($job,$bundle.'/smartdns',$port,$seconds);
        } catch (Throwable $error) {
            try {$cleanup=$this->control('rollback',$job);if ($cleanup['exit']!==0 || $this->checkedJob($job)['phase']!=='rolled_back') throw new RuntimeException('guard_unavailable');}
            catch (Throwable $cleanupError) {throw new AsusSmartDnsUnresolvedGuard('guard_unavailable');}
            throw $error;
        }
    }
    private function waitForGuardian(array $job,string $executable,int $port,float $seconds): array
    {
        $end=self::clock()+$seconds;
        do {
            $state=$this->checkedJob($job);$guard=$this->guardianIdentity($state);$runtime=$this->identity($state,'runtime');
            if ($state['phase']!=='prepared') break;
            if ($guard!==null && $runtime!==null && $runtime['exe']===$executable) {
                $ready=$this->paths['native'].'/ready';
                if (is_file($ready)) {
                    $this->regular($ready,512,true,atomic:true);$proof=explode(' ',trim(file_get_contents($ready)));
                    if ($proof===[$job['request_id'],(string)$guard['pid'],$guard['starttime'],$guard['boot_id']]
                        && AsusSmartDnsCandidate::ownsPorts($runtime['pid'],$port) && self::clock()<$end)
                        return ['guard_identity'=>$guard,'identity'=>$runtime];
                }
            }
            usleep(20000);
        } while (self::clock()<$end);
        throw new RuntimeException('guard_unavailable');
    }
    public function forward(array $job): array
    {
        $baseline=$this->baseline();
        if (!hash_equals($job['baseline_hash'],$baseline['hash']) || ($baseline['includes_need_repair']??false)===true)
            throw new RuntimeException('stale_baseline');
        $r=$this->control('forward',$job);
        if ($r['exit']!==0) {
            $code=trim($r['out']);
            throw new RuntimeException(in_array($code,['hook_conflict','primary_dns_unverified','dns_restart_failed','dns_validation_failed','guard_unavailable','invalid_state'],true)?$code:'connection_failed');
        }
        $state=$this->checkedJob($job);
        if ($state['phase']!=='awaiting_confirmation') throw new RuntimeException('invalid_state');
        return ['deadline_uptime'=>(float)$state['deadline']];
    }
    public function dns(): bool
    {
        $job=$this->store->transaction();return $job!==null && $this->control('dns',$job)['exit']===0;
    }
    public function confirm(array $job): bool
    {
        $state=$this->checkedJob($job);$runtime=$this->identity($state,'runtime');
        return $runtime!==null && AsusSmartDnsCandidate::ownsPorts($runtime['pid'],(int)($state['runtime_port']??6054)) && $this->control('confirm',$job)['exit']===0 && $this->checkedJob($job)['phase']==='confirmed';
    }
    private function recoveryLog(): ?array
    {
        $path=$this->paths['native'].'/recovery.log';
        try {
            if (!file_exists($path) && !is_link($path)) return ['raw'=>'','identity'=>null];
            $before=$this->regular($path,65536);$raw=$this->readExact($path,65536);$after=$this->regular($path,65536);
            foreach (['dev','ino','size','mtime','ctime'] as $key) if ($before[$key]!==$after[$key]) return null;
            return $raw==='' || str_ends_with($raw,"\n")?['raw'=>$raw,'identity'=>[$after['dev'],$after['ino']]]:null;
        } catch (Throwable $e) {return null;}
    }
    /** A fresh append can identify this attempt even if its marker is gone. */
    private function freshRecoveryCode(?array $before,string $request): ?string
    {
        if ($before===null) return null;
        $after=$this->recoveryLog();$size=strlen($before['raw']);
        if ($after===null || ($before['identity']!==null && $before['identity']!==$after['identity'])
            || strlen($after['raw'])<=$size || !str_starts_with($after['raw'],$before['raw'])) return null;
        $fresh=null;
        foreach (explode("\n",substr($after['raw'],$size)) as $line) {
            if ($line==='') continue;
            if (!preg_match('/^[0-9]+\.[0-9]{3} ([a-f0-9]{32}) ([a-z_]{1,64})$/D',$line,$m) || $m[1]!==$request) return null;
            $fresh=$m[2];
        }
        return $fresh;
    }
    private function restoreStamp(array $state): ?array
    {
        $path=$this->paths['native'].'/live-restore';
        clearstatcache(true,$path);
        if (@lstat($path)===false) return null;
        try {
            $before=$this->regular($path,256,true);
            $raw=$this->readExact($path,256);
            $after=$this->regular($path,256,true);
        } catch (RuntimeException $error) {
            // The guardian may remove its own marker after publishing completion.
            clearstatcache(true,$path);
            if (@lstat($path)===false) return null;
            throw $error;
        }
        $fields=array_flip(['dev','ino','mode','uid','gid','size','mtime','ctime','nlink']);
        $stamp=array_intersect_key($after,$fields);
        if ($stamp!==array_intersect_key($before,$fields) || $raw!=="1\t{$state['request_id']}\t{$state['boot_id']}\n")
            throw new RuntimeException('invalid_state');
        return $stamp;
    }
    /** An old on-device guardian may outlive its short shell waiter. From
     * that point observe the one published request without issuing rollback again. */
    private function waitForUpdateRestore(array $before,?array $log,float $until,int $exit,array $guard): bool
    {
        if (!in_array($exit,[0,1],true)) return false;
        $seen=null;
        while (AsusUpdateStore::uptime()<$until) {
            $stamp=$this->restoreStamp($before);
            $state=$this->checkedJob($before);
            $phase=$state['phase'];
            if ($state!==array_replace($before,['phase'=>$phase]) || AsusUpdateStore::boot()!==$before['boot_id'])
                return false;
            if ($phase==='conflict') return false;
            if ($stamp!==null) {
                if ($seen!==null && $stamp!==$seen) return false;
                $seen=$stamp;
            }
            if ($phase==='rolled_back' && $stamp===null) {
                return ($exit===0 || $seen!==null || $this->freshRecoveryCode($log,$before['request_id'])==='rolled_back')
                    && $this->identity($state,'runtime')===null && !$this->liveBusy()
                    && $this->checkedJob($before)===$state && AsusUpdateStore::uptime()<$until;
            }
            if (!in_array($phase,['confirmed','rolling_back','rolled_back'],true) || $stamp===null) return false;
            if ($phase!=='rolled_back' && $this->guardianIdentity($state)!==$guard) {
                // A finished guardian may exit between the journal and /proc reads.
                if ($this->checkedJob($before)['phase']!=='rolled_back') return false;
                continue;
            }
            usleep(100000);
        }
        return false;
    }
    /** Only a fresh append from this restore can authorize a boot retry. */
    public function restoreFailure(): ?string { return $this->restoreFailure; }
    public function restore(array $job,array $snapshot,?float $applyDeadline=null): bool
    {
        $this->restoreFailure=null;$log=$this->recoveryLog();
        $before=$this->checkedJob($job);
        if ($applyDeadline===null && $before['schema']==='2' && $before['boot_id']===AsusUpdateStore::boot() &&
            $this->liveBusy() && $this->guardianIdentity($before)===null) {
            $ok=$this->orphanStockMatchesJournal($before) &&
                $this->orphanStockCommand($before,'orphan-stock') && $this->checkedJob($job)['phase']==='rolled_back';
        } elseif ($applyDeadline!==null && $before['schema']==='2') {
            require_once __DIR__.'/update-deadline.php';
            $remaining=$applyDeadline-AsusUpdateStore::uptime();
            if (!is_finite($remaining) || $remaining<=0 || $remaining>AsusUpdateApplyBudget::MAX_SECONDS
                || $before['phase']!=='confirmed' || $before['boot_id']!==AsusUpdateStore::boot() || $this->liveBusy()) return false;
            $guard=$this->guardianIdentity($before);
            if ($guard===null) return false;
            $exit=$this->control('rollback',$job,$applyDeadline)['exit'];
            $ok=$this->waitForUpdateRestore($before,$log,$applyDeadline,$exit,$guard);
        } else {
            $ok=$this->control('rollback',$job)['exit']===0 && $this->checkedJob($job)['phase']==='rolled_back';
        }
        if (!$ok && $this->freshRecoveryCode($log,$job['request_id'])==='dns_restart_failed')
            $this->restoreFailure='dns_restart_failed';
        return $ok;
    }
    public function stop(array $job): bool
    { $s=$this->checkedJob($job);return $s['phase']==='rolled_back' && $this->identity($s,'runtime')===null; }
    public function dependencies(): array
    {
        $out=[];foreach (['baseline','prepare','guard','forward','dns','confirm','restore','stop'] as $name) $out[$name]=[$this,$name];
        $out['repair_includes']=[$this,'repairIncludes'];
        // A confirmed guardian remains alive; it drops only its two leases on
        // its next native tick. A rolled-back guardian exits itself.
        $out['release']=static function(array $job): void {};
        return $out;
    }
}
