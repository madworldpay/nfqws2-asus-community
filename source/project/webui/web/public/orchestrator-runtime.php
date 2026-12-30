<?php
require_once __DIR__.'/platform.php';
require_once __DIR__.'/import-config.php';
require_once __DIR__.'/import-store.php';
require_once __DIR__.'/strategy-picker-feature.php';

/** Optional live profiles precede the saved custom strategies only for chosen names. */
final class AsusLiveOrchestrator
{
    private const PROTOCOLS=['tls'=>['tcp','443','tls_client_hello'],'http'=>['tcp','80','http_req'],'quic'=>['udp','443','quic_initial']];
    private const METHODS=['tls'=>['fake','multisplit','multidisorder','fakedsplit','fakeddisorder','hostfakesplit','pass'],
        'http'=>['fake','multisplit','multidisorder','hostfakesplit','http_hostcase','http_methodeol','http_domcase','pass'],
        'quic'=>['fake','pass']];
    private const REFERENCE_ID='000000000000000000000000';
    private const ACTIVE_SENTINEL="^nfqws2-orchestrator-inactive.invalid\n";
    private const STATE_LIMIT=524288;
    private const DEFAULT_DOMAINS=['youtube.com','googlevideo.com','youtubei.googleapis.com','ytimg.com','ggpht.com',
        'discord.com','discord.gg','discordapp.net','discordapp.com','instagram.com','cdninstagram.com'];
    private AsusImportStore $store;

    private static function runtimeDirectory(?string $profile=null):string
    {
        if(($profile??NfqwsPlatform::current())==='openwrt')return '/tmp/nfqws2-orchestrator';
        // An explicitly supplied platform compiles a portable plan. On the
        // router, select the persistent path that the dropped UID can reach.
        return $profile===null?self::entwareRuntimeDirectory('/opt'):'/opt/var/lib/nfqws2-orchestrator';
    }
    private static function entwareRuntimeDirectory(string $root):string
    {
        $var=$root.'/var';$legacy=$var.'/lib/nfqws2-orchestrator';
        $alternate=$var.'/nfqws2-orchestrator';$top=$root.'/nfqws2-orchestrator';
        clearstatcache(true);
        $parent=@stat($var);
        if(@lstat($top)!==false||!$parent||($parent['mode']&0001)===0)return $top;
        $parent=@stat($var.'/lib');
        if(@lstat($alternate)!==false||!$parent||($parent['mode']&0001)===0)return $alternate;
        return $legacy;
    }
    private static function configFile(?string $profile=null):string
    {return NfqwsPlatform::settings($profile)['config'].'/nfqws2.conf';}
    private static function luaFile(?string $profile=null):string
    {return NfqwsPlatform::settings($profile)['config'].'/lua/community-orchestrator.lua';}
    private static function factoryLua():string
    {return NfqwsPlatform::settings()['share'].(NfqwsPlatform::native()?'/defaults/lua/':'/factory/lua/').'community-orchestrator.lua';}
    private static function engineOwner(int $uid):bool
    {return in_array($uid,[0,NfqwsPlatform::engineUid()],true);}

