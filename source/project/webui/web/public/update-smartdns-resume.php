<?php
/** Root updater only. Caller holds the exclusive apply lease throughout. */
final class AsusUpdateSmartDnsResume
{
    public const DISPATCH_ENV='NFQWS2_SMARTDNS_UPDATE_DISPATCH';

    public static function reportingContext(string $opt,int $owner): array
    {
        require_once __DIR__.'/smartdns-store.php';
        $intent=(new AsusSmartDnsStore($opt.'/etc/nfqws-asus-web/smartdns',$owner))->intent();
        return $intent===null?[]:[
            'boot'=>AsusUpdateStore::boot(),
            'started_uptime'=>AsusUpdateStore::uptime(),
            'intent_receipt'=>AsusSmartDnsStore::resumeReceipt($intent),
        ];
    }

    public static function reportingState(array $record,string $boot,float $uptime,?string $id=null): ?string
    {
        if (($record['state']??null)==='bound') {
            if ($id===null || !self::boundRecord($record,$id)) return null;
            if ($record['boot']!==$boot) return $record['outcome']??'unconfirmed';
            if ($record['started_uptime']>$uptime || ($record['finished_uptime']??0)>$uptime) return null;
            return $record['outcome']??($uptime-$record['started_uptime']<180?'pending':'unconfirmed');
        }
        $started=$record['started_uptime']??null;
        if (($record['boot']??null)!==$boot || !is_numeric($started) || $started>$uptime) return null;
        if (($record['state']??null)==='failed') return 'failed';
        // The legacy queue has no operation token. A later boot runner can
        // legitimately use its same saved consent and overwrite the global report.
        return ($record['state']??null)==='queued'?'unconfirmed':null;
    }

    private static function clock(mixed $value): bool
    { return (is_float($value)||is_int($value)) && is_finite((float)$value) && $value>=0; }

