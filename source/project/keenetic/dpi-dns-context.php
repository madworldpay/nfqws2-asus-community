<?php
/** Read the effective KeeneticOS resolver and its managed local upstreams. */
final class NfqwsKeeneticDpiDnsContext
{
    private const PREFIX='/tmp/ndnproxy';
    private string $stage='keenetic_primary';

    private function __construct(private AsusDpiDnsFiles $files,private array $deps){}

    public static function observe(array $deps=[]): array
    {
        $collector=new self($deps['files']??new AsusDpiDnsFiles(),$deps);
        try{return ['context'=>$collector->snapshot(),'failure'=>null];}
        catch(Throwable $e){
            return ['context'=>['schema_version'=>1,'state'=>'unknown','sha256'=>null],
                'failure'=>['stage'=>$collector->stage,'source'=>'keenetic-dpi-dns-context.php',
                    'line'=>$e->getFile()===__FILE__?$e->getLine():0]];
        }
    }

    private static function clean(string $raw): string
    {
        return implode("\n",array_values(array_filter(array_map('trim',explode("\n",$raw)),
            static fn($line)=>$line!==''&&!str_starts_with($line,'#'))));
    }

    private function actor(int $pid,string $exe): array
    {
        if(isset($this->deps['actor']))return ($this->deps['actor'])($pid,$exe);
        $identity=AsusDpiRuntime::identity($pid);
        if($identity===null||$identity['exe']!==(realpath($exe)?:$exe))throw new RuntimeException('dns_context_unknown');
        $raw=@file_get_contents('/proc/'.$pid.'/cmdline',false,null,0,8193);
        if(!is_string($raw)||strlen($raw)>8192||$raw===''||!str_ends_with($raw,"\0"))throw new RuntimeException('dns_context_unknown');
        $args=explode("\0",substr($raw,0,-1));
        if(count($args)>64||basename($args[0])!==basename($exe)||AsusDpiRuntime::identity($pid)!==$identity)
            throw new RuntimeException('dns_context_unknown');
        return ['identity'=>$identity,'argv'=>$args];
    }

    private function primary(int $pid): array
    {
        $actor=$this->actor($pid,'/usr/sbin/ndnproxy');
        $argv=$actor['argv'];
        $paths=['-c'=>'main.conf','-p'=>'main.pid','-f'=>'hostmap.conf','-s'=>'safe.conf','-k'=>'kw.conf'];
        $observed=[];
        for($i=1;$i<count($argv);$i+=2){
            $flag=$argv[$i];$path=$argv[$i+1]??null;
            if(!isset($paths[$flag])||isset($observed[$flag])||!is_string($path)||
                !in_array($path,[self::PREFIX.$paths[$flag],'/var/ndnproxy'.$paths[$flag]],true))
                throw new RuntimeException('dns_context_unknown');
            $observed[$flag]=self::PREFIX.$paths[$flag];
        }
        if(!isset($observed['-c'],$observed['-p']))throw new RuntimeException('dns_context_unknown');
        $owns=$this->deps['primary_ports']??static fn(int $pid):bool=>AsusSmartDnsCandidate::ownsPorts($pid,53,true);
        if($owns($pid)!==true)throw new RuntimeException('dns_context_unknown');
        $actor['files']=$observed;
        return $actor;
    }

    /** Collect the local DNS endpoints configured in the actual native proxy. */
    private static function localPorts(string $raw): array
    {
        $ports=[];$servers=0;
        foreach(explode("\n",$raw) as $line){
            $line=trim($line);
            if(!preg_match('/^dns_server\s*=/D',$line))continue;
            if(!preg_match('/^dns_server\s*=\s*(\S+)(?:\s|$)/D',$line,$m))throw new RuntimeException('dns_context_unknown');
            $servers++;
            $endpoint=$m[1];$address=$endpoint;$port=53;
            if(preg_match('/^(\d+\.\d+\.\d+\.\d+):([0-9]{1,5})$/D',$endpoint,$parts)){
                $address=$parts[1];$port=(int)$parts[2];
            }elseif(preg_match('/^\[([0-9a-fA-F:]+)\]:([0-9]{1,5})$/D',$endpoint,$parts)){
                $address=$parts[1];$port=(int)$parts[2];
            }
            if(@inet_pton($address)===false||$port<1||$port>65535)throw new RuntimeException('dns_context_unknown');
            if(str_starts_with($address,'127.')){
                if($address!=='127.0.0.1'||$port===53)throw new RuntimeException('dns_context_unknown');
                $ports[$port]=true;
            }elseif($address==='::1'||$address==='0.0.0.0'||$address==='::')throw new RuntimeException('dns_context_unknown');
        }
        if($servers===0||$servers>128||count($ports)>32)throw new RuntimeException('dns_context_unknown');
        $out=array_keys($ports);sort($out,SORT_NUMERIC);return $out;
    }

    private static function system(string $raw): string
    {
        $clean=self::clean($raw);$found=false;
        foreach(explode("\n",$clean) as $line){
            if(!preg_match('/^nameserver(?:\s|$)/',$line))continue;
            if(!preg_match('/^nameserver\s+(\S+)(?:\s+#.*)?$/D',$line,$m))
                throw new RuntimeException('dns_context_unknown');
            $address=$m[1];$found=true;
            if(@inet_pton($address)===false||$address==='::1'||$address==='0.0.0.0'||$address==='::'||
                (str_starts_with($address,'127.')&&$address!=='127.0.0.1'))throw new RuntimeException('dns_context_unknown');
        }
        if(!$found)throw new RuntimeException('dns_context_unknown');
        return $clean;
    }