    public static function available():bool
    {
        return nfqwsStrategyPickerAvailable()&&is_file(NfqwsPlatform::settings()['share'].'/orchestrator-pool.json')&&is_file(self::luaFile());
    }
    public function __construct()
    {
        if(!self::available())throw new RuntimeException('unsupported_runtime');
        $root=realpath(NfqwsPlatform::settings()['web_config']);
        if($root===false)throw new RuntimeException('invalid_state');
        $this->store=new AsusImportStore($root.'/orchestrator',0,NfqwsPlatform::reader());
    }
    private static function blank():array
    {
        return ['version'=>1,'enabled'=>false,'run'=>str_repeat('0',32),'domains'=>[],
                'choices'=>['tls'=>[],'http'=>[],'quic'=>[]],'was_running'=>false];
    }
    private static function domain(string $host):bool
    {
        if(strlen($host)<3||strlen($host)>253||!str_contains($host,'.')||!preg_match('/[a-z]/D',$host))return false;
        foreach(explode('.',$host)as $label)if(!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$label))return false;
        return true;
    }
    public static function selection(mixed $domains,mixed $choices):array
    {
        if(!is_array($domains)||!array_is_list($domains)||count($domains)>16||!is_array($choices)||array_keys($choices)!==['tls','http','quic'])throw new RuntimeException('invalid_request');
        $hosts=[];$total=0;
        foreach($domains as $host){if(!is_string($host)||!self::domain($host)||isset($hosts[$host]))throw new RuntimeException('invalid_domain');$hosts[$host]=true;}
        foreach($choices as $pool=>$ids){
            if(!is_array($ids)||!array_is_list($ids)||count($ids)>12||count($ids)!==count(array_unique($ids,SORT_REGULAR)))throw new RuntimeException('invalid_request');
            foreach($ids as $id)if(!is_string($id)||!preg_match('/^[a-f0-9]{24}$/D',$id))throw new RuntimeException('invalid_request');
            $total+=count($ids);
        }
        if(($total>0&&(!$domains||$total<2))||($total===0&&$domains))throw new RuntimeException('invalid_request');
        return ['domains'=>array_keys($hosts),'choices'=>$choices];
    }
    private function settings():array
    {
        $raw=$this->store->read('state.json',32768);
        if($raw===null)return self::blank();
        $value=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        if(!is_array($value)||array_keys($value)!==array_keys(self::blank())||$value['version']!==1||
           !is_bool($value['enabled'])||!is_bool($value['was_running'])||!is_string($value['run'])||!preg_match('/^[a-f0-9]{32}$/D',$value['run']))throw new RuntimeException('invalid_state');
        self::selection($value['domains'],$value['choices']);
        if($value['enabled']&&!$value['domains'])throw new RuntimeException('invalid_state');
        return $value;
    }
    private static function packageBytes(string $path,int $limit):string
    {
        $resolved=realpath($path);$named=@lstat($path);
        if(!$named||$named['uid']!==0||($named['mode']&0022)!==0||($named['mode']&0170000)!==0100000||$named['nlink']!==1||$resolved===false)
            throw new RuntimeException('source_changed');
        return NfqwsPlatform::reader()->bytes($resolved,$limit);
    }
    public static function catalogValue(string $raw,?string $profile=null):array
    {
        $value=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        $blobRoot=preg_quote(NfqwsPlatform::settings($profile)['share'].'/defaults/blobs/','~');
        if(!is_array($value)||($value['schema_version']??null)!==1||!is_int($value['build']??null)||
           !is_array($value['stock']??null)||array_keys($value['stock'])!==['zapret-antidpi.lua','zapret-auto.lua','zapret-lib.lua']||
           !is_array($value['pools']??null)||array_keys($value['pools'])!==['tls','http','quic'])throw new RuntimeException('catalog_invalid');
        foreach($value['stock']as $digest)if(!is_string($digest)||!preg_match('/^[a-f0-9]{64}$/D',$digest))throw new RuntimeException('catalog_invalid');
        foreach($value['pools']as $pool=>$rows){
            if(!is_array($rows)||!array_is_list($rows)||count($rows)<2||count($rows)>400)throw new RuntimeException('catalog_invalid');$seen=[];
            foreach($rows as $row){
                $id=$row['id']??null;
                if(!is_string($id)||!preg_match('/^[a-f0-9]{24}$/D',$id)||isset($seen[$id])||
                   !is_array($row['actions']??null)||!array_is_list($row['actions'])||count($row['actions'])<1||count($row['actions'])>4||
                   !is_array($row['blobs']??null)||count($row['blobs'])>8||!is_bool($row['pass']??null))throw new RuntimeException('catalog_invalid');
                foreach(['title','author','source_url']as $field)if(!is_string($row[$field]??null)||strlen($row[$field])>1000)throw new RuntimeException('catalog_invalid');
                foreach($row['actions']as $action){
                    if(!is_string($action)||strlen($action)>800||!preg_match('/^[A-Za-z0-9_.,:+<>=!\-]+$/D',$action)||
                       !in_array(explode(':',$action,2)[0],self::METHODS[$pool],true)||preg_match('/:(?:strategy|final|stier|dir|payload)(?:=|:|$)/D',$action))throw new RuntimeException('catalog_invalid');
                }
                foreach($row['blobs']as $alias=>$path){
                    if(!preg_match('/^orch_[a-f0-9]{20}$/D',$alias)||!is_string($path)||
                       !preg_match('~^(?:@'.$blobRoot.'[A-Za-z0-9_.-]+|0x(?:[a-f0-9]{2}){1,128})$~D',$path))throw new RuntimeException('catalog_invalid');
                }
                $seen[$id]=true;
            }
        }
        return $value;
    }
    public function catalog():array
    {
        return self::catalogValue(self::packageBytes(NfqwsPlatform::settings()['share'].'/orchestrator-pool.json',self::STATE_LIMIT));
    }
    private static function signature(array $actions):string
    {
        $normalized=[];
        foreach($actions as $action){
            $parts=explode(':',$action);$method=array_shift($parts);sort($parts,SORT_STRING);
            $normalized[]=implode(':',array_merge([$method],$parts));
        }
        return implode(' ',$normalized);
    }
    /** Use components proposed by the installed synthesis grammar where its
     * exact chain is already admitted in the signed live catalog. */
    private static function synthesisSeeds(array $catalog):array
    {
        require_once __DIR__.'/strategy-synthesis.php';
        $lookup=[];$seeds=[];
        foreach($catalog['pools'] as $pool=>$rows){
            $seeds[$pool]=[];$lookup[$pool]=[];
            foreach($rows as $row)if(!$row['pass'])$lookup[$pool][self::signature($row['actions'])]=$row['id'];
        }
        foreach(NfqwsStrategySynthesis::queue(['max_repeats'=>4],[],[],null,'all',18) as $recipe){
            $compiled=NfqwsStrategySynthesis::compile($recipe);
            $programs=explode(' --new ',$compiled['NFQWS_ARGS']);$programs[]=$compiled['NFQWS_ARGS_QUIC'];
            foreach($programs as $program){
                if(!preg_match('/--filter-l7=(tls|http|quic)\b/',$program,$match))continue;
                $pool=$match[1];preg_match_all('/--lua-desync=([^\s]+)/',$program,$actions);
                $id=$lookup[$pool][self::signature($actions[1])]??null;
                if($id!==null&&!in_array($id,$seeds[$pool],true))$seeds[$pool][]=$id;
            }
        }
        return $seeds;
    }
    private static function diverseChoices(array $rows,array $seeds,string $pool):array
    {
        $families=[[],[]];$pass=null;
        $cost=static function(array $row):int{
            $total=0;
            foreach($row['actions'] as $action)$total+=preg_match('/:repeats=(\d+)(?:$|:)/',$action,$m)?(int)$m[1]:1;
            return $total;
        };
        usort($rows,static fn(array $a,array $b):int=>$cost($a)<=>$cost($b)?:count($a['actions'])<=>count($b['actions']));
        foreach($rows as $row){
            if($row['pass']){$pass??=$row['id'];continue;}
            $family=implode('+',array_map(static fn(string $action):string=>explode(':',$action,2)[0],$row['actions']));
            if($pool==='quic'&&preg_match('/(?:^|:)blob=([^:\s]+)/',implode(' ',$row['actions']),$blob))$family.=':'.$blob[1];
            // Prefer chains with few repeated actions by default on routers of
            // different capacities. Costlier chains remain available as needed.
            $families[$cost($row)>8?1:0][$family][]=$row['id'];
        }
        $limit=$pass===null?12:11;$selected=array_slice(array_values(array_unique($seeds)),0,$limit);
        foreach($families as $tier){
            for($round=0;count($selected)<$limit;$round++){
                $found=false;
                foreach($tier as $ids){
                    if(!isset($ids[$round]))continue;$found=true;
                    if(!in_array($ids[$round],$selected,true))$selected[]=$ids[$round];
                    if(count($selected)===$limit)break;
                }
                if(!$found)break;
            }
        }
        if($pass!==null)$selected[]=$pass;
        return $selected;
    }
    public static function automaticSelection(array $catalog,array $current):array
    {
        $seeds=self::synthesisSeeds($catalog);$choices=[];
        foreach(self::PROTOCOLS as $pool=>[$transport,$port]){
            $choices[$pool]=self::covered($current[strtoupper($transport).'_PORTS']??'',(int)$port)
                ?self::diverseChoices($catalog['pools'][$pool],$seeds[$pool],$pool):[];
        }
        $domains=array_sum(array_map('count',$choices))>=2?self::DEFAULT_DOMAINS:[];
        return ['domains'=>$domains,'choices'=>$choices];
    }
    public function defaults(array $catalog):array
    {
        $current=AsusImportConfig::parse(self::packageBytes(self::configFile(),262144));
        return self::automaticSelection($catalog,$current);
    }
    public function reference():array
    {
        require_once __DIR__.'/import-transaction.php';
        $raw=self::packageBytes(self::configFile(),262144);
        return ['name'=>(new AsusImportTransaction())->strategyTitle()??'Текущая стратегия',
                'sha256'=>hash('sha256',$raw)];
    }
    private function savedReference(array $settings):?array
    {
        if(!$settings['enabled'])return null;
        $raw=$this->store->read($settings['run'].'.draft',4096);
        if($raw===null)return null; // State created by earlier builds.
        $value=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        if(!is_array($value)||array_keys($value)!==['name','sha256']||!is_string($value['name'])||
           strlen($value['name'])>1024||!is_string($value['sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$value['sha256']))
            throw new RuntimeException('invalid_state');
        return $value;
    }
    private static function hostFile(string $run,string $pool,string $kind='fallback',?string $profile=null):string
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$run)||!isset(self::PROTOCOLS[$pool])||!in_array($kind,['fallback','active'],true))throw new RuntimeException('invalid_state');
        return self::runtimeDirectory($profile).'/'.$kind.'-'.$run.'-'.$pool.'.list';
    }
    private static function fallbackDirectory():void
    {
        $directory=self::runtimeDirectory();clearstatcache(true,$directory);
        if(@lstat($directory)===false){
            $parent=realpath(dirname($directory));
            if($parent===false||!NfqwsPlatform::reader()->directory($parent)||!@mkdir($directory,0700))
                throw new RuntimeException('storage_unavailable');
        }
        clearstatcache(true,$directory);$d=@lstat($directory);
        if(!$d||($d['mode']&0170000)!==0040000||($d['mode']&0022)!==0||!self::engineOwner($d['uid']))throw new RuntimeException('invalid_state');
        if(($d['mode']&0777)!==0700&&!@chmod($directory,0700))throw new RuntimeException('storage_unavailable');
    }
    /** Read only an existing bounded file from a verified runtime directory. */
    private static function runtimeFile(string $directory,string $name,int $limit):?string
    {
        $path=$directory.'/'.$name;clearstatcache(true);
        $d=@lstat($directory);$before=@lstat($path);
        if(!$d||($d['mode']&0170000)!==0040000||!self::engineOwner($d['uid'])||($d['mode']&0022)!==0||
           !$before||($before['mode']&0170000)!==0100000||!self::engineOwner($before['uid'])||
           ($before['mode']&0022)!==0||$before['nlink']!==1||$before['size']>$limit)return null;
        $f=@fopen($path,'rb');if(!$f)return null;
        try{
            $opened=fstat($f);if(!$opened||$opened['ino']!==$before['ino']||$opened['dev']!==$before['dev'])return null;
            $raw=stream_get_contents($f,$limit+1);$after=fstat($f);clearstatcache(true,$path);$named=@lstat($path);
            if(!is_string($raw)||strlen($raw)!==$before['size']||!$after||!$named)return null;
            foreach(['dev','ino','size','uid','mode','nlink','mtime','ctime']as $key)if($after[$key]!==$before[$key]||$named[$key]!==$before[$key])return null;
            return $raw;
        }finally{fclose($f);}
    }
    private static function createRuntimeFile(string $path,string $content):void
    {
        $handle=@fopen($path,'xb');if(!$handle)throw new RuntimeException('storage_unavailable');
        try{$ok=fwrite($handle,$content)===strlen($content)&&fflush($handle);}
        finally{fclose($handle);}
        if(!$ok||!@chmod($path,0644)){@unlink($path);throw new RuntimeException('storage_unavailable');}
    }
    private static function fallbackFiles(array $settings):void
    {
        self::fallbackDirectory();
        $directory=self::runtimeDirectory();$legacy=self::runtimeDirectory('asus-entware');
        // A previous Entware layout may be private to root. Keep its learned
        // history for rollback and copy only the known files into the new path.
        $migrate=!NfqwsPlatform::native()&&$directory!==$legacy;
        if($migrate&&@lstat($directory.'/community-orchestrator.tsv')===false){
            $raw=self::runtimeFile($legacy,'community-orchestrator.tsv',self::STATE_LIMIT);
            if($raw!==null)self::createRuntimeFile($directory.'/community-orchestrator.tsv',$raw);
        }
        foreach(self::PROTOCOLS as $pool=>$_){
            if(!$settings['choices'][$pool])continue;
            foreach(['fallback','active'] as $kind){
                $path=self::hostFile($settings['run'],$pool,$kind);clearstatcache(true,$path);
                $f=@lstat($path);
                if($f===false){
                    $raw=$migrate?self::runtimeFile($legacy,basename($path),65536):null;
                    self::createRuntimeFile($path,$raw??($kind==='active'?self::ACTIVE_SENTINEL:''));
                    clearstatcache(true,$path);$f=@lstat($path);
                }
                if(!$f||($f['mode']&0170000)!==0100000||!self::engineOwner($f['uid'])||($f['mode']&0022)!==0||$f['nlink']!==1||$f['size']>65536)
                    throw new RuntimeException('invalid_state');
            }
        }
    }
    private function retireRun(array $settings):void
    {
        if(!$settings['enabled'])return;
        $this->store->remove($settings['run'].'.draft');
        if(@lstat(self::runtimeDirectory())===false)return;
        self::fallbackDirectory();
        foreach(self::PROTOCOLS as $pool=>$_){
            foreach(['fallback','active'] as $kind)foreach(['','.tmp'] as $suffix){
                $path=self::hostFile($settings['run'],$pool,$kind).$suffix;clearstatcache(true,$path);$f=@lstat($path);
                if($f&&($f['mode']&0170000)===0100000&&self::engineOwner($f['uid'])&&$f['nlink']===1)@unlink($path);
            }
        }
    }
    private static function covered(string $ports,int $port):bool
    {
        foreach(explode(',',$ports)as $token)if(preg_match('/^(\d+)(?:[:-](\d+))?$/D',$token,$m)&&$port>=(int)$m[1]&&$port<=(int)($m[2]??$m[1]))return true;
        return false;
    }
    /** Pure compiler: only package data and bounded explicit target names. */
    public static function compile(array $settings,array $catalog,array $current,?string $profile=null):array
    {
        if(!$settings['enabled'])return ['base'=>'','profiles'=>'','reference'=>''];
        self::selection($settings['domains'],$settings['choices']);$base=$current['NFQWS_BASE_ARGS']??'';
        if(preg_match('/(?:^|\s)--(?:writable(?:=|\s|$)|ctrack-disable=1\b)/D',$base))throw new RuntimeException('incompatible_config');
        $luaRoot=preg_quote(NfqwsPlatform::settings($profile)['config'].'/lua/','~');
        foreach(array_keys($catalog['stock'])as $name)if(!preg_match('~(?:^|\s)--lua-init=@'.$luaRoot.preg_quote($name,'~').'(?:\s|$)~D',$base))throw new RuntimeException('incompatible_lua');
        $definitions=[];$profiles=[];$reference=[];$scope=implode(',',$settings['domains']);
        foreach(self::PROTOCOLS as $pool=>[$transport,$port,$payload]){
            $ids=$settings['choices'][$pool];if(!$ids)continue;
            if(!self::covered($current[strtoupper($transport).'_PORTS']??'',(int)$port))throw new RuntimeException('port_not_intercepted');
            $rows=array_column($catalog['pools'][$pool],null,'id');$actions=[];
            foreach($ids as $id){
                if(!isset($rows[$id]))throw new RuntimeException('source_changed');$row=$rows[$id];
                foreach($row['blobs']as $alias=>$path){if(isset($definitions[$alias])&&$definitions[$alias]!==$path)throw new RuntimeException('catalog_invalid');$definitions[$alias]=$path;}
                foreach($row['actions']as $action)$actions[]='--lua-desync='.$action.':strategy='.$id;
            }
            $profiles[]=implode(' ',array_merge(['--filter-'.$transport.'='.$port,'--filter-l7='.$pool,
                '--hostlist='.self::hostFile($settings['run'],$pool,'active',$profile),'--hostlist-exclude='.self::hostFile($settings['run'],$pool,'fallback',$profile),'--in-range=a','--out-range=a','--payload=all',
                '--lua-desync=community_orchestrator:pool='.$pool.':scope='.$scope.':run='.$settings['run'],'--in-range=x','--out-range=a','--payload='.$payload],$actions,['--new']));
            $reference[]=implode(' ',['--filter-'.$transport.'='.$port,'--filter-l7='.$pool,
                '--hostlist-domains='.$scope,'--in-range=a','--out-range=a','--payload=all','--lua-desync=community_orchestrator_reference']);
        }
        $args=['--writable='.self::runtimeDirectory($profile),'--lua-init=@'.self::luaFile($profile),'--lua-init=community_orchestrator_begin([['.$settings['run'].']],[['.$scope.']])'];
        foreach($definitions as $alias=>$source)$args[]='--blob='.$alias.':'.$source;
        return ['base'=>implode(' ',$args),'profiles'=>implode(' ',$profiles),'reference'=>implode(' --new ',$reference),'definitions'=>$definitions];
    }
    public function plan(string $path):array
    {
        $settings=$this->settings();if(!$settings['enabled'])return ['base'=>'','profiles'=>'','reference'=>''];
        $catalog=$this->catalog();
        if(NfqwsPlatform::current()==='asus-entware'&&$path==='/tmp/nfqws2-asus/runtime.conf'){
            // Some ASUS /tmp mounts are intentionally non-sticky. Pin the
            // root-owned, private service directory itself and verify it again
            // after reading, as well as the runtime file's identity.
            $directory=dirname($path);$d=@lstat($directory);$f=@lstat($path);
            if(!$d||($d['mode']&0170777)!==0040700||$d['uid']!==0||!$f||($f['mode']&0170777)!==0100600||$f['uid']!==0)throw new RuntimeException('source_changed');
            $raw=(new AsusShareRead(0,$directory,$directory))->bytes($path,262144);
        }
        elseif($path===self::configFile())$raw=self::packageBytes($path,262144);
        else throw new RuntimeException('invalid_config_path');
        $reference=$this->savedReference($settings);
        if($reference!==null&&!hash_equals($reference['sha256'],hash('sha256',$raw)))throw new RuntimeException('source_changed');
        $current=AsusImportConfig::parse($raw);
        $result=self::compile($settings,$catalog,$current);
        foreach($catalog['stock']as $name=>$digest)if(hash('sha256',self::packageBytes(NfqwsPlatform::settings()['config'].'/lua/'.$name,262144))!==$digest)throw new RuntimeException('incompatible_lua');
        if(!hash_equals(hash('sha256',self::packageBytes(self::luaFile(),262144)),hash('sha256',self::packageBytes(self::factoryLua(),262144))))throw new RuntimeException('incompatible_lua');
        foreach($result['definitions']as $alias=>$source){
            $raw=$source[0]==='@'?self::packageBytes(substr($source,1),65536):hex2bin(substr($source,2));
            if(!is_string($raw)||!hash_equals(substr($alias,5),substr(hash('sha256',$raw),0,20)))throw new RuntimeException('source_changed');
        }
        self::fallbackFiles($settings);
        unset($result['definitions']);return $result;
    }
    private static function effective(string $run):bool
    {
        if(NfqwsPlatform::native()){
            $process=NfqwsPlatform::run(['/usr/lib/nfqws2/control.sh','process-pid'],5);
            $pid=$process['status']===0?($process['output'][0]??''):'';
        }else{
            $file=NfqwsPlatform::current()==='keenetic-entware'?'/opt/var/run/nfqws2.pid':'/tmp/nfqws2-asus/pid';
            $pid=trim((string)@file_get_contents($file,false,null,0,32));
        }
        if(!preg_match('/^[1-9][0-9]{0,9}$/D',$pid))return false;
        $raw=@file_get_contents('/proc/'.$pid.'/cmdline',false,null,0,131072);
        return is_string($raw)&&preg_match('/(?:^|\x00)--lua-desync=community_orchestrator:pool=(?:tls|http|quic)(?::scope=[a-z0-9.,-]+)?:run='.preg_quote($run,'/').'\x00/D',$raw)===1;
    }
    private static function inScope(string $host,array $domains):bool
    {
        foreach($domains as $domain)if($host===$domain||str_ends_with($host,'.'.$domain))return true;
        return false;
    }
    private static function decimal(string $value):bool
    {
        return preg_match('/^[0-9]{1,19}$/D',$value)===1;
    }
    /** Parse only bounded counters and selected hostnames from the daemon file. */
    public static function observations(string $raw,array $settings):array
    {
        if(strlen($raw)>self::STATE_LIMIT||!str_starts_with($raw,"NFQWS2-ORCH-1\n"))return ['hosts'=>[],'events'=>[],'fallbacks'=>[]];
        $hosts=[];$events=[];$fallbacks=[];$active=[];
        $video=null;
        foreach(explode("\n",$raw)as $line){
            $f=explode("\t",$line);$kind=$f[0];$pool=$f[1]??'';$host=$f[2]??'';
            if($kind==='V2'&&count($f)===4&&$video===null&&isset($settings['run'])&&
               $f[1]===$settings['run']&&preg_match('/^[a-f0-9]{32}$/D',$f[1])&&self::decimal($f[2])&&self::decimal($f[3])){
                $video=['session'=>substr(hash('sha256',$f[1].':'.$f[2]),0,16),'cursor'=>(int)$f[3],'now'=>time(),'rows'=>[]];
                continue;
            }
            if($kind==='F'){
                if(count($f)===6&&$f[1]===($settings['run']??null)&&isset(self::PROTOCOLS[$f[2]])&&
                   self::domain($f[3])&&self::inScope($f[3],$settings['domains'])&&
                   in_array($f[4],['host','scope'],true)&&($f[4]!=='scope'||in_array($f[3],$settings['domains'],true))&&
                   self::decimal($f[5])&&count($fallbacks)<128)
                    $fallbacks[]=['pool'=>$f[2],'host'=>$f[3],'kind'=>$f[4],'until'=>(int)$f[5]];
                continue;
            }
            if($kind==='A'){
                if(count($f)===4&&$f[3]===($settings['run']??null)&&isset(self::PROTOCOLS[$pool])&&
                   self::domain($host)&&self::inScope($host,$settings['domains'])&&$settings['choices'][$pool]&&count($active)<128)
                    $active[$pool.'|'.$host]=true;
                continue;
            }
            if($kind==='E'){$pool=$f[2]??'';$host=$f[3]??'';}
            if(!isset(self::PROTOCOLS[$pool])||!self::domain($host)||!self::inScope($host,$settings['domains']))continue;
            $key=$pool.'|'.$host;$ids=$settings['choices'][$pool];if(!$ids)continue;$ids[]=self::REFERENCE_ID;
            if($kind==='M'&&$video!==null&&count($f)===8&&count($video['rows'])<96&&
               in_array($pool,['tls','quic'],true)&&str_ends_with($host,'.googlevideo.com')&&
               !in_array($host,['manifest.googlevideo.com','redirector.googlevideo.com'],true)&&
               self::decimal($f[3])&&(int)$f[3]>0&&(int)$f[3]<=$video['cursor']&&self::decimal($f[4])&&
               preg_match('/^[1-9][0-9]{0,9}(?:\.[0-9]{1,3}|:[a-f0-9]{1,4})$/D',$f[5])&&
               self::decimal($f[6])&&(int)$f[6]>0&&(int)$f[6]<=(int)$f[3]&&
               in_array($f[7],['start','sampled','complete','udp_reply','conntrack_delivery','media_gap','media_resumed',
                    'media_reset','media_retry','media_no_reply','rst','retrans','tls_alert','silent','udp_silent','partial','short','throttled','strategy_error'],true)){
                $video['rows'][]=['seq'=>(int)$f[3],'at'=>(int)$f[4],'device'=>$f[5],'stream'=>(int)$f[6],'reason'=>$f[7]];
            }elseif($kind==='H'&&count($f)===8&&in_array($f[3],$ids,true)&&in_array($f[4],['0','1'],true)&&self::decimal($f[5])&&self::decimal($f[6])&&self::decimal($f[7])){
                if(count($hosts)>=128)continue;
                $hosts[$key]=['pool'=>$pool,'host'=>$host,'strategy'=>$f[3],'locked'=>$f[4]==='1','seen'=>(int)$f[7],'stats'=>[]];
            }elseif($kind==='D'&&count($f)===9&&isset($hosts[$key])&&isset($settings['run'])&&$f[3]===$settings['run']&&
                    !isset($hosts[$key]['coverage'])&&preg_match('/^[a-f0-9]{32}$/D',$f[3])){
                foreach(array_slice($f,4) as $n)if(!self::decimal($n)||strlen($n)>7||(int)$n>1000000)continue 2;
                [$samples,$unseen,$alerts,$full,$pending]=array_map('intval',array_slice($f,4));
                if($unseen+$alerts>$samples||($pool!=='tls'&&$alerts)||$pending>512)continue;
                $hosts[$key]['coverage']=compact('samples','unseen','alerts','full','pending');
            }elseif($kind==='S'&&count($f)===10&&isset($hosts[$key])&&in_array($f[3],$ids,true)){
                if(count(array_filter(array_slice($f,4),static fn(string $v):bool=>self::decimal($v)))!==6)continue;
                $hosts[$key]['stats'][]=['id'=>$f[3],'ok'=>(int)$f[4],'fail'=>(int)$f[5],'partial'=>(int)$f[6],'at'=>(int)$f[7],'ms'=>(int)$f[8],'bytes'=>(int)$f[9]];
            }elseif($kind==='E'&&count($f)===9&&self::decimal($f[1])&&in_array($f[4],$ids,true)&&in_array($f[5],['ok','fail','partial'],true)&&
                    in_array($f[6],['reply','sampled','complete','udp_reply','conntrack_delivery','media_gap','media_resumed','media_reset','media_retry','media_no_reply','rst','retrans','redirect','tls_alert','silent','udp_silent','throttled','partial','short','strategy_error'],true)&&self::decimal($f[7])&&self::decimal($f[8])&&count($events)<96){
                $events[]=['at'=>(int)$f[1],'pool'=>$pool,'host'=>$host,'id'=>$f[4],'result'=>$f[5],'reason'=>$f[6],'ms'=>(int)$f[7],'bytes'=>(int)$f[8]];
            }
        }
        foreach($hosts as $key=>&$host)$host['trial_active']=isset($active[$key]);
        unset($host);
        $result=['hosts'=>array_values($hosts),'events'=>$events,'fallbacks'=>$fallbacks];
        if($video!==null)$result['video']=$video;
        return $result;
    }
    private function readObservations(array $settings):array
    {
        $directory=self::runtimeDirectory();$legacy=self::runtimeDirectory('asus-entware');
        $raw=self::runtimeFile($directory,'community-orchestrator.tsv',self::STATE_LIMIT);
        if($raw===null&&!NfqwsPlatform::native()&&$directory!==$legacy)$raw=self::runtimeFile($legacy,'community-orchestrator.tsv',self::STATE_LIMIT);
        return $raw===null?['hosts'=>[],'events'=>[],'fallbacks'=>[]]:self::observations($raw,$settings);
    }
    public function enabled():bool{return $this->settings()['enabled'];}
    public function status():array
    {
        $s=$this->settings();
        return $this->describe($s,NfqwsPlatform::serviceStatus()['service']);
    }
    private function describe(array $s,bool $service):array
    {
        $result=['settings'=>$s,'running'=>self::effective($s['run']),'service'=>$service,
            'reference'=>$this->savedReference($s)??$this->reference()];
        // A telemetry failure must not undo an otherwise successful service
        // change, especially the return to the saved strategy.
        try{$observations=$this->readObservations($s);}
        catch(Throwable $e){$observations=['hosts'=>[],'events'=>[],'fallbacks'=>[],'observation_error'=>true];}
        return $result+$observations;
    }
    private static function serviceRunning():bool
    {
        // A slow firewall reconcile can make the status query temporarily
        // inconclusive. Only a confirmed stopped state counts as stopped.
        $state=NfqwsPlatform::serviceStatus();
        if($state['status']!==0){
            usleep(250000);
            $state=NfqwsPlatform::serviceStatus();
        }
        if($state['status']!==0)throw new RuntimeException('service_failed');
        return $state['service'];
    }
    private static function service(string $action):void
    {
        $command=NfqwsPlatform::serviceCommand($action);
        // The legacy ASUS scheduler can hold the core lease briefly. The
        // existing service lock wait keeps the restart within our deadline.
        if(NfqwsPlatform::current()==='asus-entware'){
            $command=array_merge([NfqwsPlatform::busybox(),'env','NFQWS_CORE_LOCK_WAIT=1'],$command);
        }
        $result=NfqwsPlatform::run($command,90);
        if($result['status']!==0)throw new RuntimeException('service_failed');
    }
    /** A settings-only transaction, using the existing panel and package leases. */
    public function change(bool $enable,array $selection=[]):array
    {
        require_once __DIR__.'/update-guard.php';require_once __DIR__.'/import-transaction.php';
        $lease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
        try{$transaction=new AsusImportTransaction();return $transaction->writer(function()use($enable,$selection,$transaction){
            $transaction->recover();
            if(is_file(__DIR__.'/strategy-picker-core.php')&&is_file(NfqwsPlatform::settings()['web_config'].'/strategy-picker/state.json')){
                $paths=is_file(__DIR__.'/device-profiles-paths.php')?__DIR__.'/device-profiles-paths.php':dirname(__DIR__,3).'/experimental/device-profiles/device-profiles-paths.php';
                require_once $paths;
                require_once __DIR__.'/strategy-picker-core.php';
                $picker=(new NfqwsStrategyPickerState(NfqwsPlatform::settings()['web_config'].'/strategy-picker'))->read();
                if(in_array($picker['state']??null,['preparing','running','restoring','applying','recovery_required'],true))throw new RuntimeException('busy');
            }
            return $this->store->locked(function()use($enable,$selection){
                $old=$this->settings();$running=self::serviceRunning();
                if(!$enable&&!$old['enabled'])return $this->describe($old,$running);
                $next=$old;$next['enabled']=$enable;$next['run']=bin2hex(random_bytes(16));$reference=null;
                if($enable){
                    $reference=$this->reference();
                    if(isset($selection['reference'])&&(!is_string($selection['reference'])||!hash_equals($reference['sha256'],$selection['reference'])))throw new RuntimeException('source_changed');
                    $selection=self::selection($selection['domains']??null,$selection['choices']??null);if(!$selection['domains'])throw new RuntimeException('invalid_request');
                    $next['domains']=$selection['domains'];$next['choices']=$selection['choices'];$next['was_running']=$old['enabled']?$old['was_running']:$running;
                    $catalog=$this->catalog();self::compile($next,$catalog,AsusImportConfig::parse(self::packageBytes(self::configFile(),262144)));
                }
                $encoded=json_encode($next,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$previous=$this->store->read('state.json',32768);
                $attempted=false;
                try{
                    if($reference!==null)$this->store->write($next['run'].'.draft',json_encode($reference,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),4096);
                    $this->store->write('state.json',$encoded,32768);
                    if($enable)$this->plan(self::configFile());
                    $wanted=$enable||($old['was_running']&&$running);$attempted=true;
                    self::service($wanted?($running?'restart':'start'):'stop');
                    $actual=self::serviceRunning();
                    if($actual!==$wanted||self::effective($next['run'])!==$enable||(!$enable&&self::effective($old['run'])))throw new RuntimeException('service_failed');
                    $result=$this->describe($next,$actual);
                }catch(Throwable $e){
                    if($previous===null)$this->store->remove('state.json');else $this->store->write('state.json',$previous,32768);
                    if(!$attempted){try{$this->retireRun($next);}catch(Throwable $ignored){}throw $e;}
                    try{self::service($running?'restart':'stop');$restored=self::serviceRunning();}catch(Throwable $restore){throw new RuntimeException('restore_required');}
                    if($restored!==$running||($old['enabled']&&$running&&!self::effective($old['run'])))throw new RuntimeException('restore_required');
                    try{$this->retireRun($next);}catch(Throwable $ignored){}
                    throw $e;
                }
                try{$this->retireRun($old);}catch(Throwable $ignored){$result['cleanup_pending']=true;}
                return $result;
            });
        });}finally{flock($lease,LOCK_UN);fclose($lease);}
    }
}

