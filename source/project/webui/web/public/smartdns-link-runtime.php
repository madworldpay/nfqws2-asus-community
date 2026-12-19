<?php
require_once __DIR__.'/smartdns-native.php';
require_once __DIR__.'/smartdns-candidate.php';
require_once __DIR__.'/import-config.php';
require_once __DIR__.'/support-report-io.php';
require_once __DIR__.'/support-report-values.php';
require_once __DIR__.'/ip-health-store.php';
require_once __DIR__.'/smartdns-link-plan.php';

/** Local, explicitly selected DNS scope. The existing firewall and strategy files are untouched. */
final class NfqwsSmartDnsLinkRuntime
{
    public const ROOT='/opt/var/lib/nfqws2-asus/smartdns-link';
    private const VOLATILE_ROOT='/tmp/nfqws2-smartdns-link';
    private const MAX_DOMAINS=AsusSmartDnsProfile::MAX_CATEGORY_DOMAINS;
    private const MAX_IN_FLIGHT=4;
    private const MAX_TTL=300;
    private array $leases=[];
    private array $due=[];
    private string $root;

    public function __construct(
        private AsusSmartDnsStore $store,
        private ?NfqwsSmartDnsBackend $native,
        ?string $root=null,
        private int $owner=0,
    ) {
        $this->root=$root??(NfqwsPlatform::current()==='asus-entware'?self::ROOT:self::VOLATILE_ROOT);
    }

    public static function create(AsusSmartDnsStore $store):self
    {
        $backend=NfqwsPlatform::current()==='keenetic-entware'?null:
            AsusSmartDnsNativeBackend::create($store,new AsusSmartDnsInstaller());
        return new self($store,$backend);
    }

    public static function supported(): bool
    {
        $platform=NfqwsPlatform::current();
        $library=NfqwsPlatform::settings($platform)['library'].'/smartdns/';
        foreach (['link-cli.php','link-supervisor.sh'] as $name) {
            $file=$library.$name;
            clearstatcache(true,$file);
            $stat=@lstat($file);
            if (!$stat||($stat['mode']&0170000)!==0100000||($stat['mode']&0022)!==0||
                $stat['uid']!==0||$stat['nlink']!==1) return false;
        }
        if ($platform==='asus-entware') return AsusSmartDnsNativeBackend::pilotEnabled();
        if (!function_exists('stream_socket_client')||!function_exists('stream_select')) return false;
        if ($platform==='openwrt') return true;
        // A stock Keenetic package may replace our core independently of the
        // companion. Only advertise the link with its matching startup hook.
        $pin=NfqwsPlatform::settings()['share'].'/smartdns-link-core.sha256';
        $service=NfqwsPlatform::settings()['service'];
        foreach ([$pin,$service] as $path) {
            clearstatcache(true,$path);$stat=@lstat($path);
            if (!$stat||($stat['mode']&0170000)!==0100000||($stat['mode']&0022)!==0||
                $stat['uid']!==0||$stat['nlink']!==1||$stat['size']>262144) return false;
        }
        $hash=trim((string)@file_get_contents($pin,false,null,0,66));
        return preg_match('/^[a-f0-9]{64}$/D',$hash)===1&&hash_equals($hash,(string)@hash_file('sha256',$service));
    }

    private static function config(): array
    {
        $io=NfqwsPlatform::native()?new AsusReportIO(['opt'=>'/']):new AsusReportIO();
        $read=$io->read('config',262144);
        if ($read['state']!=='available') throw new RuntimeException('invalid_config');
        $raw=$read['value'];
        return ['hash'=>hash('sha256',$raw),'values'=>AsusImportConfig::parse($raw),
            'ipv6'=>(AsusReportValues::referenceSettings($raw)['IPV6_ENABLED']??null)==='1'];
    }

