<?php
require_once __DIR__.'/live-canary.php';

/** Prepare private standby inputs. The caller holds the configuration lease. */
final class AsusSmartDnsLiveStage
{
    private const PROFILE_FILE='profile.json';
    private const PROFILE_LIMIT=65536;
    private const FILE_STAMP=['dev','ino','mode','uid','gid','nlink','size','mtime','ctime'];

    public function __construct(private AsusSmartDnsStore $store,private int $owner=0) {}

    public function prepare(string $id,string $profileHash,array $profile,int $port,string $bundleDigest): array
    {
        $canary=new AsusSmartDnsLiveCanary($id,$port);
        if (!preg_match('/^[a-f0-9]{64}$/D',$bundleDigest)) throw new RuntimeException('invalid_state');
        $profile=AsusSmartDnsProfile::normalize($profile);
        $snapshot=self::encode($profile);
        if (!hash_equals(hash('sha256',$snapshot),$profileHash)) throw new RuntimeException('stale_profile');
        if (strlen($snapshot)>self::PROFILE_LIMIT) throw new RuntimeException('output_limit');

        // The extra answer is only in the locked runtime file, never in the saved profile.
        $jobs=$this->store->directory(true).'/jobs';
        $directory=$jobs.'/'.$id;
        $config=self::runtimeConfig($profile,$port,$canary,$directory);
        if (strlen($config)>131072) throw new RuntimeException('output_limit');
        $configSha=hash('sha256',$config);
        $mask=umask(0077);
        try {
            if (!file_exists($jobs) && !is_link($jobs)) @mkdir($jobs,0700);
            $this->directoryIdentity($jobs);
            if (file_exists($directory) || is_link($directory)) throw new RuntimeException('request_conflict');
            if (!@mkdir($directory,0700)) throw new RuntimeException('storage_unavailable');
            try {
                self::write($directory.'/runtime.conf',$config);
                self::write($directory.'/engine.digest',$bundleDigest."\n");
                self::write($directory.'/'.self::PROFILE_FILE,$snapshot);
                self::write($directory.'/.live.intent',implode("\t",['1',$id,$port,$profileHash,$configSha])."\n");
                if (!rename($directory.'/.live.intent',$directory.'/live.intent')) throw new RuntimeException('storage_unavailable');
                self::syncDirectory($directory);
                self::syncDirectory($jobs);
            } catch (Throwable $error) {
                foreach (['live.intent','.live.intent',self::PROFILE_FILE,'engine.digest','runtime.conf'] as $name) {
                    if (is_file($directory.'/'.$name)) @unlink($directory.'/'.$name);
                }
                @rmdir($directory);
                throw $error;
            }
        } finally {umask($mask);}

        return ['request_id'=>$id,'port'=>$port,'profile_hash'=>$profileHash,'config_sha256'=>$configSha,'bundle_digest'=>$bundleDigest];
    }

