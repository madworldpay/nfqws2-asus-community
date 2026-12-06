<?php
if (!class_exists(NfqwsPlatform::class,false)) {
    $source = __DIR__.'/../../webui/web/public/platform.php';
    require_once is_file($source)?$source:'/opt/share/nfqws-asus-web/platform.php';
}

/** Local ASUS diagnostics. No result from this observer authorizes a DNS or VPN change. */
final class AsusSmartDnsVpnDiscovery
{
    private const LIMIT = 65536;
    private const MAX_PEERS = 64;
    private const STATUS_AGE = 20;
    private const STATUS_STAMP = ['dev'=>true, 'ino'=>true, 'mode'=>true, 'uid'=>true, 'gid'=>true,
        'nlink'=>true, 'size'=>true, 'mtime'=>true, 'ctime'=>true];

    public function __construct(private ?Closure $run = null, private ?Closure $readStatus = null) {}

    public function discover(bool $enabled = false): array
    {
        $empty = ['serverPeers'=>[], 'clientTunnels'=>[]];
        if (!$enabled) return ['state'=>'disabled'] + $empty;
        try {
            $deadline = hrtime(true) + 4_000_000_000;
            $command = function (array $argv) use ($deadline): ?string {
                $remaining = ($deadline - hrtime(true))/1_000_000_000;
                if ($remaining <= 0) throw new RuntimeException('unavailable');
                $output = $this->run === null ? self::firmware($argv, min($remaining, 0.6)) : ($this->run)($argv);
                if ($output === null) return null;
                if (strlen($output)>self::LIMIT || str_contains($output,"\0")) throw new RuntimeException('unavailable');
                return trim($output);
            };
            $snapshot = ['ip','-o','address','show','up','scope','global'];
            $local = self::interfaces($command($snapshot));
            $knownWireGuard = [];
            if (preg_grep('/^wg/', array_keys($local))) {
                $knownWireGuard = preg_split('/\s+/', $command(['wg','show','interfaces']) ?? '');
            }
            $claims = [];
            $clients = [];
            $localIps = [];
            foreach ($local as $interface=>$link) {
                $addresses = array_keys($link['addresses']);
                foreach ($addresses as $address) $localIps[$address] = true;
                $isWireGuard = str_starts_with($interface,'wg');
                $isServer = str_starts_with($interface,'wgs') || str_starts_with($interface,'tun2');
                $unit = (int)substr($interface,-1);
                $protocol = $isWireGuard?'wireguard':'openvpn';
                if ($isWireGuard) {
                    if (!in_array($interface,$knownWireGuard,true) || $command(['nvram','get',$interface.'_enable'])!=='1'
                        || !array_intersect($addresses,self::configuredIps($command(['nvram','get',$interface.'_addr'])))) continue;
                } else {
                    $prefix = 'vpn_'.($isServer?'server':'client').$unit.'_';
                    if ($command(['nvram','get',$prefix.'if'])!=='tun' || $command(['nvram','get',$prefix.'state'])!=='2'
                        || !self::isTun($command(['cat','/sys/class/net/'.$interface.'/tun_flags']))) continue;
                }
                if (!$isServer) {
                    if (self::clientRoute($command,$interface,$addresses)) {
                        $clients[] = ['protocol'=>$protocol, 'interface'=>$interface, 'addresses'=>$addresses];
                    }
                    continue;
                }
                $peers = $isWireGuard ? self::wireGuardPeers($command,$interface) : $this->openVpnPeers($unit);
                $families = array_map(self::family(...),$addresses);
                foreach ($peers as $address) {
                    if (!in_array(self::family($address),$families,true)) continue;
                    if (isset($claims[$address])) throw new RuntimeException('ambiguous');
                    if (count($claims)>=self::MAX_PEERS) throw new RuntimeException('unavailable');
                    $claims[$address] = ['protocol'=>$protocol, 'interface'=>$interface, 'address'=>$address];
                }
            }
            $peers = [];
            foreach ($claims as $address=>$peer) {
                if (!isset($localIps[$address]) && self::peerRoute($command,$peer['interface'],$address)) $peers[] = $peer;
            }
            if ($local!==self::interfaces($command($snapshot))) throw new RuntimeException('ambiguous');
            return ['state'=>'ready', 'serverPeers'=>$peers, 'clientTunnels'=>$clients];
        } catch (RuntimeException $error) {
            return ['state'=>$error->getMessage()==='ambiguous'?'ambiguous':'unavailable'] + $empty;
        }
    }

