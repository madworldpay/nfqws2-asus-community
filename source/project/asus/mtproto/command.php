<?php
if (isset($_SERVER['REQUEST_METHOD']) || !in_array(PHP_SAPI,['cli','cgi-fcgi'],true)) exit(1);
$status=@file_get_contents('/proc/self/status');
if (!is_string($status) || !preg_match('/^Uid:[\t ]+0[\t ]+0[\t ]+0[\t ]+0[\t ]*$/m',$status)) exit(1);
require_once '/opt/share/nfqws-asus-web/mtproto-install-api.php';
$args=array_slice($argv,1);
if (($args[0]??null)==='--') array_shift($args);
try {
    $code=(new AsusMtprotoInstall())->command($args);
} catch (Throwable $e) {
    $code=in_array($e->getMessage(),['busy','invalid_request','unsupported_runtime'],true)?$e->getMessage():'install_failed';
}
echo ($code??'completed')."\n";
exit(in_array($code,[null,'unchanged','recovered'],true)?0:1);
