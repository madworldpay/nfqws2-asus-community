<?php
declare(strict_types=1);

if (!in_array(PHP_SAPI, ['cli', 'cgi-fcgi'], true) || isset($_SERVER['REQUEST_METHOD']) ||
    !preg_match('/^Uid:[\t ]+0[\t ]+0[\t ]+0[\t ]+0[\t ]*$/m', (string)@file_get_contents('/proc/self/status'))) {
    exit(2);
}
require '/opt/share/nfqws-asus-web/core-runtime.php';
try {
    echo AsusCoreRuntime::binary(), "\n";
} catch (RuntimeException $error) {
    file_put_contents('php://stderr', 'Core verification failed: '.$error->getMessage()."\n");
    exit(1);
}