    private static function firmware(array $argv, float $timeout): ?string
    {
        $result = NfqwsPlatform::run($argv,$timeout,[],self::LIMIT);
        return $result['status']===0 ? implode("\n",$result['output']) : null;
    }

    private static function interfaces(?string $output): array
    {
        if ($output===null) throw new RuntimeException('unavailable');
        $local = [];
        foreach (explode("\n",$output) as $line) {
            if (!preg_match('/\A([0-9]+): (wgs[12]|wgc[1-5]|tun(?:1[1-5]|2[12]))\s+(inet6?)\s+(\S+)\s+(?:peer\s+(\S+)\s+)?/',$line,$fields)) continue;
            if (preg_match('/\b(?:tentative|dadfailed|deprecated)\b/',$line)) continue;
            [$address,$prefix] = self::cidr($fields[4]);
            $family = $fields[3]==='inet'?'4':'6';
            if ($address===null || self::family($address)!==$family) continue;
            if ($prefix===null && isset($fields[5])) {
                [$peer,$peerPrefix] = self::cidr($fields[5]);
                if ($peer!==null && $peerPrefix!==null && self::family($peer)===$family) $prefix = $family==='4'?32:128;
            }
            if ($prefix===null) continue;
            $name = $fields[2];
            if (($local[$name]['index']??$fields[1])!==$fields[1]
                || ($local[$name]['addresses'][$address]??$prefix)!==$prefix) throw new RuntimeException('ambiguous');
            $local[$name]['index'] = $fields[1];
            $local[$name]['addresses'][$address] = $prefix;
        }
        foreach ($local as &$link) ksort($link['addresses'],SORT_STRING);
        unset($link);
        ksort($local,SORT_STRING);
        return $local;
    }

    private static function ip(string $value): ?string
    {
        $packed = strlen($value)<=45 ? @inet_pton($value) : false;
        if ($packed===false) return null;
        if (strlen($packed)===4) {
            $high = ord($packed[0]);
            if ($high===0 || $high===127 || $high>=224 || ($high===169 && ord($packed[1])===254)) return null;
        } elseif (in_array($packed,[inet_pton('::'),inet_pton('::1')],true) || ord($packed[0])===0xff
            || (ord($packed[0])===0xfe && (ord($packed[1])&0xc0)===0x80) || str_starts_with($packed,str_repeat("\0",10)."\xff\xff")) {
            return null;
        }
        return inet_ntop($packed);
    }

    private static function family(string $address): string {return str_contains($address,':')?'6':'4';}

    private static function isTun(?string $flags): bool
    {
        return is_string($flags) && preg_match('/\A0x[0-9a-f]{1,4}\z/i',$flags)
            && (hexdec(substr($flags,2))&3)===1;
    }

    private static function cidr(string $value): array
    {
        $parts = explode('/',$value,2);
        $address = self::ip($parts[0]);
        $length = $parts[1]??null;
        if ($length!==null && (!preg_match('/\A[0-9]{1,3}\z/',$length)
            || (int)$length>(self::family($parts[0])==='4'?32:128))) return [null,null];
        return [$address,$length===null?null:(int)$length];
    }

    private static function configuredIps(?string $output): array
    {
        $addresses = [];
        foreach (preg_split('/[\s,]+/',$output??'') as $token) {
            [$address] = self::cidr($token);
            if ($address!==null) $addresses[$address] = $address;
        }
        return array_values($addresses);
    }

    private static function wireGuardPeers(Closure $command, string $interface): array
    {
        $output = $command(['wg','show',$interface,'allowed-ips']);
        if ($output===null) return [];
        $live = [];
        foreach (explode("\n",$output) as $row) {
            if ($row==='') continue;
            // This specific command returns only the public key column and its allowed IPs.
            if (!preg_match('/\A([A-Za-z0-9+\/]{43}=)\s+([^\r\n]+)\z/',$row,$fields)) throw new RuntimeException('unavailable');
            foreach (preg_split('/[\s,]+/',$fields[2]) as $token) {
                [$address,$length] = self::cidr($token);
                if ($address===null || $length!==(self::family($address)==='4'?32:128)) continue;
                if (isset($live[$address])) throw new RuntimeException('ambiguous');
                $live[$address] = $fields[1];
            }
        }
        $peers = [];
        for ($slot=1;$live && $slot<=10;++$slot) {
            $prefix = $interface.'_c'.$slot.'_';
            if ($command(['nvram','get',$prefix.'enable'])!=='1') continue;
            $publicKey = $command(['nvram','get',$prefix.'pub']);
            if ($publicKey===null) continue;
            foreach (self::configuredIps($command(['nvram','get',$prefix.'addr'])) as $address) {
                if (($live[$address]??null)===$publicKey) $peers[] = $address;
            }
        }
        return $peers;
    }