    /** Read the published input for this exact operation under its configuration lease. */
    public function readProfile(string $id,string $profileHash): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || !preg_match('/^[a-f0-9]{64}$/D',$profileHash)) {
            throw new RuntimeException('invalid_request');
        }
        $root=$this->store->directory(false);
        if ($root===null) throw new RuntimeException('invalid_state');
        $jobs=$root.'/jobs';
        $directory=$jobs.'/'.$id;
        $jobsIdentity=$this->directoryIdentity($jobs);
        $jobIdentity=$this->directoryIdentity($directory);

        $intentPath=$directory.'/live.intent';
        $intent=$this->readPrivate($intentPath,256);
        if (!preg_match('/\A1\t([a-f0-9]{32})\t(6054|6055)\t([a-f0-9]{64})\t[a-f0-9]{64}\n\z/',$intent['bytes'],$fields)
            || $fields[1]!==$id || !hash_equals($profileHash,$fields[3])) {
            throw new RuntimeException('invalid_state');
        }
        $snapshot=$this->readPrivate($directory.'/'.self::PROFILE_FILE,self::PROFILE_LIMIT)['bytes'];
        if (!hash_equals($profileHash,hash('sha256',$snapshot))) throw new RuntimeException('invalid_state');
        try {
            $profile=json_decode($snapshot,true,32,JSON_THROW_ON_ERROR);
            if (!is_array($profile)) throw new RuntimeException('invalid_state');
            $profile=AsusSmartDnsProfile::normalize($profile);
        } catch (JsonException|AsusSmartDnsProfileError) {
            throw new RuntimeException('invalid_state');
        }
        if (self::encode($profile)!==$snapshot || $this->readPrivate($intentPath,256)!==$intent
            || $this->directoryIdentity($jobs)!==$jobsIdentity || $this->directoryIdentity($directory)!==$jobIdentity) {
            throw new RuntimeException('invalid_state');
        }
        return $profile;
    }

    /** Recover the exact staged mail binding after a publication retry. */
    public function readBinding(string $id,string $profileHash): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || !preg_match('/^[a-f0-9]{64}$/D',$profileHash)) {
            throw new RuntimeException('invalid_request');
        }
        $root=$this->store->directory(false);
        if ($root===null) return null;
        $jobs=$root.'/jobs';
        clearstatcache(true,$jobs);
        if (@lstat($jobs)===false) return null;
        $jobsIdentity=$this->directoryIdentity($jobs);
        $directory=$jobs.'/'.$id;
        clearstatcache(true,$directory);
        if (@lstat($directory)===false) return null;
        $jobIdentity=$this->directoryIdentity($directory);
        $intent=$this->readPrivate($directory.'/live.intent',256);
        if (!preg_match('/\A1\t([a-f0-9]{32})\t(6054|6055)\t([a-f0-9]{64})\t([a-f0-9]{64})\n\z/',$intent['bytes'],$fields)
            || $fields[1]!==$id || !hash_equals($profileHash,$fields[3])) throw new RuntimeException('invalid_state');
        $port=(int)$fields[2];
        $profile=$this->readProfile($id,$profileHash);
        $bundle=$this->readPrivate($directory.'/engine.digest',65)['bytes'];
        $config=$this->readPrivate($directory.'/runtime.conf',131072)['bytes'];
        if (!preg_match('/\A[a-f0-9]{64}\n\z/',$bundle) || !hash_equals($fields[4],hash('sha256',$config)) ||
            $config!==self::runtimeConfig($profile,$port,new AsusSmartDnsLiveCanary($id,$port),$directory) ||
            $this->readPrivate($directory.'/live.intent',256)!==$intent || $this->directoryIdentity($jobs)!==$jobsIdentity ||
            $this->directoryIdentity($directory)!==$jobIdentity) throw new RuntimeException('invalid_state');
        return ['request_id'=>$id,'port'=>$port,'profile_hash'=>$profileHash,'config_sha256'=>$fields[4],
            'bundle_digest'=>substr($bundle,0,-1)];
    }

    private static function runtimeConfig(array $profile,int $port,AsusSmartDnsLiveCanary $canary,string $directory): string
    {
        $config=AsusSmartDnsProfile::withPrivateCachePath(AsusSmartDnsProfile::render($profile,$port)['config'],$directory);
        return $config.$canary->directive()."\n";
    }

    private static function encode(array $profile): string
    {
        return json_encode($profile,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function directoryIdentity(string $path): array
    {
        clearstatcache(true,$path);
        $stat=@lstat($path);
        if (!$stat || ($stat['mode']&0177777)!==0040700 || $stat['uid']!==$this->owner) {
            throw new RuntimeException('invalid_state');
        }
        return [$stat['dev'],$stat['ino']];
    }

    private function fileStamp(string $path,int $limit): array
    {
        clearstatcache(true,$path);
        $stat=@lstat($path);
        if (!$stat || ($stat['mode']&0177777)!==0100600 || $stat['uid']!==$this->owner
            || $stat['nlink']!==1 || $stat['size']>$limit) {
            throw new RuntimeException('invalid_state');
        }
        return array_intersect_key($stat,array_flip(self::FILE_STAMP));
    }

    private function readPrivate(string $path,int $limit): array
    {
        $stamp=$this->fileStamp($path,$limit);
        $file=@fopen($path,'rb');
        if (!$file) throw new RuntimeException('invalid_state');
        try {
            if (array_intersect_key(fstat($file)?:[],$stamp)!==$stamp) throw new RuntimeException('invalid_state');
            $bytes=stream_get_contents($file,$limit+1);
            if (!is_string($bytes) || strlen($bytes)!==$stamp['size']
                || array_intersect_key(fstat($file)?:[],$stamp)!==$stamp || $this->fileStamp($path,$limit)!==$stamp) {
                throw new RuntimeException('invalid_state');
            }
            return ['bytes'=>$bytes,'stamp'=>$stamp];
        } finally {fclose($file);}
    }

    private static function write(string $path,string $content): void
    {
        $file=@fopen($path,'xb');
        if (!$file) throw new RuntimeException('storage_unavailable');
        try {
            if (fwrite($file,$content)!==strlen($content) || !fflush($file) || !fsync($file)) {
                throw new RuntimeException('storage_unavailable');
            }
        } finally {fclose($file);}
    }

    private static function syncDirectory(string $path): void
    {
        $directory=@fopen($path,'rb');
        if (!$directory) throw new RuntimeException('storage_unavailable');
        try {if (!fsync($directory)) throw new RuntimeException('storage_unavailable');}
        finally {fclose($directory);}
    }
}
