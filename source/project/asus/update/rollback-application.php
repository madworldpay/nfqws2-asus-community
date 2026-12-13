<?php
/** Resolve the same PHP modules in the source, installed and sealed runtime trees. */
final class AsusManualRestoreApplication
{
    public static function path():string
    {
        if(is_file(__DIR__.'/update-lifecycle.php'))return __DIR__;
        $source=dirname(__DIR__,2).'/webui/web/public';
        return is_file($source.'/update-lifecycle.php')?$source:'/opt/share/nfqws-asus-web';
    }
}