    private static function boundRecord(array $record,string $id): bool
    {
        if (count($record)!==10 || ($record['schema']??null)!==2 || ($record['state']??null)!=='bound' ||
            ($record['id']??null)!==$id || !preg_match('/^[a-f0-9]{32}$/D',$id) ||
            !is_string($record['dispatch_id']??null) || !preg_match('/^[a-f0-9]{32}$/D',$record['dispatch_id']) ||
            !is_string($record['boot']??null) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$record['boot']) ||
            !is_string($record['intent_receipt']??null) || !preg_match('/^[a-f0-9]{64}$/D',$record['intent_receipt']) ||
            !is_string($record['installed_version']??null) || !preg_match('/^[0-9][a-zA-Z0-9+._~-]{0,63}$/D',$record['installed_version']) ||
            !self::clock($record['started_uptime']??null) || !array_key_exists('outcome',$record) ||
            !array_key_exists('finished_uptime',$record)) return false;
        return $record['outcome']===null?$record['finished_uptime']===null:
            in_array($record['outcome'],['restored','failed'],true) && self::clock($record['finished_uptime']) &&
            $record['finished_uptime']>=$record['started_uptime'];
    }

    private static function dispatchFile(string $id): string { return 'operations/'.$id.'/dns-resume.json'; }

    private static function readDispatch(AsusUpdateStore $store,string $id): ?array
    {
        $raw=$store->readFile(self::dispatchFile($id),2048);
        $record=$raw===null?null:json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        return is_array($record)&&self::boundRecord($record,$id)?$record:null;
    }

    /** Called with the update's exclusive apply and operation locks held. */
    public static function prepareDispatch(AsusUpdateStore $store,string $id,string $version,array $context): ?array
    {
        $record=['schema'=>2,'state'=>'bound','id'=>$id,'dispatch_id'=>bin2hex(random_bytes(16)),
            'boot'=>$context['boot']??null,'started_uptime'=>$context['started_uptime']??null,'intent_receipt'=>$context['intent_receipt']??null,
            'installed_version'=>$version,'outcome'=>null,'finished_uptime'=>null];
        if (!self::boundRecord($record,$id) || $store->readFile(self::dispatchFile($id),2048)!==null) return null;
        $store->writeFile(self::dispatchFile($id),json_encode($record,JSON_THROW_ON_ERROR));
        // JSON can encode integral uptimes without a fractional component.
        return self::readDispatch($store,$id);
    }

    /** Called only by the boot CLI under the existing apply and resume leases. */
    public static function acceptDispatch(AsusUpdateStore $store,AsusUpdateGuard $guard,string $proof,string $intent,?AsusUpdatePrepare $installed=null): ?array
    {
        if (!preg_match('/^([a-f0-9]{32}):([a-f0-9]{32})$/D',$proof,$match)) return null;
        [,$id,$dispatch]=$match;$record=self::readDispatch($store,$id);$boot=AsusUpdateStore::boot();
        if ($record===null || $record['outcome']!==null || $record['boot']!==$boot ||
            $record['started_uptime']>AsusUpdateStore::uptime() || !hash_equals($record['dispatch_id'],$dispatch) ||
            !hash_equals($record['intent_receipt'],$intent)) return null;
        $job=$store->readOperation($id);
        if (($job['boot_id']??null)!==$boot || ($job['installed_version']??null)!==$record['installed_version'] ||
            ($job['settings_verified']??null)!==true || ($job['phase']??null)!=='finished' ||
            !in_array($job['state']??null,['succeeded','failed'],true)) return null;
        // A detached child may be scheduled after a different update, even
        // when firmware boot and saved DNS consent have not changed.
        $ticket=$guard->diagnostic($id);
        if (($ticket['phase']??null)!=='finished' || ($ticket['operation_matches']??false)!==true ||
            ($ticket['boot_matches']??false)!==true || ($ticket['worker_alive']??true) || ($ticket['installer_alive']??true)) return null;
        require_once __DIR__.'/update-prepare.php';
        $environment=($installed??new AsusUpdatePrepare($store))->rollbackEnvironment();
        $package=AsusUpdatePackage::database($environment['status'],true)['nfqws2-asus']??[];
        return ($package['Version']??null)===$record['installed_version'] &&
            preg_match('/^install (?:ok|user) installed$/D',$package['Status']??'')===1?$record:null;
    }

    /** A detached boot runner can only finish its still-current pending record. */
    public static function finishDispatch(AsusUpdateStore $store,array $binding,string $outcome): bool
    {
        $id=$binding['id']??null;
        if (!is_string($id) || !self::boundRecord($binding,$id)) return false;
        return $store->withOperationLock($id,fn()=>self::finishLocked($store,$binding,$outcome));
    }

    /** The updater already holds the operation lock when launch fails. */
    public static function failDispatchLaunch(AsusUpdateStore $store,array $binding): void
    { self::finishLocked($store,$binding,'failed'); }

    private static function finishLocked(AsusUpdateStore $store,array $binding,string $outcome): bool
    {
        $id=$binding['id'];$now=AsusUpdateStore::uptime();
        if (!self::boundRecord($binding,$id) || !in_array($outcome,['restored','failed'],true) || $binding['outcome']!==null ||
            $binding['boot']!==AsusUpdateStore::boot() || $now<$binding['started_uptime'] || self::readDispatch($store,$id)!==$binding) return false;
        $binding['outcome']=$outcome;$binding['finished_uptime']=$now;
        $store->writeFile(self::dispatchFile($id),json_encode($binding,JSON_THROW_ON_ERROR));
        return true;
    }

    /** Read only this operation's reporting record without taking the apply lease. */
    public static function report(AsusUpdateStore $store,string $id): ?string
    {
        try {
            $raw=$store->readFile('operations/'.$id.'/dns-resume.json',2048);
            if ($raw===null) return null;
            $record=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            if (!is_array($record) || !isset($record['started_uptime'])) return null;
            return self::reportingState($record,AsusUpdateStore::boot(),AsusUpdateStore::uptime(),$id);
        } catch (Throwable $error) {
            return null;
        }
    }

    private string $php;
    private string $script;
    private string $exe;
    private string $argv;
    private string $boot;
    private int $owner;
    private int $limit;
    private float $seconds;
    public function __construct(array $trusted=[])
    {
        $this->php=$trusted['php']??'/opt/bin/php-cgi';$this->script=$trusted['script']??'/opt/lib/nfqws2-asus/smartdns/control.php';
        $this->owner=$trusted['owner']??0;$this->limit=$trusted['max_processes']??4096;$this->seconds=$trusted['seconds']??4.0;
        $exe=realpath($this->php);
        if(!is_string($exe)||!is_executable($exe)||!is_int($this->owner)||$this->owner<0||!is_int($this->limit)||$this->limit<1||$this->limit>4096||$this->seconds<=0||$this->seconds>5||str_contains($this->php,"\0")||str_contains($this->script,"\0"))self::fail();
        $this->exe=$exe;$this->argv=implode("\0",[$this->php,'-n','-d','register_argc_argv=1','-q','-f',$this->script,'--','resume'])."\0";
        $this->boot=$this->boot();
    }
    private static function fail(): never {throw new RuntimeException('dns_resume_stop_failed');}
    private static function now(): float
    {
        // hrtime(true) is a float on ARM32. Keep deadlines in seconds so no
        // nanosecond timestamp or duration is coerced into a 32-bit integer.
        $time=hrtime();return (float)$time[0]+$time[1]/1.0e9;
    }
    private function boot(): string
    {
        $value=@file_get_contents('/proc/sys/kernel/random/boot_id',false,null,0,65);
        if(!is_string($value)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',trim($value)))self::fail();return trim($value);
    }
    private function identity(int $pid): ?array
    {
        if($pid<2||$pid===getmypid())return null;
        $base='/proc/'.$pid;
        // This exact CLI invocation excludes HTTP CGI workers and other PHP jobs.
        $argv=@file_get_contents($base.'/cmdline',false,null,0,strlen($this->argv)+1);
        if($argv!==$this->argv)return null;
        $status=@file_get_contents($base.'/status',false,null,0,8193);$stat=@file_get_contents($base.'/stat',false,null,0,4097);$exe=@readlink($base.'/exe');
        if(!is_string($status)||!is_string($stat)||!is_string($exe)){clearstatcache(true,$base);if(!is_dir($base))return null;self::fail();}
        if(strlen($status)>8192||strlen($stat)>4096||strlen($exe)>4096)self::fail();
        $uid=preg_quote((string)$this->owner,'/');
        if(!preg_match('/^Uid:\s+'.$uid.'\s+'.$uid.'\s+'.$uid.'\s+'.$uid.'\s*$/m',$status)||!in_array($exe,[$this->exe,$this->exe.' (deleted)'],true))return null;
        if(!preg_match('/^'.$pid.' \(.*\) (.*)$/sD',trim($stat),$match))self::fail();$fields=preg_split('/\s+/',trim($match[1]));
        if(in_array($fields[0]??'Z',['Z','X'],true))return null;
        if(!preg_match('/^[1-9][0-9]{0,19}$/D',$fields[19]??'')||$this->boot()!==$this->boot)self::fail();
        return ['pid'=>$pid,'start_ticks'=>$fields[19],'boot_id'=>$this->boot,'exe'=>$exe,'uid'=>$this->owner];
    }
    private function scan(float $deadline): array
    {
        $dir=@opendir('/proc');if(!$dir)self::fail();$processes=0;$entries=0;$matches=[];
        try{while(($name=readdir($dir))!==false){
            if(++$entries>$this->limit+512||self::now()>=$deadline)self::fail();
            if(!preg_match('/^[1-9][0-9]{0,9}$/D',$name))continue;
            if(++$processes>$this->limit)self::fail();$identity=$this->identity((int)$name);
            if($identity!==null){$matches[]=$identity;if(count($matches)>8)self::fail();}
        }}finally{closedir($dir);}return $matches;
    }
    private function terminate(array $identity,float $deadline): void
    {
        // Legacy kernels lack pidfd. Recheck the full identity immediately
        // before signalling; procfs plus kill cannot make that check atomic.
        if($this->identity($identity['pid'])!==$identity)return;
        $p=@proc_open(['/bin/kill','-TERM',(string)$identity['pid']],
            [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,'/',['PATH'=>'/usr/bin:/bin','LANG'=>'C']);
        if(!is_resource($p))self::fail();$exit=null;$end=min($deadline,self::now()+.5);
        try{do{$status=proc_get_status($p);if(!$status['running']){$exit=$status['exitcode'];break;}if(self::now()>=$end){proc_terminate($p,9);self::fail();}usleep(10000);}while(true);}
        finally{$closed=proc_close($p);if($exit===null||$exit<0)$exit=$closed;}
        if($exit!==0&&$this->identity($identity['pid'])===$identity)self::fail();
        while($this->identity($identity['pid'])===$identity){if(self::now()>=$deadline)self::fail();usleep(20000);}
    }
    public function quiesce(): array
    {
        $deadline=self::now()+$this->seconds;$matched=0;
        for($round=0;$round<3;$round++){
            $identities=$this->scan($deadline);if(!$identities)return ['matched'=>$matched,'stopped'=>$matched];
            $matched+=count($identities);if($matched>8)self::fail();
            foreach($identities as $identity)$this->terminate($identity,$deadline);
        }
        self::fail();
    }
}
