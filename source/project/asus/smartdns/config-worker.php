<?php
// Fixed CLI target of config-worker.sh. Never a public CGI endpoint.
if (!in_array(PHP_SAPI,['cli','cgi-fcgi'],true) || isset($_SERVER['REQUEST_METHOD']) || function_exists('posix_geteuid') && posix_geteuid()!==0) exit(2);
$id=end($argv);
if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)) exit(2);
umask(0077);
// Match the panel's budget for trusted DNS work without changing php.ini.
$memoryLimit=ini_parse_quantity((string)ini_get('memory_limit'));
if ($memoryLimit>0 && $memoryLimit<33554432 && ini_set('memory_limit','32M')===false) exit(2);
require_once '/opt/share/nfqws-asus-web/smartdns-validation.php';
try {
    $store=new AsusSmartDnsStore();
    $worker=new AsusSmartDnsValidationJob($store);
    $active=$store->transaction();
    $live=$store->liveOperation();
    if (($active['state']??null)==='confirmed' && ($live['request_id']??null)===$id) $worker->workLive($id);
    else $worker->work($id,getenv('NFQWS2_SMARTDNS_BOOT_RETRY',true)===$id);
} catch (Throwable $error) { exit(2); }