    /** Active journal, native generation and DNS socket must describe one engine. */
    private function binding(): ?array
    {
        if ($this->native===null) {
            require_once __DIR__.'/keenetic-smartdns.php';
            return NfqwsKeeneticSmartDns::linkBinding($this->store);
        }
        $view=$this->store->view();
        $active=$view['active'];
        $job=$view['job'];
        $native=$this->native->state();
        $runtime=AsusSmartDnsStore::liveRuntimeKey($native??[]);
        $port=$native['runtime_port']??null;
        if ($this->native instanceof NfqwsOpenWrtSmartDnsBackend) {
            if (!is_array($native)||!is_array($active['profile']??null)) return null;
            $port='6054';
            $runtime=$this->native->linkProof($active['profile'],$native);
        }
        $pid=$native['runtime_pid']??null;
        if ($runtime===null || ($job['state']??null)!=='confirmed' ||
            ($native['phase']??null)!=='confirmed' ||
            ($job['request_id']??null)!==($native['request_id']??null) ||
            ($job['runtime_request_id']??$job['request_id'])!==($native['runtime_request_id']??$native['request_id']??null) ||
            ($active['profile_hash']??null)!==($native['profile_hash']??null) ||
            !is_array($active['profile']??null) ||
            !in_array($port,['6054','6055'],true) ||
            !is_string($pid) || !preg_match('/^[1-9][0-9]{0,8}$/D',$pid)) return null;

        $process=AsusDpiRuntime::identity((int)$pid);
        if ($process===null || $process['boot_id']!==($native['boot_id']??null) ||
            $process['starttime']!==($native['runtime_ticks']??null) ||
            $process['exe']!==($native['runtime_exe']??null) ||
            !(AsusSmartDnsCandidate::ownsPorts((int)$pid,(int)$port)) ||
            $this->native->forwarding()!=='managed' || $this->native->state()!==$native) return null;
        return ['key'=>$runtime,'hash'=>$active['profile_hash'],'profile'=>$active['profile'],'port'=>$port];
    }

    private function savedProfile(): ?array
    {
        if (NfqwsPlatform::current()==='keenetic-entware') {
            $profile=$this->store->keeneticProfile();
            return $profile===null?null:['profile'=>$profile,'profile_hash'=>AsusSmartDnsProfile::hash($profile)];
        }
        return $this->store->intent();
    }

    private static function groupDomainNames(array $profile, string $id): array
    {
        foreach ($profile['category_routes']??[] as $route) {
            if ($route['id']!==$id || !$route['enabled']) continue;
            $names=array_values(array_unique(array_column($route['domains'],'name')));
            if (!$names || count($names)>self::MAX_DOMAINS) break;
            // Each listed name gets an exact NFQWS2 profile. DNS may still use the
            // suffix rule for its resolver, but unobserved subdomains get no link.
            sort($names,SORT_STRING);
            return $names;
        }
        throw new RuntimeException('invalid_link_group');
    }

    public function selection(): ?array
    {
        return $this->store->nfqwsLink();
    }

    public function checkedSelection(array $profile,string $group,string $profileHash):array
    {
        if (!hash_equals(AsusSmartDnsProfile::hash($profile),$profileHash))throw new RuntimeException('stale_state');
        $names=self::groupDomainNames($profile,$group);
        $config=self::config();
        if (NfqwsSmartDnsLinkPlan::arguments($config['values'],$names,$this->root)===null) {
            throw new RuntimeException('unsupported_link_strategy');
        }
        return ['group_id'=>$group,'profile_hash'=>$profileHash,'config_hash'=>$config['hash']];
    }

    public function select(?string $group, string $profileHash): ?array
    {
        if ($group===null) {
            $this->store->saveNfqwsLink(null);
            try {
                $token=$this->token();
                if ($token!=='') $this->retire($token);
            } catch (RuntimeException $e) {
                // A concurrent worker will observe the disabled selection before publishing.
                if ($e->getMessage()!=='busy') throw $e;
            }
            return null;
        }
        $binding=$this->binding();
        if ($binding===null || $binding['hash']!==$profileHash) throw new RuntimeException('stale_state');
        $this->store->saveNfqwsLink($this->checkedSelection($binding['profile'],$group,$profileHash));
        return $this->selection();
    }

    private function directory(bool $create): bool
    {
        $parent=dirname($this->root);
        $entry=@lstat($parent);
        $stickyTmp=$this->root===self::VOLATILE_ROOT&&$parent==='/tmp'&&
            (($entry['mode']??0)&01000)!==0;
        if (!$entry || ($entry['mode']&0170000)!==0040000 || (($entry['mode']&0022)!==0&&!$stickyTmp) ||
            $entry['uid']!==$this->owner || is_link($parent)) return false;
        if ($create && !file_exists($this->root) && !is_link($this->root) && @mkdir($this->root,0755)) {
            if (!chmod($this->root,0755)) return false;
        }
        clearstatcache(true,$this->root);
        $stat=@lstat($this->root);
        return $stat!==false && ($stat['mode']&0177777)===0040755 && $stat['uid']===$this->owner;
    }

    private function checkedFile(string $name, int $mode): ?array
    {
        clearstatcache(true,$this->root.'/'.$name);
        $stat=@lstat($this->root.'/'.$name);
        if (!$stat) return null;
        if (($stat['mode']&0177777)!==(0100000|$mode) || $stat['uid']!==$this->owner || $stat['nlink']!==1) {
            throw new RuntimeException('invalid_state');
        }
        return $stat;
    }

