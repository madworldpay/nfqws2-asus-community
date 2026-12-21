<?php
require_once __DIR__.'/platform.php';
require_once __DIR__.'/public-ipv4.php';
$vpnSource=is_file(__DIR__.'/device-profiles-transaction.php')?__DIR__:dirname(__DIR__,3).'/experimental/device-profiles';
require_once $vpnSource.'/device-profiles-transaction.php';
unset($vpnSource);

/** A reserve uses an existing IPv4 client table. It owns only exact LAN destination rules. */
final class AsusStrategyReserveVpn
{
    private const PRIORITY = 32765;
    private const MAX_ROUTES = 8;
    private NfqwsDeviceProfilesState $store;

    public function __construct(?NfqwsDeviceProfilesState $store=null, private array $deps=[])
    {
        $this->store=$store??new NfqwsDeviceProfilesState(NfqwsPlatform::settings()['web_config'].'/strategy-reserve-vpn');
    }

    private function platform(): string
    {
        return $this->deps['platform']??NfqwsPlatform::current();
    }

    private function run(array $argv, float $timeout=3, int $limit=65536): array
    {
        if(isset($this->deps['run']))return ($this->deps['run'])($argv,$timeout);
        if($this->platform()==='keenetic-entware'&&in_array($argv[0],['ip','iptables'],true)){
            $argv[0]='/opt/sbin/'.$argv[0];
        }
        return NfqwsPlatform::run($argv,$timeout,[],$limit);
    }

    private function lines(array $argv): array
    {
        $r=$this->run($argv);
        if($r['status']!==0) throw new RuntimeException('vpn_unavailable');
        return $r['output'];
    }

    private function now(): int { return isset($this->deps['now'])?($this->deps['now'])():time(); }