    private function proxyPort(array &$actor,string $name): int
    {
        $args=$actor['argv'];
        if($name==='stubby'){
            $at=array_search('-C',$args,true);
            $path=$at===false?null:($args[$at+1]??null);
            if(!is_string($path)||!preg_match('~^/(?:tmp|var)/run/dotproxy-[0-9]+-[0-9]+\.yml$~D',$path))
                throw new RuntimeException('dns_context_unknown');
            $raw=$this->files->read($path);
            if(preg_match_all('/^\s*-\s+127\.0\.0\.1@([0-9]{1,5})\s*$/m',$raw,$matches)!==1)
                throw new RuntimeException('dns_context_unknown');
            $actor['config']=hash('sha256',$raw);
            $port=$matches[1][0];
        }else{
            $at=array_search('-p',$args,true);$addressAt=array_search('-a',$args,true);
            $port=$at===false?null:($args[$at+1]??null);
            if($addressAt===false||($args[$addressAt+1]??null)!=='127.0.0.1')
                throw new RuntimeException('dns_context_unknown');
        }
        if(!is_string($port)||!preg_match('/^[0-9]{1,5}$/D',$port)||(int)$port<1||(int)$port>65535)
            throw new RuntimeException('dns_context_unknown');
        return (int)$port;
    }

    private function proxyProcesses(): array
    {
        if(isset($this->deps['proxy_processes']))return ($this->deps['proxy_processes'])();
        $processes=[];$entries=glob('/proc/[0-9]*/comm')?:[];
        if(count($entries)>4096)throw new RuntimeException('dns_context_unknown');
        foreach($entries as $entry){
            $name=trim((string)@file_get_contents($entry,false,null,0,128));
            if(in_array($name,['https_dns_proxy','stubby'],true))
                $processes[(int)basename(dirname($entry))]=$name;
        }
        return $processes;
    }

    private function encryptedProxies(array $ports): array
    {
        if(!$ports)return [];
        $actors=[];
        $owns=$this->deps['proxy_ports']??static fn(int $pid,int $port):bool=>AsusSmartDnsCandidate::ownsPorts($pid,$port,true);
        foreach($this->proxyProcesses() as $pid=>$name){
            $exe='/usr/sbin/'.$name;$actor=$this->actor($pid,$exe);
            $port=$this->proxyPort($actor,$name);
            if(!in_array($port,$ports,true))continue;
            if(isset($actors[$port])||!$owns($pid,$port)||
                $this->actor($pid,$exe)['identity']!==$actor['identity'])
                throw new RuntimeException('dns_context_unknown');
            $actors[$port]=$actor;
        }
        ksort($actors,SORT_NUMERIC);
        if(array_keys($actors)!==$ports)throw new RuntimeException('dns_context_unknown');
        return $actors;
    }

    private function companion(): ?array
    {
        if(isset($this->deps['companion']))return ($this->deps['companion'])();
        $store=new AsusSmartDnsStore();
        $profile=$store->keeneticProfile();
        if($profile===null)return null;
        $binding=NfqwsKeeneticSmartDns::linkBinding($store);
        if($binding===null||$binding['hash']!==AsusSmartDnsProfile::hash($profile))throw new RuntimeException('dns_context_unknown');
        $artifact=(new AsusSmartDnsInstaller())->artifact();
        return ['port'=>(int)$binding['port'],'profile'=>$binding['hash'],'engine'=>$artifact['sha256'],
            'key'=>$binding['key']];
    }

    private function snapshot(): array
    {
        $pid=trim($this->files->read(self::PREFIX.'main.pid'));
        if(!preg_match('/^[1-9][0-9]{0,8}$/D',$pid)||(int)$pid<2)throw new RuntimeException('dns_context_unknown');
        $primary=$this->primary((int)$pid);
        $this->stage='keenetic_config';
        $content=$this->files->read(self::PREFIX.'main.conf');
        $ports=self::localPorts($content);
        $facts=['platform'=>'keenetic-entware','native'=>['main'=>self::clean($content)]];
        foreach(['-f'=>'hosts','-s'=>'safe','-k'=>'keywords'] as $flag=>$name){
            $path=$primary['files'][$flag]??null;
            $raw=$path!==null?$this->files->read($path,false,true):null;
            $facts['native'][$name]=$raw===null?null:self::clean($raw);
        }
        $this->stage='keenetic_resolver';
        $facts['system']=self::system($this->files->read('/etc/resolv.conf',true));
        $facts['hosts']=self::clean($this->files->read('/etc/hosts',true));
        $this->stage='keenetic_companion';$companion=$this->companion();
        $facts['companion']=$companion===null?null:array_diff_key($companion,['key'=>true]);
        if($companion!==null)$ports=array_values(array_diff($ports,[$companion['port']]));
        $this->stage='keenetic_proxies';$proxies=$this->encryptedProxies($ports);$facts['encrypted_dns']=[];
        foreach($proxies as $port=>$actor)$facts['encrypted_dns'][$port]=[
            'argv'=>hash('sha256',json_encode($actor['argv'],JSON_THROW_ON_ERROR)),
            'config'=>$actor['config']??null];
        $this->stage='keenetic_verify';$this->files->verify();
        if($this->primary((int)$pid)!==$primary||$this->companion()!==$companion||$this->encryptedProxies($ports)!==$proxies)
            throw new RuntimeException('dns_context_unknown');
        return ['schema_version'=>1,'state'=>'known','sha256'=>hash('sha256',json_encode($facts,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))];
    }
}
