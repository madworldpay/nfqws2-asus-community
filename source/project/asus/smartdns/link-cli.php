<?php
/** Private lifecycle entry point, never served as an HTTP route. */
require_once '/opt/share/nfqws-asus-web/smartdns-link-runtime.php';
if (PHP_SAPI!=='cgi-fcgi'||isset($_SERVER['REQUEST_METHOD'])||!NfqwsSmartDnsLinkRuntime::supported()) exit(1);
try {
    $store=new AsusSmartDnsStore();
    $link=NfqwsSmartDnsLinkRuntime::create($store);
    $action=$argv[1]??'';
    $value=$argv[2]??'';
    switch ($action) {
        case 'prepare':
            if (count($argv)!==3 || !preg_match('/^[a-f0-9]{64}$/D',$value)) exit(2);
            echo $link->prepare($value);
            break;
        case 'token':
            if (count($argv)!==2) exit(2);
            echo $link->token();
            break;
        case 'clear':
            if (count($argv)!==3 || !preg_match('/^[a-f0-9]{32}$/D',$value)) exit(2);
            $link->clear($value);
            break;
        case 'retire':
            if (count($argv)!==3 || !preg_match('/^[a-f0-9]{32}$/D',$value)) exit(2);
            $link->retire($value);
            break;
        case 'watch':
            if (count($argv)!==4 || !preg_match('/^[a-f0-9]{32}$/D',$value) ||
                !preg_match('/^[1-9][0-9]{0,8}$/D',$argv[3])) exit(2);
            $link->watch($value,(int)$argv[3]);
            break;
        default: exit(2);
    }
} catch (Throwable $e) {exit(1);}
