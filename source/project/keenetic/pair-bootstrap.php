<?php
declare(strict_types=1);

// The authenticated manual installer supplies this protected release source.
// The installed panel never selects this entry point.
if (!in_array(PHP_SAPI, ['cli', 'cgi-fcgi'], true) || isset($_SERVER['REQUEST_METHOD'])
    || !preg_match('/^Uid:\s+0\s+0\s+0\s+0\s*$/m', (string)file_get_contents('/proc/self/status'))) {
    exit(2);
}
umask(0077);
$opt = realpath('/opt');
$directory = __DIR__;
if ($opt === false || $opt === '/' || dirname($directory) !== $opt.'/lib/nfqws2-asus'
    || !preg_match('/^manual-pair-[a-f0-9]{32}$/D', basename($directory))) {
    exit(2);
}
for ($path = $directory; $path !== '/'; $path = dirname($path)) {
    $stat = @lstat($path);
    if (!$stat || ($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== 0
        || (($stat['mode'] & 0022) !== 0 && ($stat['mode'] & 01000) === 0)
        || ($path === $directory && ($stat['mode'] & 0777) !== 0700)) {
        exit(2);
    }
}
$files = glob($directory.'/*.php');
if (!is_array($files) || $files === []) exit(2);
foreach ([...$files, $directory.'/platform-profile.json'] as $path) {
    $stat = @lstat($path);
    if (!$stat || ($stat['mode'] & 0177777) !== 0100600 || $stat['uid'] !== 0 || $stat['nlink'] !== 1) exit(2);
}
require_once $directory.'/keenetic-update.php';
if (NfqwsPlatform::current() !== 'keenetic-entware') exit(2);

$arguments = array_slice($argv ?? [], 1);
if (($arguments[0] ?? null) === '--') array_shift($arguments);
$mode = $arguments[0] ?? '';
$value = $arguments[1] ?? '';
$operator = in_array($mode, ['prepare', 'install'], true) && preg_match('/^[a-f0-9]{64}$/D', $value);
$prepareWorker = in_array($mode, ['guard-prepare', 'complete-prepare'], true)
    && preg_match('/^[a-f0-9]{32}$/D', $value);
if (count($arguments) !== 2 || (!$operator && !$prepareWorker)) exit(2);

try {
    $store = new AsusUpdateStore();
    $updater = new NfqwsKeeneticUpdate($store, localBootstrap: true);
    if ($prepareWorker) {
        if ($mode === 'guard-prepare') $updater->guardPrepare($value);
        else $updater->completePrepare($value);
        exit(0);
    }
    $candidate = $updater->manualBootstrapCandidate($value);
    $requestId = substr(basename($directory), strlen('manual-pair-'));
    $job = $updater->manualBootstrapOperation($candidate, $requestId);
    if (($job['state'] ?? null) === 'applying') throw new RuntimeException('busy');

    $dispatch = new AsusUpdateDispatch($store);
    $retryBusy = static function (callable $action) use ($updater, $candidate, $requestId): array {
        $deadline = AsusUpdateStore::uptime() + 15;
        while (true) {
            try {return $action();}
            catch (RuntimeException $error) {
                if ($error->getMessage() !== 'busy' || AsusUpdateStore::uptime() >= $deadline
                    || $updater->manualBootstrapOperation($candidate, $requestId) === null) throw $error;
                usleep(100000);
            }
        }
    };
    $observe = static function (string $id, string $pending) use ($dispatch, $store): array {
        $current = $store->readOperation($id);
        if ($current['state'] !== $pending) return $current;
        $started = $pending === 'applying' ? $current['apply_uptime']
            : ($current['prepare_launch_uptime'] ?? $current['created_uptime']);
        if (AsusUpdateStore::uptime() - $started < 15) return $current;
        try {
            $lease = $store->lease('apply.lock', true);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'busy') throw $error;
            // A worker holding this lease is still responsible for its journal.
            return $store->readOperation($id);
        }
        try {
            return $dispatch->status($id);
        } finally {
            flock($lease, LOCK_UN);
            fclose($lease);
        }
    };
    $wait = static function (array $job, string $pending) use ($observe, $retryBusy): array {
        while ($job['state'] === $pending) {
            usleep(250000);
            $job = $retryBusy(static fn(): array => $observe($job['id'], $pending));
        }
        return $job;
    };
    if ($job === null || ($job['state'] === 'preparing' && !isset($job['prepare_launch_uptime']))) {
        $job = $retryBusy(static fn(): array => $updater->prepare($value, $requestId));
    }
    $job = $wait($job, 'preparing');
    if ($mode === 'install') {
        $applyId = substr(hash('sha256', 'keenetic-pair-apply:'.$requestId.':'.$value), 0, 32);
        if ($job['state'] === 'prepared') {
            $job = $retryBusy(static function () use ($updater, $store, $job, $value, $applyId): array {
                $current = $store->readOperation($job['id']);
                if (($current['apply_request_id'] ?? null) === $applyId) return $current;
                return $updater->apply($job['id'], $value, $applyId);
            });
        }
        if ($job['state'] === 'applying') {
            if (($job['apply_request_id'] ?? null) !== $applyId) throw new RuntimeException('busy');
            $job = $wait($job, 'applying');
        }
    }
    echo json_encode(array_intersect_key($job, array_flip(['id', 'state', 'phase', 'code',
        'installed_version', 'settings_verified'])), JSON_THROW_ON_ERROR), PHP_EOL;
    exit($job['state'] === ($mode === 'prepare' ? 'prepared' : 'succeeded') ? 0 : 1);
} catch (Throwable $error) {
    echo json_encode(['code' => AsusUpdatePrepare::code($error)], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
