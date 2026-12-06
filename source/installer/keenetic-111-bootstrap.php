<?php
declare(strict_types=1);

if (!in_array(PHP_SAPI, ['cli', 'cgi-fcgi'], true)
    || isset($_SERVER['REQUEST_METHOD'])
    || !preg_match('/^Uid:\s+0\s+0\s+0\s+0\s*$/m', (string)file_get_contents('/proc/self/status'))) {
    exit(2);
}

$arguments = array_slice($argv ?? [], 1);
if (($arguments[0] ?? null) === '--') array_shift($arguments);
if (count($arguments) !== 1 || !preg_match('/^[a-f0-9]{64}$/D', $arguments[0])) exit(2);

require_once __DIR__.'/keenetic-update.php';
require_once __DIR__.'/keenetic-pair-apply.php';
require_once __DIR__.'/pair-bootstrap-sources.php';

try {
    echo NfqwsKeeneticPairBootstrapSources::stage(new AsusUpdateStore(), $arguments[0]), "\n";
} catch (Throwable $error) {
    file_put_contents('php://stderr', AsusUpdatePrepare::code($error)."\n");
    exit(1);
}