    private function write(string $name, string $content, int $mode): void
    {
        $path=$this->root.'/'.$name;
        $before=$this->checkedFile($name,$mode);
        if ($before && $before['size']===strlen($content) && file_get_contents($path)===$content) return;
        $temporary=$this->root.'/.'.bin2hex(random_bytes(12));
        $stream=fopen($temporary,'x');
        if (!is_resource($stream)) throw new RuntimeException('write_failed');
        try {
            if (fwrite($stream,$content)!==strlen($content) || !fflush($stream) || !chmod($temporary,$mode)) {
                throw new RuntimeException('write_failed');
            }
            if ($mode===0644 && !touch($temporary,max(time(),($before['mtime']??0)+1))) {
                throw new RuntimeException('write_failed');
            }
            if (!rename($temporary,$path)) throw new RuntimeException('write_failed');
            clearstatcache(true,$path);
        } finally {
            fclose($stream);
            if (file_exists($temporary)) unlink($temporary);
        }
    }

    private function locking(callable $fn): mixed
    {
        $path=$this->root.'/lock';
        $before=$this->checkedFile('lock',0600);
        $mask=umask(0077);
        try {$file=$before ? fopen($path,'r+') : @fopen($path,'x+');}
        finally {umask($mask);}
        if (!$file && !$before && $this->checkedFile('lock',0600)) $file=fopen($path,'r+');
        if (!is_resource($file)) throw new RuntimeException('invalid_state');
        try {
            $opened=fstat($file);
            $current=$this->checkedFile('lock',0600);
            if (!$current || $current['dev']!==$opened['dev'] || $current['ino']!==$opened['ino'] ||
                !flock($file,LOCK_EX|LOCK_NB)) throw new RuntimeException('busy');
            return $fn();
        } finally {
            fclose($file);
        }
    }

    private function session(): ?array
    {
        $stat=$this->checkedFile('session',0600);
        if (!$stat) return null;
        if ($stat['size']>16384) throw new RuntimeException('invalid_state');
        $saved=json_decode(file_get_contents($this->root.'/session'),true,8,JSON_THROW_ON_ERROR);
        if (!is_array($saved) || ($saved['version']??null)!==1 ||
            !is_string($saved['id']??null) || !preg_match('/^[a-f0-9]{32}$/D',$saved['id']) ||
            !is_array($saved['names']??null) || !array_is_list($saved['names']) || !$saved['names'] ||
            count($saved['names'])>self::MAX_DOMAINS ||
            ($saved['boot']??null)!==trim(file_get_contents('/proc/sys/kernel/random/boot_id'))) return null;
        foreach ($saved['names'] as $name) {
            if (!is_string($name) || !preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/D',$name)) {
                throw new RuntimeException('invalid_state');
            }
        }
        return $saved;
    }

    private static function fileName(string $name): string
    {
        return hash('sha256',$name).'.list';
    }

    /** Called under the service lifecycle. Empty lists make the new branch match nothing. */
    public function prepare(string $runtimeConfig): string
    {
        $selected=$this->selection();
        if ($selected===null || !$this->directory(true)) return '';
        return $this->locking(function()use($selected,$runtimeConfig):string {
            $confirmed=$this->savedProfile();
            if ($confirmed===null || $confirmed['profile_hash']!==$selected['profile_hash']) return '';
            $config=self::config();
            if ($config['hash']!==$selected['config_hash'] || $config['hash']!==$runtimeConfig) return '';
            $names=self::groupDomainNames($confirmed['profile'],$selected['group_id']);
            $arguments=NfqwsSmartDnsLinkPlan::arguments($config['values'],$names,$this->root);
            if ($arguments===null) return '';
            $old=$this->session();
            foreach (array_unique(array_merge($old['names']??[],$names)) as $name) {
                $this->write(self::fileName($name),'',0644);
            }
            $session=['version'=>1,'boot'=>trim(file_get_contents('/proc/sys/kernel/random/boot_id')),
                'id'=>bin2hex(random_bytes(16)),'names'=>$names,'selection'=>$selected,'ipv6'=>$config['ipv6']];
            $this->write('session',json_encode($session,JSON_THROW_ON_ERROR),0600);
            return $arguments;
        });
    }

    public function state(): array
    {
        $selected=$this->selection();
        $id=$this->directory(false) ? $this->locking(function()use($selected):?string {
            $value=$this->session();
            return $selected!==null && ($value['selection']??null)===$selected ? $value['id'] : null;
        }) : null;
        return ['selection'=>$selected,'prepared'=>$id!==null];
    }

