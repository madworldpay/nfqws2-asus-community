<?php
require_once __DIR__.'/update-guard.php';
require_once __DIR__.'/dpi-runtime.php';

/** Serializes local Entware MTProto maintenance. */
final class AsusMtprotoInstall
{
    private AsusUpdateStore $store;
    private const PROGRAM='/opt/lib/nfqws2-asus/mtproto/install.sh';
    private const CONTROLLER='/opt/lib/nfqws2-asus/mtproto/control.py';
    private const ACTIONS=[
        'mtprotoinstall'=>'install',
        'mtprotoinstallupdate'=>'update',
        'mtprotoinstallrollback'=>'rollback',
    ];
    public function __construct(?AsusUpdateStore $store=null)
    {
        if (!in_array(NfqwsPlatform::current(),['asus-entware','keenetic-entware'],true)) throw new RuntimeException('unsupported_runtime');
        $this->store=$store??new AsusUpdateStore(AsusDpiStore::optPath('/var/lib/nfqws2-asus/mtproto-installer'));
    }
    public static function supportedEntware(string $arch, string $machine, int $word, bool $little): bool
    {
        return ($arch === 'aarch64-3.10' && $machine === 'aarch64' && $word === 8 && $little)
            || ($arch === 'mipsel-3.4' && in_array($machine,['mips','mipsel'],true) && $word === 4 && $little);
    }
    private static function checkTarget(): void
    {
        if (NfqwsPlatform::current() !== 'keenetic-entware') return;
        require_once __DIR__.'/entware-package.php';
        $panel = NfqwsEntwarePackage::installed('nfqws2-keenetic-community');
        if (!self::supportedEntware($panel['architecture'] ?? '', php_uname('m'), PHP_INT_SIZE,
            pack('L',1) === "\x01\x00\x00\x00")) throw new RuntimeException('unsupported_runtime');
    }
    public static function validate(array $post): void
    {
        $fields=match($post['cmd']??'') {
            'mtprotoinstall'=>['cmd','csrf_token','request_id','port','secret'],
            'mtprotoinstallupdate'=>['cmd','csrf_token','request_id'],
            'mtprotoinstallrollback'=>['cmd','csrf_token','request_id','rollback_id'],
            'mtprotoinstallstatus'=>['cmd','csrf_token'],
            'mtprotoinstalllink'=>['cmd','csrf_token','request_id'],
            default=>throw new RuntimeException('invalid_request')
        };
        $keys=array_keys($post);sort($keys);sort($fields);
        if($keys!==$fields)throw new RuntimeException('invalid_request');
        foreach($post as $value)if(!is_string($value))throw new RuntimeException('invalid_request');
        if(isset($post['request_id'])&&!preg_match('/^[a-f0-9]{32}$/D',$post['request_id']))throw new RuntimeException('invalid_request');
        if(isset($post['rollback_id'])&&!preg_match('/^[a-f0-9]{32}$/D',$post['rollback_id']))throw new RuntimeException('invalid_request');
        if(isset($post['port'])&&(!preg_match('/^[1-9][0-9]{3,4}$/D',$post['port'])||(int)$post['port']<1024||
            (int)$post['port']>65535||!preg_match('/^dd[a-f0-9]{32}$/D',$post['secret'])))throw new RuntimeException('invalid_request');
    }
    private function save(array $job): void
    {
        $this->store->writeFile('install.json',json_encode($job,JSON_THROW_ON_ERROR));
    }
    private function read(): ?array
    {
        $raw=$this->store->readFile('install.json',2048);
        return $raw===null ? null : json_decode($raw,true,8,JSON_THROW_ON_ERROR);
    }
    private function current(): ?array
    {
        $job=$this->read();
        if(!$job||!in_array($job['state'],['queued','running'],true))return $job;
        if($job['boot']===AsusUpdateStore::boot()) {
            if($job['state']==='queued'&&AsusUpdateStore::uptime()-$job['since']<15)return $job;
            try { $probe=$this->store->lease('apply.lock'); fclose($probe); }
            catch(RuntimeException $e){if($e->getMessage()==='busy')return $job;throw $e;}
        }
        unset($job['key']);$job['state']='failed';$job['code']='interrupted';$this->save($job);return $job;
    }
    private static function summary(?array $job): ?array
    {
        return $job===null?null:array_intersect_key($job,array_flip(['id','action','state','code','port']));
    }
    private static function maintenance(?array $job): array
    {
        $status=['managed'=>false,'rollback_id'=>null,'recovery_pending'=>false];
        if (in_array($job['state']??null,['queued','running'],true)) {
            $status['managed']=($job['action']??'install')!=='install';
            return $status;
        }
        if (!is_executable('/opt/bin/python3') || !is_file(self::CONTROLLER) ||
            !is_file('/opt/share/nfqws-mtproto/run.py') || !is_file('/opt/etc/init.d/S98nfqws-mtproto')) return $status;
        $result=NfqwsPlatform::run(['/opt/bin/python3','-B',self::CONTROLLER,'status'],5,[],1024);
        $value=json_decode(implode("\n",$result['output']),true);
        if ($result['status']!==0 || !is_array($value) || count($value)!==3 ||
            !is_bool($value['managed']??null) || !is_bool($value['recovery_pending']??null) ||
            !array_key_exists('rollback_id',$value)) return $status;
        $id=$value['rollback_id'];
        if ($id!==null && (!$value['managed'] || $value['recovery_pending'] ||
            !is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id))) return $status;
        return $value;
    }
    private static function sameRequest(array $job,array $post,string $action): bool
    {
        if (($job['action']??'install')!==$action) return false;
        if ($action==='install') {
            return ($job['port']??null)===(int)$post['port'] &&
                is_string($job['key_hash']??null) && hash_equals($job['key_hash'],hash('sha256',substr($post['secret'],2)));
        }
        return $action!=='rollback' || ($job['rollback_id']??null)===$post['rollback_id'];
    }
    public function dispatch(array $post): array
    {
        self::validate($post);
        $response=$this->store->withRetryLock(function()use($post){
            $job=$this->current();
            if($post['cmd']==='mtprotoinstallstatus')return ['job'=>self::summary($job)];
            $id=$post['request_id'];
            if($post['cmd']==='mtprotoinstalllink') {
                if(($job['id']??null)!==$id||$job['state']!=='completed'||($job['action']??'install')!=='install')
                    throw new RuntimeException('link_unavailable');
                return $this->connection($job);
            }
            $action=self::ACTIONS[$post['cmd']];
            if(($job['id']??null)===$id) {
                if(!self::sameRequest($job,$post,$action))throw new RuntimeException('request_conflict');
                return ['job'=>self::summary($job)];
            }
            if(in_array($job['state']??null,['queued','running'],true))throw new RuntimeException('busy');
            if ($action !== 'rollback') self::checkTarget();
            if(!is_executable('/opt/bin/opkg')||!is_executable(self::PROGRAM)||
                !is_executable('/opt/bin/php-cgi')||!is_executable(AsusDpiRuntime::busybox()))throw new RuntimeException('unsupported_runtime');
            $job=['id'=>$id,'state'=>'queued','code'=>null,
                'boot'=>AsusUpdateStore::boot(),'since'=>AsusUpdateStore::uptime()];
            if ($action==='install') {
                foreach(['/opt/share/nfqws-mtproto','/opt/etc/init.d/S98nfqws-mtproto'] as $path) {
                    if(file_exists($path)||is_link($path))throw new RuntimeException('already_installed');
                }
                $key=substr($post['secret'],2);
                $job+=['port'=>(int)$post['port'],'key'=>$key,'key_hash'=>hash('sha256',$key)];
            } else {
                if (!is_executable('/opt/bin/python3') || !is_file(self::CONTROLLER))
                    throw new RuntimeException('unsupported_runtime');
                $job['action']=$action;
                if ($action==='rollback') $job['rollback_id']=$post['rollback_id'];
            }
            $available=$this->store->lease('apply.lock');
            try {$this->save($job);}finally {fclose($available);}
            try {
                $bb=AsusDpiRuntime::busybox();
                $command=[$bb,'start-stop-daemon','-S','-b','-p',$this->store->path('launch.pid'),'-x','/opt/bin/php-cgi','--',
                    '-d','register_argc_argv=1','-q','-f','/opt/lib/nfqws2-asus/mtproto/worker.php','--',$id];
                $process=proc_open($command,[['file','/dev/null','r'],['file','/dev/null','a'],['file','/dev/null','a']],$pipes,
                    '/', ['PATH'=>'/opt/bin:/usr/bin:/bin','LANG'=>'C']);
                if(!is_resource($process)||proc_close($process)!==0)throw new RuntimeException('launch_failed');
            } catch(Throwable $e) {
                unset($job['key']);$job['state']='failed';$job['code']='launch_failed';$this->save($job);
            }
            return ['job'=>self::summary($job)];
        });
        return array_key_exists('job',$response)?$response+self::maintenance($response['job']):$response;
    }
    private function connection(array $job): array
    {
        $path=AsusUpdateStore::installed('share/nfqws-mtproto/config.json');
        AsusUpdateStore::noLinks($path);$s=@lstat($path);
        if(!$s||$s['uid']!==0||($s['mode']&0177777)!==0100600||$s['nlink']!==1||$s['size']>1024)throw new RuntimeException('link_unavailable');
        $f=@fopen($path,'rb');if(!$f)throw new RuntimeException('link_unavailable');
        try {
            $a=fstat($f);if($a['dev']!==$s['dev']||$a['ino']!==$s['ino'])throw new RuntimeException('link_unavailable');
            $config=json_decode((string)stream_get_contents($f,1025),true);
        } finally {fclose($f);}
        if(($config['port']??null)!==$job['port']||!is_string($config['secret']??null)||
            !hash_equals($job['key_hash'],hash('sha256',$config['secret'])))throw new RuntimeException('link_unavailable');
        return ['port'=>$job['port'],'secret'=>'dd'.$config['secret']];
    }
    public function work(string $id): void
    {
        $owner=$this->store->lease('apply.lock');
        try {
            [$input,$arguments]=$this->store->withRetryLock(function()use($id){
                $job=$this->read();
                if(($job['id']??null)!==$id||$job['state']!=='queued'||$job['boot']!==AsusUpdateStore::boot())throw new RuntimeException('interrupted');
                $action=$job['action']??'install';
                if(!in_array($action,self::ACTIONS,true))throw new RuntimeException('invalid_state');
                $arguments=[$action];
                $input='';
                if ($action==='install') {
                    $input=$job['port']."\n".$job['key']."\n";
                    unset($job['key']);
                } elseif ($action==='rollback') {
                    $receipt=$job['rollback_id']??null;
                    if(!is_string($receipt)||!preg_match('/^[a-f0-9]{32}$/D',$receipt))throw new RuntimeException('invalid_state');
                    $arguments[]=$receipt;
                }
                $job['state']='running';$this->save($job);return [$input,$arguments];
            });
            $code='install_failed';
            try {
                $code=self::runProgram($arguments,$input,$owner);
            } catch(Throwable $e) {
                if(in_array($e->getMessage(),['busy','launch_failed','recovery_required'],true))$code=$e->getMessage();
            }
            $this->store->withRetryLock(function()use($id,$code){
                $job=$this->read();
                if(($job['id']??null)!==$id||$job['state']!=='running')throw new RuntimeException('invalid_state');
                $job['state']=in_array($code,[null,'unchanged','recovered'],true)?'completed':'failed';
                $job['code']=$code;$this->save($job);
            });
        } finally {fclose($owner);}
    }
    /** The SSH command uses the same trusted program and leases as the web worker. */
    public function command(array $arguments): ?string
    {
        $action=$arguments[0]??null;
        if ($action === 'update') self::checkTarget();
        if ($arguments!==['update'] && ($action!=='rollback' || count($arguments)!==2 ||
            !is_string($arguments[1]??null) || !preg_match('/^[a-f0-9]{32}$/D',$arguments[1])))
            throw new RuntimeException('invalid_request');
        $this->store->withRetryLock(fn()=>$this->current());
        $owner=$this->store->lease('apply.lock');
        try {
            $this->store->withRetryLock(function(){
                if(in_array($this->read()['state']??null,['queued','running'],true))throw new RuntimeException('busy');
            });
            return self::runProgram($arguments,'',$owner);
        } finally {fclose($owner);}
    }
    private static function runProgram(array $arguments,string $input,$owner): ?string
    {
        $lease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
        try {
            $bb=AsusDpiRuntime::busybox();
            // The fixed shell parent holds both leases; the daemon inherits neither.
            $p=proc_open([$bb,'sh','-c','shell=$1; shift; "$shell" sh "$@" 3>&- 4>&-; rc=$?; exit "$rc"',
                'mtproto',$bb,self::PROGRAM,...$arguments],
                [0=>['pipe','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a'],3=>$owner,4=>$lease],$pipes,
                '/',['PATH'=>'/opt/bin:/opt/sbin:/usr/bin:/bin','LANG'=>'C','HOME'=>'/']);
            if(!is_resource($p))throw new RuntimeException('launch_failed');
            $written=fwrite($pipes[0],$input);fclose($pipes[0]);$exit=proc_close($p);
            if($written!==strlen($input))return 'install_failed';
            return match($exit) {
                0=>null,18=>'already_installed',19=>'telegram_unreachable',20=>'unchanged',21=>'not_managed',
                22=>'rollback_unavailable',23=>'recovery_required',24=>'service_unavailable',
                25=>'update_unsupported',26=>'busy',27=>'recovered',default=>'install_failed',
            };
        } finally {fclose($lease);}
    }
}
