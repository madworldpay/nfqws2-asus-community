<?php
/** Publish a closed request for the already-running native guardian. */
final class AsusSmartDnsLiveRequest
{
    public function __construct(
        private string $root='/jffs/nfqws2-asus-smartdns',
        private int $owner=0,
        private ?Closure $uptime=null,
    ) {}

    private function regular(string $path,int $limit): ?array
    {
        clearstatcache(true,$path);$meta=@lstat($path);
        if ($meta===false) return null;
        if (($meta['mode']&0177777)!==0100600 || $meta['uid']!==$this->owner || $meta['nlink']!==1 || $meta['size']>$limit) {
            throw new RuntimeException('invalid_state');
        }
        return $meta;
    }

    public function publish(array $native,array $binding,string $exeHash,callable $observe): array
    {
        $id=$binding['request_id']??null;$guard=$native['request_id']??null;
        $base=$native['profile_hash']??null;$boot=$native['boot_id']??null;
        $port=$binding['port']??null;$priorPort=$native['runtime_port']??null;
        if (($native['schema']??null)!=='2' || ($native['phase']??null)!=='confirmed'
            || !is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)
            || !is_string($guard) || !preg_match('/^[a-f0-9]{32}$/D',$guard) || $id===$guard
            || !is_string($boot) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$boot)
            || !in_array([$priorPort,$port],[['6054',6055],['6055',6054]],true)) {
            throw new RuntimeException('invalid_state');
        }
        $hashes=[$base,$binding['profile_hash']??null,$binding['config_sha256']??null,$binding['bundle_digest']??null,$exeHash];
        foreach ($hashes as $hash) if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash)) throw new RuntimeException('invalid_state');
        $prefix=implode("\t",array_merge(['1',$boot,$guard,$id],$hashes,[$port]));

        for ($path=$this->root;$path!=='/' && $path!=='.';$path=dirname($path)) {
            if (is_link($path)) throw new RuntimeException('invalid_state');
        }
        $directory=@lstat($this->root);
        if (!$directory || ($directory['mode']&0177777)!==0040700 || $directory['uid']!==$this->owner) {
            throw new RuntimeException('invalid_state');
        }
        $lockPath=$this->root.'/state.lock';$before=$this->regular($lockPath,0);
        if ($before===null || !($lock=@fopen($lockPath,'r+'))) throw new RuntimeException('invalid_state');
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('busy');
            $named=$this->regular($lockPath,0);$held=fstat($lock);
            foreach (['dev','ino','uid','mode','nlink'] as $name) {
                if ($named===null || $held===false || $named[$name]!==$before[$name] || $held[$name]!==$before[$name]) {
                    throw new RuntimeException('invalid_state');
                }
            }
            if ($observe()!==$native) throw new RuntimeException('stale_state');
            $request=$this->root.'/live-request';$claimed=$request.'.claimed';
            $pending=$this->regular($request,512);$taken=$this->regular($claimed,512);
            $result=['state'=>'queued','request_id'=>$id];
            if ($pending!==null || $taken!==null) {
                $current=@file_get_contents($pending!==null?$request:$claimed,false,null,0,513);
                if ($pending!==null && $taken!==null || !is_string($current)
                    || !preg_match('/^'.preg_quote($prefix,'/').'\t[0-9]{1,16}\.[0-9]{3}\n$/D',$current)) {
                    throw new RuntimeException('busy');
                }
                return $result;
            }
            $now=$this->uptime===null?(float)explode(' ',file_get_contents('/proc/uptime'))[0]:($this->uptime)();
            if (!is_numeric($now) || !is_finite((float)$now) || $now<0 || $now>1.0e12) throw new RuntimeException('invalid_state');
            $record=$prefix."\t".number_format($now+90,3,'.','')."\n";
            $this->write($request,$record);
            return $result;
        } finally {fclose($lock);}
    }

    private function write(string $request,string $record): void
    {
        $temporary=$request.'.'.bin2hex(random_bytes(8));$mask=umask(0077);
        try {$file=@fopen($temporary,'xb');} finally {umask($mask);}
        if (!$file) throw new RuntimeException('storage_unavailable');
        try {
            if (fwrite($file,$record)!==strlen($record) || !fflush($file) || !fsync($file)
                || !@rename($temporary,$request)) throw new RuntimeException('storage_unavailable');
            $directory=@fopen($this->root,'rb');
            if (!$directory) throw new RuntimeException('storage_unavailable');
            try {if (!fsync($directory)) throw new RuntimeException('storage_unavailable');}
            finally {fclose($directory);}
        } finally {fclose($file);if (file_exists($temporary)) @unlink($temporary);}
    }
}