    public function token(): string
    {
        if (!$this->directory(false)) return '';
        return $this->locking(fn()=>($this->session()['id']??''));
    }

    public function clear(string $id): void
    {
        if (!$this->directory(false)) return;
        $this->locking(function()use($id):void {
            $session=$this->session();
            if (($session['id']??null)!==$id) return;
            foreach ($session['names'] as $name) $this->write(self::fileName($name),'',0644);
        });
    }

    public function retire(string $id):void
    {
        if (!$this->directory(false)) return;
        $this->locking(function()use($id):void {
            $session=$this->session();
            if (($session['id']??null)!==$id) return;
            foreach ($session['names'] as $name) $this->write(self::fileName($name),'',0644);
            if (!unlink($this->root.'/session'))throw new RuntimeException('write_failed');
        });
    }

    /** Only complete, correlated A/AAAA answers create input for the exact hostname branch. */
    public static function responseLeases(array $answer, string $type, float $started): ?array
    {
        if (!in_array($type,['A','AAAA'],true) || !is_finite($started) || $started<0 ||
            ($answer['truncated']??null)!==false || !is_array($answer['answers']??null)) return null;
        if (($answer['ok']??null)===false && $answer['answers']===[] &&
            ((($answer['rcode']??null)===0 && ($answer['reason']??null)==='no_address') ||
                ($answer['rcode']??null)===3)) return [];
        $addresses=$answer['answers'];
        $ttls=$answer['answer_ttl_s']??null;
        if (($answer['ok']??null)!==true || ($answer['rcode']??null)!==0 ||
            !array_is_list($addresses) || !$addresses || count($addresses)>64 ||
            !is_array($ttls) || !array_is_list($ttls) || count($addresses)!==count($ttls)) return null;
        $result=[];
        foreach ($addresses as $index=>$ip) {
            $ttl=$ttls[$index];
            if (!is_string($ip) || !is_int($ttl) || $ttl<0 || $ttl>2147483647) return null;
            // Entware does not load the optional Filter extension in this worker.
            $key=NfqwsIpHealthStore::publicIp($ip);
            if ($key===null) continue;
            $packed=inet_pton($key);
            if (strlen($packed)!==($type==='A'?4:16) ||
                ($type==='A' && str_starts_with($packed,"\xc0\x58\x63"))) continue;
            $until=$started+min($ttl,self::MAX_TTL);
            $result[$key]=min($result[$key]??$until,$until);
        }
        return $result;
    }

    private function probePath(): ?string
    {
        $root='/opt/lib/nfqws2-asus/smartdns';
        foreach (['tools.json','dns-probe'] as $name) {
            $entry=@lstat($root.'/'.$name);
            if (!$entry || ($entry['mode']&0170000)!==0100000 || ($entry['mode']&0022)!==0 ||
                $entry['uid']!==0 || $entry['nlink']!==1 || $entry['size']>262144) return null;
        }
        $tools=json_decode(file_get_contents($root.'/tools.json'),true,8,JSON_THROW_ON_ERROR);
        $probe=$root.'/dns-probe';
        return ($tools['dns_probe_ttl']??null)===true && is_string($tools['dns_probe_sha256']??null) &&
            hash_equals($tools['dns_probe_sha256'],hash_file('sha256',$probe)) ? $probe : null;
    }

    private static function now(): float
    {
        $t=hrtime();
        return $t[0]+$t[1]/1e9;
    }

