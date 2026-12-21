<?php
declare(strict_types=1);

/** Read Entware's installed status database without spawning opkg on MIPS. */
final class NfqwsKeeneticPackageStatus
{
    private const MAX_BYTES = 2097152;

    public static function installed(string $name,string $opt='/opt',int $owner=0): ?array
    {
        if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_-]{0,127}$/D',$name))return null;
        $root=realpath($opt);
        if($root===false)return null;
        try{$path=NfqwsPlatform::guardFile($root.'/lib/opkg','status',$owner);}
        catch(RuntimeException $e){return null;}
        clearstatcache(true,$path);
        $before=@lstat($path);
        if(!$before||($before['mode']&0170000)!==0100000||($before['mode']&0022)!==0||
            $before['uid']!==$owner||$before['nlink']!==1||$before['size']<1||$before['size']>self::MAX_BYTES)
            return null;
        $file=@fopen($path,'rb');
        if(!is_resource($file))return null;
        try{
            $opened=fstat($file);
            $raw=stream_get_contents($file,self::MAX_BYTES+1);
            if(fseek($file,0)!==0)return null;
            $again=stream_get_contents($file,self::MAX_BYTES+1);
            $after=fstat($file);
        }finally{fclose($file);}
        clearstatcache(true,$path);
        $named=@lstat($path);
        if(!$opened||!$after||!$named)return null;
        foreach(['dev','ino','mode','uid','gid','nlink','size','mtime','ctime'] as $key){
            if($before[$key]!==$opened[$key]||$before[$key]!==$after[$key]||$before[$key]!==$named[$key])
                return null;
        }
        if(!is_string($raw)||$raw!==$again||strlen($raw)!==$before['size']||
            str_contains($raw,"\0")||!str_ends_with($raw,"\n"))return null;
        return NfqwsEntwarePackage::parseInstalled(explode("\n",$raw),$name);
    }
}