    private function openVpnPeers(int $unit): array
    {
        $raw = $this->readStatus===null ? self::firmwareStatus($unit) : ($this->readStatus)($unit);
        if (!is_string($raw) || strlen($raw)>self::LIMIT || str_contains($raw,"\0") || !str_ends_with($raw,"\nEND\n")) return [];
        $lines = explode("\n",trim($raw));
        if (!str_starts_with($lines[0]??'','TITLE,') || !preg_match('/\ATIME,[^,]+,([0-9]{1,10})\z/',$lines[1]??'',$when)
            || !self::fresh((int)$when[1])) return [];
        $columnCount = 0;
        $peers = [];
        foreach (array_slice($lines,2) as $line) {
            if (str_starts_with($line,'HEADER,CLIENT_LIST,')) {
                $columns = explode(',',$line);
                if ($columnCount || array_slice($columns,2,4)!==['Common Name','Real Address','Virtual Address','Virtual IPv6 Address']) return [];
                $columnCount = count($columns)-1;
                continue;
            }
            if (!str_starts_with($line,'CLIENT_LIST,')) continue;
            $fields = explode(',',$line);
            if (count($fields)!==$columnCount) return [];
            foreach ([3=>'4',4=>'6'] as $index=>$family) {
                $address = self::ip($fields[$index]);
                if ($address!==null && self::family($address)===$family) $peers[] = $address;
            }
            if (count($peers)>self::MAX_PEERS) return [];
        }
        return $peers;
    }

    private static function fresh(int $timestamp): bool
    {
        $age = time()-$timestamp;
        return $age>=-2 && $age<=self::STATUS_AGE;
    }

    private static function firmwareStatus(int $unit): ?string
    {
        $base = realpath('/etc/openvpn');
        if ($base===false) return null;
        $path = NfqwsPlatform::guardFile($base.'/server'.$unit,'status');
        clearstatcache(true,$path);
        $stamp = @lstat($path);
        if (!$stamp || ($stamp['mode']&0170000)!==0100000 || $stamp['uid']!==0 || ($stamp['mode']&0022)!==0
            || $stamp['nlink']!==1 || $stamp['size']>self::LIMIT || !self::fresh($stamp['mtime'])) return null;
        $identity = array_intersect_key($stamp,self::STATUS_STAMP);
        $fp = @fopen($path,'rb');
        if (!$fp) return null;
        try {
            if (array_intersect_key(fstat($fp)?:[],self::STATUS_STAMP)!==$identity) return null;
            $data = stream_get_contents($fp,self::LIMIT+1);
            clearstatcache(true,$path);
            return is_string($data) && strlen($data)===$stamp['size']
                && array_intersect_key(fstat($fp)?:[],self::STATUS_STAMP)===$identity
                && array_intersect_key(@lstat($path)?:[],self::STATUS_STAMP)===$identity ? $data : null;
        } finally {fclose($fp);}
    }

    private static function peerRoute(Closure $command, string $interface, string $address): bool
    {
        $output = $command(['ip','-'.self::family($address),'route','get',$address]);
        if ($output===null) return false;
        $lines = explode("\n",$output);
        if (count($lines)>2 || (count($lines)===2 && !preg_match('/\A\s+cache(?:\s|\z)/',$lines[1]))) return false;
        $parts = preg_split('/\s+/',$lines[0]);
        $dev = array_search('dev',$parts,true);
        return self::ip($parts[0])===$address && $dev!==false && ($parts[$dev+1]??null)===$interface
            && count(array_keys($parts,'dev',true))===1;
    }

    private static function clientRoute(Closure $command, string $interface, array $addresses): bool
    {
        foreach (array_unique(array_map(self::family(...),$addresses)) as $family) {
            $output = $command(['ip','-'.$family,'route','show','table','all','dev',$interface]);
            foreach (explode("\n",$output??'') as $line) {
                $parts = preg_split('/\s+/',trim($line));
                if ($parts[0]!=='default' && self::cidr($parts[0])[0]===null
                    && !in_array($parts[0],['0.0.0.0/1','::/1'],true)) continue;
                $dev = array_search('dev',$parts,true);
                $proto = array_search('proto',$parts,true);
                if ($dev!==false && ($parts[$dev+1]??null)===$interface && ($proto===false || ($parts[$proto+1]??null)!=='kernel')) return true;
            }
        }
        return false;
    }
}
