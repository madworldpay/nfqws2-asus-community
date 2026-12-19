<?php
declare(strict_types=1);
require_once __DIR__.'/smartdns-config-api.php';
require_once __DIR__.'/smartdns-candidate.php';
require_once __DIR__.'/update-guard.php';
require_once __DIR__.'/smartdns-link-runtime.php';

/** Manage the companion resolver on loopback. KeeneticOS owns the LAN DNS settings. */
final class NfqwsKeeneticSmartDns
{
    private const PORT=6054;
    private const CONFIG='keenetic-runtime.conf';
    private const PID='keenetic-runtime.pid';

    private static function process(?string $dir,?array $verified=null): ?array
    {
        if ($dir===null) return null;
        $file=$dir.'/'.self::PID;
        clearstatcache(true,$file);
        $s=@lstat($file);
        if (!$s) return null;
        if (($s['mode']&0170000)!==0100000 || $s['nlink']!==1 || $s['uid']!==0 || $s['size']>32)
            throw new RuntimeException('invalid_state');
        $raw=trim((string)file_get_contents($file));
        if (!preg_match('/^[1-9][0-9]{0,8}$/D',$raw)) return null;
        $identity=AsusDpiRuntime::identity((int)$raw);
        if ($identity===null) return null;
        if ($identity===$verified) {
            // The link worker has already verified the full bundle for this
            // exact process. Do not rehash several megabytes on every poll.
            $bundle=dirname($identity['exe']);
            $pointer=dirname($bundle).'/current';
            if (!is_link($pointer)||readlink($pointer)!==basename($bundle)) return null;
        } else $bundle=(new AsusSmartDnsInstaller())->binaryDirectory();
        $args=explode("\0",(string)@file_get_contents('/proc/'.$raw.'/cmdline',false,null,0,2048));
        if ($identity['exe']!==realpath($bundle.'/smartdns') ||
            !in_array($dir.'/'.self::CONFIG,$args,true) || !in_array($file,$args,true)) return null;
        return $identity;
    }

    private static function matchesConfig(string $dir,string $expected):bool
    {
        $file=$dir.'/'.self::CONFIG;
        clearstatcache(true,$file);$stat=@lstat($file);
        return $stat!==false&&($stat['mode']&0177777)===0100600&&$stat['uid']===0&&$stat['nlink']===1&&
            $stat['size']===strlen($expected)&&hash_equals(hash('sha256',$expected),(string)@hash_file('sha256',$file));
    }

    /** Identify the explicitly enabled companion and the config it was started with. */
    public static function linkBinding(AsusSmartDnsStore $store): ?array
    {
        static $verified=null;
        $profile=$store->keeneticProfile();$dir=$store->directory();
        if ($profile===null||$dir===null) {$verified=null;return null;}
        $process=self::process($dir,$verified);
        if ($process===null||!AsusSmartDnsCandidate::ownsPorts($process['pid'],self::PORT)) {
            $verified=null;return null;
        }
        $verified=$process;
        if (!self::matchesConfig($dir,AsusSmartDnsProfile::render($profile,self::PORT)['config'])||
            $store->keeneticProfile()!==$profile||AsusDpiRuntime::identity($process['pid'])!==$process) return null;
        $hash=AsusSmartDnsProfile::hash($profile);
        return ['key'=>hash('sha256',json_encode([$process,$hash],JSON_THROW_ON_ERROR)),
            'hash'=>$hash,'profile'=>$profile,'port'=>(string)self::PORT];
    }

    private static function runtime(?string $dir): string
    {
        $process=self::process($dir);
        if ($process!==null)
            return AsusSmartDnsCandidate::ownsPorts($process['pid'],self::PORT) ? 'running' : 'unknown';
        $scan=(new AsusReportIO())->dnsProcesses();
        if (in_array('smartdns',$scan['names'],true)) return 'external';
        return $scan['state']==='available' ? 'stopped' : 'unknown';
    }

    private static function view(AsusSmartDnsStore $store): array
    {
        $draft=$store->draft();
        $enabled=$store->keeneticProfile();
        $view=['status'=>$store->status(),'draft'=>$draft,'active_profile'=>$enabled,
            'draft_hash'=>$draft===null ? null : AsusSmartDnsProfile::hash($draft),
            'keenetic_profile_hash'=>$enabled===null ? null : AsusSmartDnsProfile::hash($enabled),
            'keenetic_runtime'=>self::runtime($store->directory())];
        try {$view['layout']=$store->layout();}catch(RuntimeException $e) {}
        if (NfqwsSmartDnsLinkRuntime::supported()) $view['smartdns_link_supported']=true;
        if (function_exists('proc_open')) $view['ipv6_status_supported']=true;
        return $view;
    }

    private static function stopProcess(string $dir): void
    {
        $process=self::process($dir);
        if ($process===null) return;
        if (AsusDpiRuntime::identity($process['pid'])!==$process) throw new RuntimeException('stale_state');
        NfqwsPlatform::run([NfqwsPlatform::busybox(),'kill','-TERM',(string)$process['pid']],2);
        for ($i=0;$i<40;$i++) {
            if (AsusDpiRuntime::identity($process['pid'])!==$process) return;
            usleep(100000);
        }
        throw new RuntimeException('runtime_stop_failed');
    }