    private static function interfaceName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,14}$/D',$name)===1&&$name!=='lo';
    }

    private static function clientProtocol(string $name,string $platform,array $kinds=[]): ?string
    {
        if(!self::interfaceName($name))return null;
        if(preg_match('/^(?:awgc|awg)[0-9]{1,3}$/D',$name))return 'AmneziaWG';
        if(preg_match('/^(?:wgc[1-5]|wg[0-9]{1,3})$/D',$name))return 'WireGuard';
        if(preg_match('/^tun1[1-5]$/D',$name))return 'OpenVPN';
        if($platform==='asus-entware')return null;
        if(isset($kinds[$name]))return $kinds[$name];
        if($platform==='keenetic-entware'&&preg_match('/^nwg[0-9]{1,3}$/D',$name))return 'WireGuard';
        if(preg_match('/^tun[0-9]{1,3}$/D',$name))return 'OpenVPN';
        return null;
    }

    private function tunnelKinds(): array
    {
        if($this->platform()==='asus-entware')return [];
        $result=$this->run(['ip','-d','-j','link','show','up']);
        $rows=$result['status']===0?json_decode(implode("\n",$result['output']),true):null;
        $kinds=[];
        foreach(is_array($rows)?$rows:[] as $row){
            $name=$row['ifname']??null;$link=$row['linkinfo']??[];
            if(!is_string($name)||!self::interfaceName($name)||!is_array($link))continue;
            $protocol=match($link['info_kind']??null){
                'wireguard'=>'WireGuard','amneziawg'=>'AmneziaWG',
                'ovpn','ovpn-dco'=>'OpenVPN',
                'tun'=>(($link['info_data']['type']??null)==='tun'?'OpenVPN':null),
                default=>null,
            };
            if($protocol!==null)$kinds[$name]=$protocol;
        }
        if($this->platform()==='openwrt'){
            $result=$this->run(['ubus','call','network.interface','dump']);
            $data=$result['status']===0?json_decode(implode("\n",$result['output']),true):null;
            foreach($data['interface']??[] as $row){
                $name=$row['l3_device']??null;
                if(($row['up']??false)!==true||!is_string($name)||!self::interfaceName($name))continue;
                $protocol=match($row['proto']??null){
                    'wireguard'=>'WireGuard','amneziawg'=>'AmneziaWG','openvpn'=>'OpenVPN',default=>null,
                };
                if($protocol!==null)$kinds[$name]=$protocol;
            }
        }
        return $kinds;
    }

    private static function table(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/D',$name)===1 &&
            !in_array($name,['main','local','default','unspec','0','253','254','255'],true);
    }

    private static function token(array $words,string $key): ?string
    {
        $i=array_search($key,$words,true);
        return $i===false?null:($words[$i+1]??null);
    }

    /** Require a complete existing route table, not a local VPN server or a split-only path. */
    public static function connectionsFrom(array $links,array $routes,string $platform='asus-entware',array $kinds=[]): array
    {
        $up=[];
        foreach($links as $line){
            if(!preg_match('/^[0-9]+: ([A-Za-z0-9_.-]+)(?:@[^:]+)?: <([^>]+)>/D',$line,$m)||
                !in_array('UP',explode(',',$m[2]),true))continue;
            $protocol=self::clientProtocol($m[1],$platform,$kinds);
            if($protocol!==null)$up[$m[1]]=$protocol;
        }
        $tables=[];
        foreach($routes as $line){
            $words=preg_split('/\s+/',trim($line));
            if(!in_array($words[0],['default','0.0.0.0/0','0.0.0.0/1','128.0.0.0/1'],true)) continue;
            $table=self::token($words,'table');
            $dev=count(array_keys($words,'dev',true))===1?self::token($words,'dev'):null;
            if($table===null||!self::table($table)) continue;
            $tables[$table][]=[$words[0],$dev];
        }
        $out=[];
        foreach($tables as $table=>$rows){
            $names=array_values(array_unique(array_column($rows,1)));
            if(count($names)!==1||!is_string($names[0])||!isset($up[$names[0]])) continue;
            $destinations=array_column($rows,0);
            if(!in_array('default',$destinations,true)&&!in_array('0.0.0.0/0',$destinations,true)&&
                array_diff(['0.0.0.0/1','128.0.0.0/1'],$destinations)) continue;
            $interface=$names[0];$table=(string)$table;
            $protocol=$up[$interface];
            $out[]=['id'=>$interface.'@'.$table,'interface'=>$interface,'table'=>$table,'protocol'=>$protocol];
        }
        usort($out,fn($a,$b)=>strcmp($a['id'],$b['id']));
        return $out;
    }

    public function connections(): array
    {
        return self::connectionsFrom($this->lines(['ip','-o','link','show','up']),
            $this->lines(['ip','-4','route','show','table','all']),$this->platform(),$this->tunnelKinds());
    }

    private function selected(?string $id): ?array
    {
        if($id===null) return null;
        foreach($this->connections() as $row) if($row['id']===$id) return $row;
        return null;
    }

    private function records(): array
    {
        $rows=$this->store->read('active.json')??[];
        if(!array_is_list($rows)||count($rows)>self::MAX_ROUTES) throw new RuntimeException('vpn_recovery_required');
        foreach($rows as $row){
            if(!is_array($row)||!is_string($row['host']??null)||!self::host($row['host'])||
                !is_string($row['ip']??null)||!NfqwsPublicIpv4::test($row['ip'])||
                !is_string($row['interface']??null)||!self::interfaceName($row['interface'])||
                ($this->platform()==='asus-entware'&&self::clientProtocol($row['interface'],'asus-entware')===null)||
                !is_string($row['table']??null)||!self::table($row['table'])||
                !is_string($row['lan']??null)||!self::interfaceName($row['lan'])||
                ($this->platform()==='asus-entware'&&!preg_match('/^br[A-Za-z0-9_.-]{1,13}$/D',$row['lan']))||
                !is_int($row['expires']??null)||!in_array($row['phase']??null,['intent','active'],true))
                throw new RuntimeException('vpn_recovery_required');
        }
        return $rows;
    }

    public function status(?string $id): array
    {
        $selected=null;
        try{
            $connections=$this->connections();
            foreach($connections as $connection)if($connection['id']===$id)$selected=$connection;
            $state=$id===null?'off':($selected!==null?'ready':'vpn_unavailable');
        }
        catch(Throwable $e){$connections=[];$state=$id===null?'off':'vpn_unavailable';}
        if($state==='ready'){
            try{if($this->lanInterface()===null||!$this->natAvailable($selected['interface']))$state='policy_unavailable';}
            catch(Throwable $e){$state='policy_unavailable';}
        }
        return ['connections'=>$connections,'state'=>$state,'routes'=>$this->records(),
            'last_error'=>$this->store->read('pending.json')['error']??null];
    }

    private static function host(string $host): bool
    {
        return strlen($host)<=253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$host)===1;
    }

    private function resolve(string $host): array
    {
        if(isset($this->deps['resolve'])) return ($this->deps['resolve'])($host);
        if(!self::host($host)||!function_exists('dns_get_record')) return [];
        $rows=@dns_get_record($host,DNS_A);$out=[];
        if(!is_array($rows)||count($rows)>16) return [];
        foreach($rows as $record){
            if(($record['type']??null)!=='A') continue;
            $ip=$record['ip']??null;$ttl=$record['ttl']??null;
            if(!is_string($ip)||!NfqwsPublicIpv4::test($ip)||!is_int($ttl)||$ttl<=0) return [];
            $out[$ip]=isset($out[$ip])?min($out[$ip],$ttl):$ttl;
        }
        return $out;
    }

    private function routeDevice(array $selector): ?string
    {
        $r=$this->run(array_merge(['ip','-4','route','get'],$selector));
        if($r['status']!==0) return null;
        return self::token(preg_split('/\s+/',trim(implode(' ',$r['output']))),'dev');
    }

    private function probe(string $host,string $ip,?string $interface): string
    {
        if(isset($this->deps['probe'])) return ($this->deps['probe'])($host,$ip,$interface);
        $dev=$this->routeDevice($interface===null?[$ip]:[$ip,'oif',$interface]);
        if($dev===null||!self::interfaceName($dev))return 'unknown';
        if($interface===null){
            if(self::clientProtocol($dev,$this->platform(),$this->tunnelKinds())!==null)return 'unknown';
        }elseif($dev!==$interface)return 'unknown';
        $curl=$this->platform()==='openwrt'?'/usr/bin/curl':'/opt/bin/curl';
        if(!is_executable($curl))return $this->phpCurlProbe($host,$ip,$dev);
        $argv=[$curl,'-4','--silent','--show-error','--head','--noproxy','*','--proto','=https',
            '--connect-timeout','4','--max-time','7','--resolve',$host.':443:'.$ip,'--interface',$dev,
            '--output','/dev/null','--write-out','%{http_code}','https://'.$host.'/'];
        $r=$this->run($argv,8);
        if($r['status']===0){$code=trim(implode("\n",$r['output']));return preg_match('/^[23][0-9]{2}$/D',$code)?'ok':'unknown';}
        return in_array($r['status'],[7,28,35,52,55,56],true)?'fail':'unknown';
    }

    private function phpCurlProbe(string $host,string $ip,string $device): string
    {
        if(!function_exists('curl_init'))return 'unknown';
        $curl=curl_init('https://'.$host.'/');
        if($curl===false)return 'unknown';
        try{
            $options=[CURLOPT_NOBODY=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_NOPROXY=>'*',
                CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,CURLOPT_RESOLVE=>[$host.':443:'.$ip],
                CURLOPT_INTERFACE=>$device,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>7,
                CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true];
            if(defined('CURLOPT_PROTOCOLS_STR'))$options[CURLOPT_PROTOCOLS_STR]='https';
            else $options[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
            if(!curl_setopt_array($curl,$options))return 'unknown';
            if(curl_exec($curl)!==false){
                $code=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
                return $code>=200&&$code<400?'ok':'unknown';
            }
            return in_array(curl_errno($curl),[7,28,35,52,55,56],true)?'fail':'unknown';
        }finally{curl_close($curl);}
    }

    private function confirmed(string $host,string $ip,string $vpn): bool
    {
        for($i=0;$i<2;$i++){
            if($this->probe($host,$ip,null)!=='fail'||$this->probe($host,$ip,$vpn)!=='ok') return false;
        }
        return true;
    }

    private function lanInterface(): ?string
    {
        if($this->platform()==='asus-entware'){
            $name=trim(implode("\n",$this->lines(['nvram','get','lan_ifname'])));
            return preg_match('/^br[A-Za-z0-9_.-]{1,13}$/D',$name)?$name:null;
        }
        if($this->platform()==='keenetic-entware')return 'br0';
        $data=json_decode(implode("\n",$this->lines(['ubus','call','network.interface.lan','status'])),true);
        $name=$data['l3_device']??null;
        return ($data['up']??false)===true&&is_string($name)&&self::interfaceName($name)?$name:null;
    }

    private function lan(): ?array
    {
        $name=$this->lanInterface();
        if($name===null)return null;
        foreach($this->lines(['ip','-4','neigh','show','dev',$name]) as $line){
            $words=preg_split('/\s+/',trim($line));
            if(filter_var($words[0]??'',FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false&&
                self::token($words,'lladdr')!==null&&in_array(end($words),['REACHABLE','STALE','DELAY','PROBE'],true))
                return ['interface'=>$name,'source'=>$words[0]];
        }
        return null;
    }

    private static function ipv4(string $address): ?string
    {
        $bytes=@inet_pton($address);
        return is_string($bytes)&&strlen($bytes)===4?$bytes:null;
    }

    private static function samePrefix(string $first,string $second,int $bits): bool
    {
        $bytes=intdiv($bits,8);$tail=$bits%8;
        if(substr($first,0,$bytes)!==substr($second,0,$bytes))return false;
        if($tail===0)return true;
        return (ord($first[$bytes])>>(8-$tail))===(ord($second[$bytes])>>(8-$tail));
    }

    private function coversLan(string $cidr): bool
    {
        if(!preg_match('~^([0-9.]+)(?:/([0-9]{1,2}))?$~D',$cidr,$m))return false;
        $network=self::ipv4($m[1]);$bits=(int)($m[2]??32);
        if($network===null||$bits>32)return false;
        if($bits===0)return true;
        if($this->platform()==='asus-entware'){
            $lan=self::ipv4(trim(implode(' ',$this->lines(['nvram','get','lan_ipaddr']))));
            $mask=self::ipv4(trim(implode(' ',$this->lines(['nvram','get','lan_netmask']))));
            if($lan===null||$mask===null)return false;
            $binary='';
            foreach(str_split($mask) as $byte)$binary.=sprintf('%08b',ord($byte));
            return preg_match('/^1*0*$/D',$binary)&&strspn($binary,'1')>=$bits&&self::samePrefix($lan,$network,$bits);
        }
        $interface=$this->lanInterface();
        if($interface===null)return false;
        $found=false;
        foreach($this->lines(['ip','-4','-o','addr','show','dev',$interface,'scope','global']) as $line){
            if(!preg_match('~\binet ([0-9.]+)/([0-9]{1,2})(?:\s|$)~',$line,$row))continue;
            $lan=self::ipv4($row[1]);$prefix=(int)$row[2];$found=true;
            if($lan===null||$prefix>32||$prefix<$bits||!self::samePrefix($lan,$network,$bits))return false;
        }
        return $found;
    }

    /** A native firewall rule must cover the selected output and the entire IPv4 LAN. */
    private function nftMatch(array $match,string $interface,bool &$bound): ?bool
    {
        $left=$match['left']??null;$right=$match['right']??null;$op=$match['op']??null;
        if(!is_array($left)||!in_array($op,['==','in'],true))return null;
        if($left===['meta'=>['key'=>'oifname']]){
            $names=is_string($right)?[$right]:($right['set']??null);
            if(!is_array($names)||!array_is_list($names)||!$names)return null;
            foreach($names as $name)if(!is_string($name)||!self::interfaceName($name))return null;
            if(!in_array($interface,$names,true))return false;
            $bound=true;
            return true;
        }
        if($left===['meta'=>['key'=>'nfproto']]){
            if(in_array($right,['ipv4',2],true))return true;
            if(in_array($right,['ipv6',10],true))return false;
            return null;
        }
        if(($left['payload']['protocol']??null)==='ip'&&($left['payload']['field']??null)==='saddr'&&$op==='=='){
            $source=is_string($right)?$right:null;
            $prefix=$right['prefix']??null;
            if(is_array($prefix)&&is_string($prefix['addr']??null)&&is_int($prefix['len']??null))
                $source=$prefix['addr'].'/'.$prefix['len'];
            return $source!==null&&$this->coversLan($source)?true:null;
        }
        return null;
    }

    /**
     * Follow the existing firewall4 postrouting chain in order. A null result
     * returns control to its caller. An uncertain or terminating rule cannot
     * establish coverage for the destination-only policy.
     */
    private function nftNatChain(array $chains,string $name,string $interface,bool $bound,array $visited=[]): ?bool
    {
        if(isset($visited[$name])||count($visited)>=8||!array_key_exists($name,$chains))return false;
        $visited[$name]=true;
        foreach($chains[$name] as $expressions){
            $matches=true;$certain=true;$ruleBound=$bound;$action=null;
            foreach($expressions as $expression){
                if(!is_array($expression)||count($expression)!==1){$certain=false;continue;}
                $kind=array_key_first($expression);$value=$expression[$kind];
                if($kind==='match'&&is_array($value)){
                    $match=$this->nftMatch($value,$interface,$ruleBound);
                    if($match===false){$matches=false;break;}
                    if($match===null)$certain=false;
                }elseif(!in_array($kind,['counter','comment'],true)){
                    if($action!==null)$certain=false;
                    $action=[$kind,$value];
                }
            }
            if(!$matches)continue;
            if(!$certain)return false;
            if($action===null)continue;
            [$kind,$value]=$action;
            if($kind==='jump'){
                $target=$value['target']??null;
                if(!is_string($target))return false;
                $result=$this->nftNatChain($chains,$target,$interface,$ruleBound,$visited);
                if($result!==null)return $result;
            }elseif($kind==='return')return null;
            elseif($kind==='masquerade')return $ruleBound;
            elseif($kind==='snat')return $ruleBound&&is_array($value)&&
                (($value['family']??null)==='ip'||(is_string($value['addr']??null)&&self::ipv4($value['addr'])!==null));
            else return false;
        }
        return null;
    }

    private function nativeNatAvailable(string $interface): bool
    {
        $result=$this->run(['nft','-j','list','table','inet','fw4'],4,262144);
        if($result['status']!==0)return false;
        $data=json_decode(implode("\n",$result['output']),true);
        if(!is_array($data['nftables']??null))return false;
        $base=[];$chains=[];
        foreach($data['nftables'] as $entry){
            $chain=$entry['chain']??null;
            if(!is_array($chain)||($chain['family']??null)!=='inet'||($chain['table']??null)!=='fw4'||!is_string($chain['name']??null))continue;
            $name=$chain['name'];$chains[$name]=[];
            if(($chain['type']??null)==='nat'&&($chain['hook']??null)==='postrouting')$base[]=$name;
        }
        if(count($base)!==1)return false;
        foreach($data['nftables'] as $entry){
            $rule=$entry['rule']??null;
            if(!is_array($rule)||($rule['family']??null)!=='inet'||($rule['table']??null)!=='fw4')continue;
            $name=$rule['chain']??null;
            if(!is_string($name)||!array_key_exists($name,$chains)||!is_array($rule['expr']??null))return false;
            $chains[$name][]=$rule['expr'];
        }
        return $this->nftNatChain($chains,$base[0],$interface,false)===true;
    }

    private function natAvailable(string $interface): bool
    {
        // Observe the existing VPN's NAT. This module never creates or changes NAT rules.
        if($this->platform()==='openwrt')return $this->nativeNatAvailable($interface);
        $lines=$this->lines(['iptables','-t','nat','-S']);$reachable=['POSTROUTING'=>false];
        for($pass=0;$pass<8;$pass++) foreach($lines as $line){
            // Only a path that covers the entire LAN and VPN interface
            // suffices. Rules depending on marks, other matches or destinations
            // cannot prove NAT for these destination-only rules.
            if(!preg_match('~^-A ([A-Za-z0-9_-]+)(?: -s ([0-9./]+))?(?: -o ([A-Za-z0-9_.+-]+))?(?: -m comment --comment (?:"[^"]*"|[^ ]+))? -j ([A-Za-z0-9_-]+)(.*)$~D',trim($line),$m))continue;
            [, $chain,$source,$out,$target,$tail]=$m;
            if(!array_key_exists($chain,$reachable)||($source!==''&&!$this->coversLan($source)))continue;
            $out=$out===''?null:$out;
            if($out!==null&&$out!==$interface&&!(str_ends_with($out,'+')&&str_starts_with($interface,substr($out,0,-1)))) continue;
            $bound=$reachable[$chain]||$out!==null;
            if($bound&&in_array($target,['MASQUERADE','SNAT'],true)) return true;
            if($tail==='')$reachable[$target]=($reachable[$target]??false)||$bound;
        }
        return false;
    }

    private function rules(): array {return $this->lines(['ip','-4','rule','show']);}

    private static function matches(string $line,array $row): bool
    {
        $parts=preg_split('/\s+/',trim($line));
        if(array_shift($parts)!==self::PRIORITY.':') return false;
        if(count($parts)!==8) return false;
        $pairs=[];for($i=0;$i<count($parts);$i+=2)$pairs[$parts[$i]]=$parts[$i+1];
        return ($pairs['from']??null)==='all'&&in_array($pairs['to']??null,[$row['ip'],$row['ip'].'/32'],true)&&
            ($pairs['iif']??null)===$row['lan']&&($pairs['lookup']??null)===$row['table'];
    }

    private function countRule(array $row): int
    {
        return count(array_filter($this->rules(),fn($line)=>self::matches($line,$row)));
    }

    private function ruleCommand(string $action,array $row): array
    {
        return ['ip','-4','rule',$action,'pref',(string)self::PRIORITY,'iif',$row['lan'],'to',$row['ip'].'/32','lookup',$row['table']];
    }

    private function remove(array $row): void
    {
        $count=$this->countRule($row);
        if($count>1) throw new RuntimeException('vpn_recovery_required');
        if($count===1){$this->run($this->ruleCommand('del',$row));if($this->countRule($row)!==0) throw new RuntimeException('vpn_recovery_required');}
    }

    public function clear(): void
    {
        $this->store->locked(function(){
            $rows=$this->records();
            foreach($rows as $key=>$row){$this->remove($row);unset($rows[$key]);$this->store->write('active.json',array_values($rows));}
        });
    }

    private function availablePriority(array $owned): bool
    {
        foreach($this->rules() as $line){
            if(!preg_match('/^32765:/D',trim($line))) continue;
            if(!array_filter($owned,fn($row)=>self::matches($line,$row))) return false;
        }
        return true;
    }

    /** Only repeated TLS failure on the direct path and success on the VPN can add a rule. */
    public function tick(?string $choice,array $candidates,array $known): void
    {
        try{
        $this->store->locked(function()use($choice,$candidates,$known){
            $rows=$this->records();$now=$this->now();
            try{$vpn=$this->selected($choice);}catch(Throwable $e){$vpn=null;}
            $priorityAvailable=$this->availablePriority($rows);
            $deadline=microtime(true)+45;
            foreach($rows as $i=>$row){
                $current=$vpn!==null&&$row['interface']===$vpn['interface']&&$row['table']===$vpn['table'];
                $wanted=$current&&$priorityAvailable&&$row['phase']==='active'&&$row['expires']>$now&&isset($this->resolve($row['host'])[$row['ip']]);
                if($wanted&&microtime(true)<$deadline&&$this->probe($row['host'],$row['ip'],null)==='ok'&&$this->probe($row['host'],$row['ip'],null)==='ok')$wanted=false;
                if(!$wanted){$this->remove($row);unset($rows[$i]);$this->store->write('active.json',array_values($rows));}
            }
            $rows=array_values($rows);
            if($vpn===null||count($rows)>=self::MAX_ROUTES||!$this->availablePriority($rows)) return;
            $lan=$this->lan();if($lan===null||!$this->natAvailable($vpn['interface'])) return;
            $known=array_values(array_unique(array_filter(array_merge($known,$candidates),self::host(...))));
            $recent=$this->store->read('job.json')??[];
            foreach($recent as $host=>$at)if(!is_int($at)||$at<$now-1800)unset($recent[$host]);
            usort($candidates,fn($a,$b)=>($recent[$a]??0)<=>($recent[$b]??0));
            // A partial host inventory could miss another known name sharing
            // the same CDN address. Do not route from an incomplete sample.
            if(count($known)>128)return;
            $owners=[];foreach($known as $host){
                if(microtime(true)>=$deadline)return;
                foreach($this->resolve($host) as $ip=>$ttl)$owners[$ip][$host]=true;
            }
            foreach(array_slice(array_values(array_unique($candidates)),0,8) as $host){
                if(microtime(true)>=$deadline)return;
                if(!is_string($host)||!self::host($host)||($recent[$host]??0)>$now-300) continue;
                $recent[$host]=$now;$this->store->write('job.json',$recent);
                foreach($this->resolve($host) as $ip=>$ttl){
                    if(microtime(true)>=$deadline)return;
                    if(!NfqwsPublicIpv4::test($ip)||!is_int($ttl)||$ttl<120||count($owners[$ip]??[])!==1||
                        in_array($ip,array_column($rows,'ip'),true)||!$this->confirmed($host,$ip,$vpn['interface'])) continue;
                    $again=$this->selected($choice);$fresh=$this->resolve($host);
                    if($again!==$vpn||!isset($fresh[$ip])||$fresh[$ip]<120||!$this->availablePriority($rows)) return;
                    $row=['host'=>$host,'ip'=>$ip,'interface'=>$vpn['interface'],'table'=>$vpn['table'],'lan'=>$lan['interface'],
                        'expires'=>$this->now()+min($ttl,$fresh[$ip],300)-60,'phase'=>'intent'];
                    if($this->countRule($row)!==0)return;
                    $rows[]=$row;$this->store->write('active.json',$rows);
                    if($this->countRule($row)!==0){array_pop($rows);$this->store->write('active.json',$rows);throw new RuntimeException('vpn_policy_conflict');}
                    $added=false;
                    try{
                        if($this->run($this->ruleCommand('add',$row))['status']!==0)throw new RuntimeException('vpn_policy_conflict');
                        $added=true;
                        if($this->countRule($row)!==1||
                            $this->routeDevice([$ip,'from',$lan['source'],'iif',$lan['interface']])!==$vpn['interface']) throw new RuntimeException('vpn_policy_conflict');
                        $rows[array_key_last($rows)]['phase']='active';$this->store->write('active.json',$rows);
                    }catch(Throwable $e){
                        if($added)$this->remove($row);
                        array_pop($rows);$this->store->write('active.json',$rows);throw $e;
                    }
                    return;
                }
            }
        });
        $this->store->write('pending.json',null);
        }catch(Throwable $e){
            $code=$e->getMessage();
            try{$this->store->write('pending.json',['error'=>preg_match('/^[a-z_]{1,60}$/D',$code)?$code:'vpn_unavailable']);}catch(Throwable $ignored){}
            throw $e;
        }
    }
}
