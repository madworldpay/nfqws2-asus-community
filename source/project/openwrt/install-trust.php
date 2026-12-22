<?php
/** Bootstrap-trusted key/discovery apply only to this transaction, never live files. */
final class NfqwsOpenWrtInstallTrust
{
    public static function stage(AsusUpdateStore $local,string $key,string $schema,string $discovery,string $installed='/usr/share/nfqws2-web',int $owner=0):array
    {
        $local->directory('coordinator');$app=$local->directory('coordinator/app');$resources=$local->directory('coordinator/resources');
        $files=glob($installed.'/*.php')?:[];
        if(!$files)throw new RuntimeException('runtime_limit');
        $files[]=$installed.'/platform-profile.json';$bytes=0;$indexBytes=0;
        foreach($files as $file){
            AsusUpdateStore::noLinks($file);clearstatcache(true,$file);$s=@lstat($file);
            if(!$s||!is_file($file)||$s['uid']!==$owner||$s['nlink']!==1||($s['mode']&0022)!==0||$s['size']>131072||($bytes+=$s['size'])>16777216)throw new RuntimeException('invalid_state');
            $raw=file_get_contents($file);if(!is_string($raw)||strlen($raw)!==$s['size'])throw new RuntimeException('invalid_state');
            $name='app/'.basename($file);
            if($name==='app/update-github.php')$raw=$discovery;
            $entry=['mode'=>0600,'size'=>strlen($raw),'sha256'=>str_repeat('0',64)];
            $indexBytes+=strlen(json_encode([$name=>$entry],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES))-1;
            if($indexBytes>131072)throw new RuntimeException('runtime_limit');
            $local->writeFile('coordinator/'.$name,$raw);
        }
        $local->writeFile('coordinator/resources/update-release-key.pem',$key);
        $local->writeFile('coordinator/resources/openwrt-package-manifest.schema.json',$schema);
        return ['application'=>$app,'resources'=>$resources];
    }

    /** Restart the exact published Build 153 scheduler outside rc.common.
     * Its daemon inherited the procd service lock and blocked native upgrades.
     * A healthy scheduler remains active while the old updater is preparing. */
    public static function releaseBuild153Scheduler(array $plan):void
    {
        if (($plan['installed']['build'] ?? null) !== 153 ||
            !in_array($plan['installed']['version'] ?? null, ['1.3.2-153','1.3.2-r153'], true)) return;
        $path='/usr/lib/nfqws2/strategy-automation-service.sh';
        AsusUpdateStore::noLinks($path);
        $stat=@lstat($path);
        if (!$stat || !is_file($path) || !is_executable($path) || $stat['uid'] !== 0 ||
            $stat['nlink'] !== 1 || ($stat['mode'] & 0022) !== 0 || $stat['size'] > 32768 ||
            !hash_equals('7b19cfb3e732dd6c29f3a97f1196038c13cfd11873f64ad59cc559e2050fdb72', (string)hash_file('sha256',$path))) return;
        if (NfqwsPlatform::run([$path,'status'],5)['status'] !== 0) return;
        $process=@proc_open(['/bin/sh','-c','exec "$1" restart 8>&- 1000>&-','nfqws-scheduler',$path],
            [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','php://stderr','a']],
            $pipes,'/',['PATH'=>'/usr/sbin:/usr/bin:/sbin:/bin','LANG'=>'C','LC_ALL'=>'C']);
        if (!is_resource($process) || proc_close($process) !== 0) throw new RuntimeException('scheduler_restart_failed');
    }

    /** Pair the corrected space check with its caller only for the known old code. */
    public static function refreshBuild107Apply(AsusUpdateStore $local,array $installed):void
    {
        if(($installed['build']??null)!==107||!in_array($installed['version']??null,['1.3.2-107','1.3.2-r107'],true))return;
        self::replaceKnown($local, NFQWS_NATIVE_INSTALL_BUILD107_APPLY);
    }

    public static function prepareBuild111BoundedApk(AsusUpdateStore $local, array $plan, string $key, string $schema, string $discovery): bool
    {
        if (($plan['firmware']['format'] ?? null) !== 'apk' || ($plan['installed']['build'] ?? null) !== 111
            || ($plan['installed']['version'] ?? null) !== '1.3.2-r111') return false;
        $dependencies = $plan['record']['depends'] ?? null;
        if (NfqwsOpenWrtUpdatePackage::dependencyNames('apk', $dependencies) === $dependencies) return false;

        self::stage($local, $key, $schema, $discovery);
        if (!self::replaceKnown($local, NFQWS_NATIVE_INSTALL_BUILD111_PREPARE)) throw new RuntimeException('invalid_state');
        return true;
    }

    private static function replaceKnown(AsusUpdateStore $local, array $overrides): bool
    {
        foreach($overrides as $name=>[$sha,$replacement]){
            $source=$local->readFile('coordinator/app/'.$name);
            if($source===null||!hash_equals($sha,hash('sha256',$source)))return false;
        }
        foreach($overrides as $name=>[$sha,$replacement]){
            $local->writeFile('coordinator/app/'.$name,$replacement);
        }
        return true;
    }
}