    /** Bound concurrent probes and all process/pipe lifetimes to one short batch. */
    private function queryBatch(?string $probe, string $port, array $queries): array
    {
        if ($probe===null) {
            require_once __DIR__.'/openwrt-dns-probe.php';
            $responses=NfqwsOpenWrtDnsProbe::queryLocalBatch((int)$port,$queries);
            $results=[];
            foreach ($responses as $index=>$response) {
                $results[]=$response===null?null:self::responseLeases($response['answer'],$queries[$index][1],$response['started']);
            }
            return $results;
        }
        $active=[];
        $results=array_fill(0,count($queries),null);
        try {
            foreach ($queries as $index=>[$name,$type]) {
                $command=[$probe,'127.0.0.1',$port,$name,$type,'tcp','350','ttl'];
                $started=self::now();
                $proc=proc_open($command,[['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes);
                if (!is_resource($proc)) continue;
                $active[$index]=['proc'=>$proc,'pipe'=>$pipes[1],'started'=>$started,'buffer'=>'','type'=>$type];
                stream_set_blocking($pipes[1],false);
            }
            while ($active) {
                foreach ($active as $index=>&$query) {
                    $chunk=stream_get_contents($query['pipe'],4097-strlen($query['buffer']));
                    if (is_string($chunk)) $query['buffer'].=$chunk;
                    $valid=is_string($chunk) && strlen($query['buffer'])<=4096;
                    if ($valid && !feof($query['pipe']) && self::now()<$query['started']+0.5) continue;
                    if ($valid && feof($query['pipe'])) {
                        try {
                            $decoded=json_decode($query['buffer'],true,8,JSON_THROW_ON_ERROR);
                            if (is_array($decoded)) $results[$index]=self::responseLeases($decoded,$query['type'],$query['started']);
                        } catch (JsonException $e) { /* Unusable response: keep only any unexpired lease. */ }
                    }
                    self::closeQuery($query);
                    unset($active[$index]);
                }
                unset($query);
                if ($active) usleep(10000);
            }
        } finally {
            foreach ($active as $query) self::closeQuery($query);
        }
        return $results;
    }

    private static function closeQuery(array $query): void
    {
        fclose($query['pipe']);
        if (proc_get_status($query['proc'])['running']) proc_terminate($query['proc'],9);
        proc_close($query['proc']);
    }

    /** Earliest due work first, including unobserved names. Short TTLs cannot monopolize the worker. */
    private function dueQueries(array $session, float $now): array
    {
        $pending=[];
        foreach ($session['names'] as $name) foreach ($session['ipv6']?['A','AAAA']:['A'] as $type) {
            $due=$this->due[$name][$type]??0;
            if ($due<=$now) $pending[]=[$name,$type,$due];
        }
        usort($pending,static fn(array $a,array $b):int=>$a[2]<=>$b[2]);
        return array_map(static fn(array $query):array=>[$query[0],$query[1]],array_slice($pending,0,self::MAX_IN_FLIGHT));
    }

    private function nextObservation(array $session, array $binding, ?string $probe): bool
    {
        $queries=$this->dueQueries($session,self::now());
        if (!$queries) return false;
        $results=$this->queryBatch($probe,$binding['port'],$queries);
        $now=self::now();
        foreach ($queries as $index=>[$name,$type]) {
            $result=$results[$index];
            if ($result!==null) $this->leases[$name][$type]=$result;
            $lifetimes=$result ? array_filter($result,fn(float $at):bool=>$at>$now) : [];
            $this->due[$name][$type]=$now+($lifetimes?max(0.5,min(30,(min($lifetimes)-$now)/2)):5);
        }
        return true;
    }

    private function publish(array $session): void
    {
        $now=self::now();
        foreach ($session['names'] as $name) {
            $addresses=[];
            foreach ($this->leases[$name]??[] as $records) {
                foreach ($records as $ip=>$until) if ($until>$now) $addresses[$ip]=true;
            }
            $addresses=array_keys($addresses);
            sort($addresses,SORT_STRING);
            $this->write(self::fileName($name),$addresses?implode("\n",$addresses)."\n":'',0644);
        }
    }

    public function watch(string $id, int $corePid): void
    {
        if (!$this->directory(false) || $corePid<2) return;
        $identity=AsusDpiRuntime::identity($corePid);
        $asus=NfqwsPlatform::current()==='asus-entware';
        $probe=$asus?$this->probePath():null;
        if ($identity===null || ($asus&&$probe===null)) return;
        $config=NfqwsPlatform::settings()['config'].'/nfqws2.conf';
        $lastKey=null;
        try {
            while (AsusDpiRuntime::identity($corePid)===$identity) {
                $session=$this->locking(fn()=>$this->session());
                if (($session['id']??null)!==$id) return;
                $selected=$this->selection();
                $current=@hash_file('sha256',$config);
                $binding=$selected===$session['selection'] && $current===$selected['config_hash']
                    ? $this->binding() : null;
                $key=(($binding['hash']??null)===($selected['profile_hash']??null))?($binding['key']??null):null;
                if ($lastKey!==$key || $key===null) {$this->leases=[];$this->due=[];$lastKey=$key;}
                $observed=$key!==null && $this->nextObservation($session,$binding,$probe);
                $this->locking(function()use($session,$key,$config):void {
                    if ($this->session()!==$session) return;
                    $verified=$key===null?null:$this->binding();
                    if (($verified['key']??null)!==$key || $this->selection()!==$session['selection'] ||
                        @hash_file('sha256',$config)!==$session['selection']['config_hash']) {
                        $this->leases=[];$this->due=[];
                    }
                    $this->publish($session);
                });
                usleep($observed?250000:500000);
            }
        } finally {
            $this->clear($id);
        }
    }
}