    private static function startProcess(AsusSmartDnsStore $store,array $profile,bool $respectTtl=true): void
    {
        $dir=$store->directory(true);
        $config=AsusSmartDnsProfile::render($profile,self::PORT,$respectTtl)['config'];
        $state=self::runtime($dir);
        if ($state==='running' && self::matchesConfig($dir,$config)) return;
        if ($state!=='stopped') throw new RuntimeException('busy');
        $bundle=(new AsusSmartDnsInstaller())->binaryDirectory();
        $path=$dir.'/'.self::CONFIG;
        $tmp=$path.'.'.bin2hex(random_bytes(8));
        $mask=umask(0077);
        try {
            if (file_put_contents($tmp,$config)!==strlen($config) || !rename($tmp,$path))
                throw new RuntimeException('storage_unavailable');
        } finally {umask($mask); if (is_file($tmp)) unlink($tmp);}
        // The upstream binary loads its own relative musl interpreter from the bundle.
        $result=NfqwsPlatform::run([NfqwsPlatform::busybox(),'sh','-c',
            'cd "$1" && exec ./smartdns -c "$2" -p "$3" </dev/null >/dev/null 2>&1',
            'smartdns',$bundle,$path,$dir.'/'.self::PID],6);
        for ($i=0;$i<35;$i++) {
            $process=self::process($dir);
            if ($process!==null && AsusSmartDnsCandidate::ownsPorts($process['pid'],self::PORT)) return;
            if ($result['status']!==0) break;
            usleep(100000);
        }
        self::stopProcess($dir);
        throw new RuntimeException('launch_failed');
    }

    /** Only an opt-in link needs to replace an older, still working config. */
    private static function enableTtlPolicy(AsusSmartDnsStore $store,array $profile):void
    {
        $dir=$store->directory();
        if ($dir===null||self::runtime($dir)!=='running')throw new RuntimeException('stale_state');
        if (self::matchesConfig($dir,AsusSmartDnsProfile::render($profile,self::PORT)['config']))return;
        if (!self::matchesConfig($dir,AsusSmartDnsProfile::render($profile,self::PORT,false)['config']))
            throw new RuntimeException('stale_state');
        self::stopProcess($dir);
        try {self::startProcess($store,$profile);}
        catch(Throwable $error) {
            try {self::startProcess($store,$profile,false);}
            catch(Throwable $restore) {throw new RuntimeException('runtime_stop_failed');}
            throw $error;
        }
    }

    private static function write(callable $work): mixed
    {
        $lease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
        try {
            $tx=new AsusImportTransaction();
            return $tx->writer(function () use ($tx,$work) {$tx->recover(); return $work();});
        } finally {if (is_resource($lease)) {flock($lease,LOCK_UN);fclose($lease);}}
    }

    public static function dispatch(array $post,AsusSmartDnsStore $store): array
    {
        if ($post['cmd']==='smartdnsconfigstatus') return self::view($store);
        if (in_array($post['cmd'],['smartdnslinkstatus','smartdnslinksave'],true)&&
            !NfqwsSmartDnsLinkRuntime::supported()) throw new RuntimeException('unsupported_runtime');
        if ($post['cmd']==='smartdnslinkstatus') return NfqwsSmartDnsLinkRuntime::create($store)->state();
        return self::write(function () use ($post,$store) {
            switch ($post['cmd']) {
                case 'smartdnsdraft':
                    return ['profile_hash'=>$store->saveDraft(AsusSmartDnsConfigApi::profile($post['profile']))];
                case 'smartdnslayout':
                    return ['layout'=>$store->saveLayout(AsusSmartDnsConfigApi::layout($post['layout']))];
                case 'smartdnslinksave':
                    $link=NfqwsSmartDnsLinkRuntime::create($store);
                    if ($post['group_id']!=='') {
                        $profile=$store->keeneticProfile();
                        if ($profile===null||!hash_equals(AsusSmartDnsProfile::hash($profile),$post['profile_hash']))
                            throw new RuntimeException('stale_state');
                        $link->checkedSelection($profile,$post['group_id'],$post['profile_hash']);
                        self::enableTtlPolicy($store,$profile);
                    }
                    $link->select($post['group_id']===''?null:$post['group_id'],$post['profile_hash']);
                    return $link->state();
                case 'smartdnskeeneticstart':
                    $profile=$store->draft();
                    if ($profile===null || !hash_equals(AsusSmartDnsProfile::hash($profile),$post['profile_hash']))
                        throw new RuntimeException('stale_draft');
                    self::startProcess($store,$profile);
                    try {$store->setKeeneticProfile($profile);}
                    catch (Throwable $e) {self::stopProcess($store->directory()); throw $e;}
                    break;
                case 'smartdnskeeneticstop':
                    $dir=$store->directory();
                    if ($dir!==null) self::stopProcess($dir);
                    $store->setKeeneticProfile(null);
                    break;
                default: throw new RuntimeException('unsupported_runtime');
            }
            return self::view($store);
        });
    }

    public static function boot(string $action): void
    {
        if (NfqwsPlatform::current()!=='keenetic-entware' || !in_array($action,['start','stop'],true))
            throw new RuntimeException('unsupported_runtime');
        $store=new AsusSmartDnsStore();
        if ($store->keeneticProfile()===null) return;
        self::write(function () use ($store,$action) {
            $profile=$store->keeneticProfile();
            if ($profile===null) return;
            if ($action==='start') self::startProcess($store,$profile);
            else self::stopProcess($store->directory());
        });
    }
}

if (isset($argv[0],$argv[1]) && empty($_SERVER['REQUEST_METHOD']) &&
    realpath($argv[0])===__FILE__) {
    try {NfqwsKeeneticSmartDns::boot($argv[1]);}
    catch (Throwable $e) {error_log('Keenetic SmartDNS: '.$e->getMessage());exit(1);}
}
