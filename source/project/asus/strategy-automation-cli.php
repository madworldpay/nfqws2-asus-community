<?php
/** Fixed cron entry, unreachable from the web document root. */
require_once '/opt/share/nfqws-asus-web/strategy-automation.php';
if(PHP_SAPI!=='cgi-fcgi'||isset($_SERVER['REQUEST_METHOD'])||count($argv??[])!==2||
    !in_array($argv[1],['tick','clear-vpn'],true)||!AsusStrategyAutomation::available())exit(2);
try{
    $automation=new AsusStrategyAutomation();
    if($argv[1]==='tick')$automation->tick();else $automation->clearVpn();
}catch(Throwable $e){
    $code=$e->getMessage();
    if($code==='busy'&&$argv[1]==='tick')exit(0);
    file_put_contents('php://stderr',preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$code)?$code."\n":"automation_failed\n");
    exit(1);
}
