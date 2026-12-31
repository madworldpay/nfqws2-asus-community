<?php
require_once __DIR__.'/dpi-catalog.php';
require_once __DIR__.'/dpi-runtime.php';
require_once __DIR__.'/openwrt-dpi.php';
/** Fixed HTTPS transport. Constructor overrides are trusted test dependencies, never HTTP input. */
final class AsusDpiDownload
{
    public function __construct(private string $ca='/opt/etc/ssl/certs/ca-certificates.crt',private array $hosts=['github.com','release-assets.githubusercontent.com'],private int $port=443,private int $maxBytes=8388608) {}
    private function trusted(string $url): void
    {
        $p=parse_url($url);
        if(strlen($url)>4096||preg_match('/[^\x21-\x7e]/',$url)||!is_array($p)||($p['scheme']??'')!=='https'||
            !in_array($p['host']??'',$this->hosts,true)||($p['port']??443)!==$this->port)throw new RuntimeException('untrusted_download');
        foreach(['user','pass','fragment'] as $k)if(isset($p[$k]))throw new RuntimeException('untrusted_download');
    }
    public function fetch(array $artifact,string $dest,float $deadline): void
    {
        if(!extension_loaded('openssl')||!is_readable($this->ca))throw new RuntimeException('https_unavailable');
        $expected=$artifact['size'];if(!is_int($expected)||$expected<1||$expected>$this->maxBytes)throw new RuntimeException('download_size');
        $url=$artifact['url'];$f=null;$out=null;
        try {
            for($redirects=0;;$redirects++) {
                $this->trusted($url);$remaining=$deadline-microtime(true);
                if($remaining<=0)throw new RuntimeException('timed_out');
                $context=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false,'cafile'=>$this->ca],
                    'http'=>['timeout'=>min(15,$remaining),'follow_location'=>0,'max_redirects'=>0,'ignore_errors'=>true,'protocol_version'=>1.1,
                        'header'=>"Accept: application/octet-stream\r\nAccept-Encoding: identity\r\nConnection: close\r\nUser-Agent: NFQWS2-ASUS-DPI/1\r\n"]]);
                $f=@fopen($url,'rb',false,$context);if(!$f)throw new RuntimeException('download_failed');
                $headers=stream_get_meta_data($f)['wrapper_data']??[];$status=0;$location=null;$length=null;$encoding=null;
                foreach($headers as $h) {
                    if(preg_match('~^HTTP/\S+ ([0-9]{3})\b~',$h,$m)){$status=(int)$m[1];$location=null;$length=null;$encoding=null;}
                    elseif(stripos($h,'Location:')===0){if($location!==null)throw new RuntimeException('download_redirect');$location=trim(substr($h,9));}
                    elseif(stripos($h,'Content-Length:')===0){$v=trim(substr($h,15));if($length!==null||!preg_match('/^[0-9]+$/D',$v)||strlen($v)>8)throw new RuntimeException('download_size');$length=(int)$v;}
                    elseif(stripos($h,'Content-Encoding:')===0)$encoding=trim(substr($h,17));
                }
                if(in_array($status,[301,302,303,307,308],true)) {
                    fclose($f);$f=null;if($redirects>=3||!is_string($location))throw new RuntimeException('download_redirect');
                    $this->trusted($location);$url=$location;continue;
                }
                if($status!==200)throw new RuntimeException('download_failed');
                if(($length!==null&&$length!==$expected)||($encoding!==null&&strtolower($encoding)!=='identity'))throw new RuntimeException('download_size');
                break;
            }
            $out=@fopen($dest,'xb');if(!$out)throw new RuntimeException('invalid_state');chmod($dest,0600);
            $hash=hash_init('sha256');$count=0;
            while(!feof($f)) {
                $remaining=$deadline-microtime(true);if($remaining<=0)throw new RuntimeException('timed_out');
                $timeout=min(5,$remaining);stream_set_timeout($f,(int)$timeout,(int)(($timeout-(int)$timeout)*1000000));
                $data=@fread($f,min(16384,$expected+1-$count));
                if($data===false||stream_get_meta_data($f)['timed_out'])throw new RuntimeException('download_failed');
                $count+=strlen($data);if($count>$expected)throw new RuntimeException('download_size');
                hash_update($hash,$data);if(fwrite($out,$data)!==strlen($data))throw new RuntimeException('insufficient_space');
            }
            if($count!==$expected)throw new RuntimeException('download_size');
            if(!hash_equals($artifact['sha256'],hash_final($hash)))throw new RuntimeException('download_hash');
            if(!fflush($out))throw new RuntimeException('insufficient_space');
        } catch(Throwable $e) {if(is_resource($out))fclose($out);$out=null;if(is_file($dest)&&!is_link($dest))@unlink($dest);throw $e;}
        finally {if(is_resource($f))fclose($f);if(is_resource($out))fclose($out);}
    }
}
final class AsusDpiInstaller
{
    private string $root;
    public function __construct(?string $root=null,private int $owner=0,private ?array $artifact=null,private mixed $fetcher=null,private mixed $prober=null,private ?string $legacyBundle=null,private ?string $sniBundle=null)
    {$this->root=$root??AsusDpiStore::optPath('/lib/nfqws2-asus/dpi-detector');}
    private function primaryArtifact(): array
    {
        if($this->artifact!==null)return $this->artifact;
        if(NfqwsPlatform::native())return NfqwsOpenWrtDpi::artifact();
        if (NfqwsPlatform::current() === 'keenetic-entware') {
            require_once __DIR__.'/entware-package.php';
            $panel = NfqwsEntwarePackage::installed('nfqws2-keenetic-community');
            $arch = $panel['architecture'] ?? '';
            $record = NfqwsPlatform::sharedFile('keenetic-dpi-artifact.json', __DIR__.'/missing-keenetic-artifact');
            $raw = @file_get_contents($record, false, null, 0, 16385);
            if (!is_string($raw) || strlen($raw) > 16384) throw new RuntimeException('unsupported_abi');
            $spec = json_decode($raw, true);
            $engine = ['aarch64-3.10'=>'arm64','mips-3.4'=>'mips','mipsel-3.4'=>'mipsel'][$arch] ?? '';
            if ($engine === '' || !is_array($spec)) throw new RuntimeException('unsupported_abi');
            return NfqwsOpenWrtDpi::select($spec, $arch, $engine);
        }
        $p=@proc_open([AsusDpiRuntime::BUSYBOX,'sh','-c','. /opt/lib/nfqws2-asus/abi.sh; asus_entware_primary_abi'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','a']],$pipes,'/',['PATH'=>'/usr/bin:/bin:/opt/bin','LANG'=>'C']);
        if(!is_resource($p))throw new RuntimeException('unsupported_abi');$abi=stream_get_contents($pipes[1],64);fclose($pipes[1]);$exit=proc_close($p);
        if($exit!==0)throw new RuntimeException('unsupported_abi');return AsusDpiCatalog::artifact(trim($abi));
    }
    private function directory(bool $create): bool
    {
        for($p=$this->root;$p!=='/'&&$p!=='.';$p=dirname($p))if(is_link($p))throw new RuntimeException('invalid_state');
        if(!is_dir($this->root)){if(!$create)return false;if(!mkdir($this->root,0711)||!chmod($this->root,0711))throw new RuntimeException('invalid_state');}
        clearstatcache();$s=lstat($this->root);
        if(($s['mode']&0170000)!==0040000||$s['uid']!==$this->owner||($s['mode']&0777)!==0711)throw new RuntimeException('invalid_state');return true;
    }
    public static function availableMemoryKiB(string $raw): int
    {
        // Keep the existing public API and the conservative old-kernel fallback.
        return AsusDpiLoadPolicy::availableMemoryKiB($raw);
    }
    public function cleanupStages(?string $activeJob=null): void
    {
        if(!$this->directory(false))return;
        foreach(scandir($this->root) as $name){
            if(!preg_match('/^\.(?:stage|active)-([a-f0-9]{24}|[a-f0-9]{32})$/D',$name,$m)||$m[1]===$activeJob)continue;
            $path=$this->root.'/'.$name;$s=lstat($path);
            if($s&&($s['mode']&0170000)===0100000&&$s['uid']===$this->owner&&$s['nlink']===1&&$s['size']<=8388608)@unlink($path);
        }
    }
    /** CPU, memory and descriptor counts are observations, not capacity limits. */
    public static function memoryAvailability(int $availableKiB,?array $run=null,?array $artifact=null):array
    {
        return ['available'=>true,'code'=>'ready'];
    }
    public function availability(?array $run=null): array
    {
        try {
            // A retained, pinned executable may differ from the install preference.
            $artifact=$run===null?$this->primaryArtifact():$this->installedArtifact();
            $cap=(new AsusDpiRuntime())->capabilities();if(!$cap['available'])return $cap;
            if(time()<1704067200)return ['available'=>false,'code'=>'invalid_clock'];
            if(!extension_loaded('openssl')||!is_readable(NfqwsPlatform::translate('/opt/etc/ssl/certs/ca-certificates.crt')))return ['available'=>false,'code'=>'https_unavailable'];
            $memory=self::memoryAvailability(self::availableMemoryKiB(file_get_contents('/proc/meminfo')),$run,$artifact);
            if(!$memory['available'])return $memory;
            if($run!==null){$load=AsusDpiLoadPolicy::runtime($run['options']??[]);if(!$load['available'])return ['available'=>false,'code'=>$load['code']];}
            if((float)@disk_free_space(NfqwsPlatform::native()?'/usr/lib/nfqws2':'/opt')<12582912)return ['available'=>false,'code'=>'insufficient_space'];
            return ['available'=>true,'code'=>'ready'];
        }catch(Throwable $e){return ['available'=>false,'code'=>in_array($e->getMessage(),['unsupported_abi','invalid_state'],true)?$e->getMessage():'unsupported_runtime'];}
    }
    /** A marker is trusted only in the managed directory, with single ownership. */
    private function marker(string $name): ?array
    {
        $path=$this->root.'/'.$name;
        clearstatcache(true,$path);$s=@lstat($path);if(!$s)return null;
        if(($s['mode']&0170000)!==0100000||$s['uid']!==$this->owner||($s['mode']&0777)!==0600||
            $s['nlink']!==1||$s['size']>2048)throw new RuntimeException('invalid_state');
        $meta=json_decode((string)@file_get_contents($path),true,8);
        if(!is_array($meta))throw new RuntimeException('invalid_state');
        return $meta;
    }
    private static function matches(array $meta,array $candidates,string $version): ?array
    {
        foreach($candidates as $a){
            if($meta===['version'=>$a['version']??$version,'sha256'=>$a['sha256']])return $a;
        }
        return null;
    }
    private function validBinary(array $a): bool
    {
        $path=$this->root.'/'.$a['sha256'];clearstatcache(true,$path);$b=@lstat($path);
        return $b&&($b['mode']&0170000)===0100000&&$b['uid']===$this->owner&&($b['mode']&0777)===0755&&
            $b['nlink']===1&&$b['size']===$a['size']&&hash_equals($a['sha256'],(string)@hash_file('sha256',$path));
    }
    // 160–162 could leave two markers for rollback. Keep honoring the versioned
    // one. New upgrades switch the primary marker only after probing the new file.
    private function previous(array $artifact, ?array $meta): ?array
    {
        if ($meta === null) return null;
        $candidate = self::matches($meta, $artifact['previous_installed'] ?? [], '');
        if ($candidate === null || !preg_match('/^[a-f0-9]{64}$/D', $candidate['sha256'])) return null;
        return $this->validBinary($candidate) ? $candidate : null;
    }
    private function activationFile(array $artifact): string
    {
        $version=AsusDpiCatalog::load()['version'];
        $side='active-'.$version.'.json';
        $current=array_merge([$artifact],$artifact['accepted_installed']??[]);
        $meta=$this->marker($side);
        if($meta!==null){
            if(!self::matches($meta,$current,$version))throw new RuntimeException('invalid_state');
            return $side;
        }
        $old=$this->marker('active.json');
        if($old===null||self::matches($old,$current,$version))return 'active.json';
        if($this->previous($artifact,$old)!==null)return 'active.json';
        throw new RuntimeException('invalid_state');
    }
    private function installedArtifact(): ?array
    {
        if(!$this->directory(false))return null;
        $version=AsusDpiCatalog::load()['version'];
        $meta=$this->marker('active-'.$version.'.json')??$this->marker('active.json');
        if($meta===null)return null;
        $a=$this->primaryArtifact();
        $selected=self::matches($meta,array_merge([$a],$a['accepted_installed']??[]),$version);
        return $selected!==null&&$this->validBinary($selected)?$selected:null;
    }
    public function installed(): array
    {
        $info = ['installed'=>false, 'version'=>null];
        if (!$this->directory(false)) return $info;
        $version = AsusDpiCatalog::load()['version'];
        if ($this->installedArtifact() !== null) return ['installed'=>true, 'version'=>$version];
        if ($this->marker('active-'.$version.'.json') === null) {
            $meta = $this->marker('active.json');
            if ($meta !== null) {
                $previous = $this->previous($this->primaryArtifact(), $meta);
                if ($previous !== null) $info['previous_version'] = $previous['version'];
            }
        }
        return $info;
    }
    public function binary(): string
    {$a=$this->installedArtifact();if($a===null)throw new RuntimeException('not_installed');return $this->root.'/'.$a['sha256'];}
    public function sniBinary(): ?string
    {
        $installed=$this->installedArtifact();
        if($installed===null)return null;
        if(($installed['sni_matches']??false)===true)return $this->root.'/'.$installed['sha256'];
        $spec=$this->primaryArtifact()['sni_analysis']??null;
        if(!is_array($spec)||!is_int($spec['size']??null)||$spec['size']<64||$spec['size']>8388608||
            !is_string($spec['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$spec['sha256']))return null;
        $path=$this->sniBundle??AsusDpiStore::optPath('/libexec/nfqws2-asus/optional/dpi-detector-arm64-sni');
        for($parent=$path;$parent!=='/'&&$parent!=='.';$parent=dirname($parent))if(is_link($parent))return null;
        clearstatcache(true,$path);$s=@lstat($path);
        if(!$s||($s['mode']&0177777)!==0100755||$s['uid']!==$this->owner||$s['nlink']!==1||$s['size']!==$spec['size'])
            return null;
        if(!hash_equals($spec['sha256'],(string)hash_file('sha256',$path)))return null;
        $header=file_get_contents($path,false,null,0,64);
        return is_string($header)&&NfqwsOpenWrtDpi::matchesElf($header,['elf_class'=>2,'elf_machine'=>183])?$path:null;
    }
    public function supportsSniMatches(): bool {return $this->sniBinary()!==null;}
    /** Only pinned managed executables and their activation marker. Reports,
     * preferences, packaged optional assets and manual files are retained. */
    public function uninstall(): void
    {
        if(!$this->directory(false))return;
        $artifact=$this->primaryArtifact();$candidates=array_merge([$artifact],$artifact['accepted_installed']??[]);$paths=[];
        $version=AsusDpiCatalog::load()['version'];$markers=[];
        foreach(['active-'.$version.'.json','active.json'] as $name){
            $meta=$this->marker($name);if($meta===null)continue;
            if(!self::matches($meta,$candidates,$version)){
                $previous=self::matches($meta,$artifact['previous_installed']??[],$version);
                if($name!=='active.json'||$previous===null)throw new RuntimeException('invalid_state');
                $candidates[]=$previous;
            }
            $markers[]=$this->root.'/'.$name;
        }
        // Validate every candidate before deleting the first file. A symlink
        // or modified binary must never turn removal into arbitrary deletion.
        foreach($candidates as $a){
            $path=$this->root.'/'.$a['sha256'];clearstatcache(true,$path);$b=@lstat($path);if(!$b)continue;
            if(($b['mode']&0170000)!==0100000||$b['uid']!==$this->owner||($b['mode']&0777)!==0755||$b['nlink']!==1||$b['size']!==$a['size']||!hash_equals($a['sha256'],hash_file('sha256',$path)))throw new RuntimeException('invalid_state');
            $paths[]=$path;
        }
        foreach($paths as $path)if(!@unlink($path))throw new RuntimeException('remove_failed');
        foreach($markers as $marker)if(!@unlink($marker))throw new RuntimeException('remove_failed');
    }
    private function copyLegacyBundle(array $artifact,string $dest): void
    {
        if(($artifact['name']??null)!=='dpi-detector-armv5te')throw new RuntimeException('invalid_state');
        $source=$this->legacyBundle??(NfqwsPlatform::native()?'/usr/share/nfqws2/optional/dpi-detector-armv5te':AsusDpiStore::optPath('/libexec/nfqws2-asus/optional/dpi-detector-armv5te'));
        for($p=$source;$p!=='/'&&$p!=='.';$p=dirname($p))if(is_link($p))throw new RuntimeException('invalid_state');
        $s=@lstat($source);
        if(!$s||($s['mode']&0170000)!==0100000||$s['uid']!==$this->owner||$s['nlink']!==1||($s['mode']&0022)!==0)throw new RuntimeException('invalid_state');
        if($s['size']!==$artifact['size']||$s['size']>8388608)throw new RuntimeException('download_size');
        $in=@fopen($source,'rb');if(!$in)throw new RuntimeException('invalid_state');$out=null;
        try{$opened=fstat($in);if($opened['ino']!==$s['ino']||$opened['dev']!==$s['dev'])throw new RuntimeException('invalid_state');
            $out=@fopen($dest,'xb');if(!$out)throw new RuntimeException('invalid_state');chmod($dest,0600);
            if(stream_copy_to_stream($in,$out,$artifact['size']+1)!==$artifact['size']||!fflush($out))throw new RuntimeException('download_size');
        }finally{fclose($in);if(is_resource($out))fclose($out);}
    }
    public function install(string $jobId): array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$jobId))throw new RuntimeException('invalid_request');
        $this->directory(true);$this->cleanupStages($jobId);if($this->installed()['installed'])return $this->installed();
        if($this->artifact===null){$a=$this->availability();if(!$a['available'])throw new RuntimeException($a['code']);}
        $artifact=$this->primaryArtifact();$activation=$this->activationFile($artifact);
        $before = $this->marker($activation);
        $previous = $this->previous($artifact, $before);
        $stage=$this->root.'/.stage-'.$jobId;$metadata=$this->root.'/.active-'.$jobId;
        try {
            if(($artifact['source']??null)==='bundled-legacy')$this->copyLegacyBundle($artifact,$stage);
            elseif($this->fetcher!==null)($this->fetcher)($artifact,$stage,microtime(true)+115);else (new AsusDpiDownload(NfqwsPlatform::translate('/opt/etc/ssl/certs/ca-certificates.crt')))->fetch($artifact,$stage,microtime(true)+115);
            $s=@lstat($stage);if(!$s||($s['mode']&0170000)!==0100000||$s['uid']!==$this->owner||$s['nlink']!==1||$s['size']!==$artifact['size'])throw new RuntimeException('download_size');
            if(!hash_equals($artifact['sha256'],hash_file('sha256',$stage)))throw new RuntimeException('download_hash');
            $f=fopen($stage,'rb');$elf=fread($f,64);fclose($f);
            if(!NfqwsOpenWrtDpi::matchesElf($elf,$artifact))throw new RuntimeException('unsupported_binary');
            chmod($stage,0755);
            $r=$this->prober!==null?($this->prober)($jobId,[$stage,'--version'],'/',5):(new AsusDpiRuntime())->probe($jobId,[$stage,'--version'],'/',5);
            if(($r['exit']??-1)!==0||trim($r['stdout']??'')!==('dpi-detector '.ltrim(AsusDpiCatalog::load()['version'],'v')))throw new RuntimeException('unsupported_binary');
            $f=fopen($metadata,'xb');if(!$f)throw new RuntimeException('invalid_state');chmod($metadata,0600);
            $raw=json_encode(['version'=>AsusDpiCatalog::load()['version'],'sha256'=>$artifact['sha256']]);
            try{if(fwrite($f,$raw)!==strlen($raw)||!fflush($f))throw new RuntimeException('insufficient_space');}finally{fclose($f);}
            // Do not overwrite another operation's activation or delete a manual file.
            if ($activation !== $this->activationFile($artifact) || $before !== $this->marker($activation)) {
                throw new RuntimeException('invalid_state');
            }
            $target = $this->root.'/'.$artifact['sha256'];
            clearstatcache(true, $target);
            $created = @lstat($target) === false;
            if ($created) {
                if (!@rename($stage, $target)) throw new RuntimeException('invalid_state');
            } elseif (!$this->validBinary($artifact)) {
                throw new RuntimeException('invalid_state');
            }
            if (!@rename($metadata, $this->root.'/'.$activation)) {
                if ($created && $this->validBinary($artifact)) @unlink($target);
                throw new RuntimeException('invalid_state');
            }
            $installed = $this->installed();
            if (!$installed['installed'] || $this->binary() !== $target) throw new RuntimeException('invalid_state');
            if ($previous !== null && $previous['sha256'] !== $artifact['sha256'] && $this->validBinary($previous)) {
                if (!@unlink($this->root.'/'.$previous['sha256'])) $installed['cleanup_pending'] = true;
            }
            return $installed;
        } finally {if(is_file($stage)&&!is_link($stage))@unlink($stage);if(is_file($metadata)&&!is_link($metadata))@unlink($metadata);}
    }
}
