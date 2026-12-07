<?php
declare(strict_types=1);

final class NfqwsKeeneticOfflineApply
{
    private const PANEL = 'nfqws2-keenetic-community';
    private const CORE = 'nfqws2-keenetic';
    private const ARCHES = ['aarch64-3.10', 'mips-3.4', 'mipsel-3.4'];
    private array $candidates = [];
    private string $revision;
    private string $operatorId;
    private string $oldPanel;
    private string $oldCore;
    private AsusUpdateStore $store;
    private NfqwsKeeneticUpdate $updater;
    private AsusUpdateDispatch $dispatch;

    /** Read a bounded regular file from the owner-approved bundle. */
    public static function read(string $path, int $limit): string
    {
        $before = @lstat($path);
        if (!$before || ($before['mode'] & 0170022) !== 0100000 || $before['uid'] !== 0
            || $before['nlink'] !== 1 || $before['size'] < 1 || $before['size'] > $limit) {
            throw new RuntimeException('invalid_package');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) throw new RuntimeException('invalid_package');
        try {
            $actual = fstat($handle);
            if (!$actual || $actual['dev'] !== $before['dev'] || $actual['ino'] !== $before['ino']) {
                throw new RuntimeException('invalid_package');
            }
            $bytes = stream_get_contents($handle, $limit + 1);
            if (!is_string($bytes) || strlen($bytes) !== $before['size']) throw new RuntimeException('invalid_package');
            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    public function __construct(string $bundle)
    {
        $keyPath = AsusUpdateStore::installed('share/nfqws2-asus/update-release-key.pem');
        AsusUpdateStore::noLinks($keyPath);
        $key = self::read($keyPath, 8192);
        $target = self::read($bundle.'/keenetic-pairs.tsv', 1024);
        $targetSignature = self::read($bundle.'/keenetic-pairs.tsv.sig', 384);
        $rollback = self::read($bundle.'/rollback-keenetic-pairs.tsv', 1024);
        $rollbackSignature = self::read($bundle.'/rollback-keenetic-pairs.tsv.sig', 384);
        $this->revision = hash('sha256', $target);
        $rollbackRevision = hash('sha256', $rollback);
        $this->operatorId = substr(hash('sha256', 'keenetic-offline:'.$this->revision.':'.$rollbackRevision), 0, 20);
        AsusPackageManifest::verifySignature($rollback, base64_encode($rollbackSignature), $key);
        $baseline = explode("\t", explode("\n", $rollback, 2)[0]);
        if (count($baseline) !== 5 || !preg_match('/\+b([1-9][0-9]{0,8})-([1-9][0-9]{0,5})$/D', $baseline[3], $version)
            || (int)$version[1] < 112 || ((int)$version[1] === 112 && (int)$version[2] < 5)) {
            throw new RuntimeException('unsupported_version');
        }
        $this->oldPanel = $baseline[3];
        $this->oldCore = $baseline[1];
        foreach (self::ARCHES as $arch) {
            $candidate = NfqwsKeeneticUpdateRelease::pairCandidate(
                $target, $targetSignature, $key, $arch, $this->oldPanel, $this->oldCore
            );
            if (($candidate['format'] ?? null) !== 'keenetic-pair-v2') throw new RuntimeException('stale_revision');
            $this->candidates[$arch] = $candidate + NfqwsKeeneticUpdateRelease::rollbackPair(
                $rollback, $rollbackSignature, '', '', $key, $arch, $this->oldPanel, $this->oldCore
            );
        }
        $this->store = new AsusUpdateStore();
        $this->updater = new NfqwsKeeneticUpdate($this->store);
        $this->dispatch = new AsusUpdateDispatch($this->store);
    }

    /** Only retry a contested lock. The guarded updater owns all package mutations. */
    private function retryBusy(callable $action): array
    {
        $deadline = AsusUpdateStore::uptime() + 15;
        while (true) {
            try {
                return $action();
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== 'busy' || AsusUpdateStore::uptime() >= $deadline) throw $error;
                usleep(100000);
            }
        }
    }

    private function job(): ?array
    {
        $status = $this->retryBusy($this->store->status(...));
        $active = $status['active'];
        if ($active !== null) {
            if (!str_starts_with($active['request_id'], $this->operatorId) || $active['revision'] !== $this->revision) {
                throw new RuntimeException('busy');
            }
            return $active;
        }
        foreach ($status['history'] as $job) {
            if (str_starts_with($job['request_id'], $this->operatorId) && $job['revision'] === $this->revision) return $job;
        }
        return null;
    }

    private function matches(array $offer): void
    {
        $arch = $offer['package']['family'] ?? '';
        $expected = $this->candidates[$arch] ?? null;
        if ($expected === null) throw new RuntimeException('unsupported_abi');
        foreach ($expected as $key => $value) {
            $actual = $offer[$key] ?? null;
            if (is_array($value) && is_array($actual)) $actual = array_intersect_key($actual, $value);
            if ($actual !== $value) throw new RuntimeException('stale_revision');
        }
    }

    private function installedPair(): array
    {
        $panel = NfqwsEntwarePackage::installed(self::PANEL);
        $core = NfqwsEntwarePackage::installed(self::CORE);
        if ($panel === null || $core === null || !isset($this->candidates[$panel['architecture']])
            || $panel['architecture'] !== $core['architecture']) {
            throw new RuntimeException('unsupported_version');
        }
        return [$panel['version'], $core['version']];
    }

    private function requireInstalled(string $panel, string $core): void
    {
        if ($this->installedPair() !== [$panel, $core]) throw new RuntimeException('unsupported_version');
    }

    private function completedTarget(array $job): array
    {
        $expected = $this->candidates[self::ARCHES[0]];
        if (($job['apply_request_id'] ?? null) !== $this->applyRequest($job) || ($job['settings_verified'] ?? false) !== true
            || ($job['installed_version'] ?? null) !== $expected['package_version']) throw new RuntimeException('invalid_state');
        return [$expected['package_version'], $expected['core_version']];
    }

    private function retryable(array $job): bool
    {
        if ($job['state'] === 'succeeded') {
            $target = $this->completedTarget($job);
            $installed = $this->installedPair();
            if ($installed === $target) return false;
            if ($installed !== [$this->oldPanel, $this->oldCore]) throw new RuntimeException('unsupported_version');
            return true;
        }
        if (!in_array($job['state'], ['failed', 'interrupted'], true)) return false;
        if (($job['code'] ?? null) === 'recovery_required') throw new RuntimeException('recovery_required');
        $path = 'operations/'.$job['id'].'/';
        $raw = $this->store->readFile($path.'quiesce.json');
        if ($raw !== null) {
            $quiesce = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            $result = json_decode($this->store->readFile($path.'rollback-result.json') ?? 'null', true, 16, JSON_THROW_ON_ERROR);
            if (($quiesce['phase'] ?? null) !== 'restored' || ($result['restored'] ?? false) !== true
                || ($result['settings_verified'] ?? false) !== true || ($result['panel_version'] ?? null) !== $this->oldPanel
                || ($result['core_version'] ?? null) !== $this->oldCore) throw new RuntimeException('recovery_required');
        }
        $this->requireInstalled($this->oldPanel, $this->oldCore);
        return true;
    }

    /** 3 tells the shell to use the published verifier to stage this bundle. */
    public function probe(): int
    {
        $job = $this->job();
        if ($job !== null) return $this->retryable($job) ? 3 : 0;
        $this->requireInstalled($this->oldPanel, $this->oldCore);
        return 3;
    }

    private function applyRequest(array $job): string
    {
        return substr(hash('sha256', 'keenetic-offline-apply:'.$job['request_id']), 0, 32);
    }

    private function observe(array $job): array
    {
        $state = $job['state'];
        if (!in_array($state, ['preparing', 'applying'], true)) return $job;
        $started = $state === 'applying' ? $job['apply_uptime']
            : ($job['prepare_launch_uptime'] ?? $job['created_uptime']);
        if ($job['boot_id'] === AsusUpdateStore::boot() && AsusUpdateStore::uptime() - $started < 15) return $job;
        try {
            $lease = $this->store->lease('apply.lock', true);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'busy') throw $error;
            return $this->store->readOperation($job['id']);
        }
        try {
            return $this->dispatch->status($job['id']);
        } finally {
            flock($lease, LOCK_UN);
            fclose($lease);
        }
    }

    private function wait(array $job, string $pending): array
    {
        $deadline = AsusUpdateStore::uptime() + ($pending === 'preparing' ? 360 : 900);
        while ($job['state'] === $pending) {
            if (AsusUpdateStore::uptime() >= $deadline) throw new RuntimeException('busy');
            usleep(250000);
            $job = $this->retryBusy(fn(): array => $this->observe($this->store->readOperation($job['id'])));
        }
        return $job;
    }

    public function install(): array
    {
        $job = $this->job();
        if ($job === null || $this->retryable($job) || ($job['state'] === 'preparing' && !isset($job['prepare_launch_uptime']))) {
            $this->requireInstalled($this->oldPanel, $this->oldCore);
            $check = $this->updater->check();
            if ($check['state'] !== 'available' || !is_array($check['candidate'])) throw new RuntimeException('stale_revision');
            $this->matches($check['candidate']);
            // Identical callers derive the same attempt, including after a
            // protected roll-back. A later explicit invocation can retry.
            $request = ($job['state'] ?? null) === 'preparing' ? $job['request_id']
                : $this->operatorId.substr(hash('sha256', $job['id'] ?? 'first'), 0, 12);
            $job = $this->retryBusy(fn(): array => $this->updater->prepare($this->revision, $request));
        }
        $job = $this->wait($job, 'preparing');
        $applyRequest = $this->applyRequest($job);
        if ($job['state'] === 'prepared') {
            if ($job['boot_id'] !== AsusUpdateStore::boot()) {
                $job = $this->observePrepared($job);
            } else {
                $saved = $this->store->readFile('operations/'.$job['id'].'/candidate.json');
                $this->matches(json_decode($saved ?? '', true, 16, JSON_THROW_ON_ERROR));
                $job = $this->retryBusy(function () use ($job, $applyRequest): array {
                    $current = $this->store->readOperation($job['id']);
                    if (($current['apply_request_id'] ?? null) === $applyRequest) return $current;
                    if ($current['state'] !== 'prepared') return $current;
                    return $this->updater->apply($job['id'], $this->revision, $applyRequest);
                });
            }
        }
        if ($job['state'] === 'applying') {
            if (($job['apply_request_id'] ?? null) !== $applyRequest) throw new RuntimeException('busy');
            $job = $this->wait($job, 'applying');
        }
        if ($job['state'] === 'succeeded') $this->requireInstalled(...$this->completedTarget($job));
        return $job;
    }

    private function observePrepared(array $job): array
    {
        return $this->retryBusy(function () use ($job): array {
            $lease = $this->store->lease('apply.lock', true);
            try {
                return $this->dispatch->status($job['id']);
            } finally {
                flock($lease, LOCK_UN);
                fclose($lease);
            }
        });
    }
}

if (!in_array(PHP_SAPI, ['cli', 'cgi-fcgi'], true) || isset($_SERVER['REQUEST_METHOD'])
    || !preg_match('/^Uid:\s+0\s+0\s+0\s+0\s*$/m', (string)file_get_contents('/proc/self/status'))) exit(2);
umask(0077);
$arguments = array_slice($argv ?? [], 1);
if (($arguments[0] ?? null) === '--') array_shift($arguments);
if (count($arguments) !== 2 || !in_array($arguments[0], ['probe', 'install'], true)
    || $arguments[1] === '/' || !str_starts_with($arguments[1], '/')) exit(2);
try {
    $opt = realpath('/opt');
    if ($opt === false || $opt === '/') throw new RuntimeException('unsupported_runtime');
    $web = $opt.'/share/nfqws-asus-web';
    for ($path = $web; $path !== '/'; $path = dirname($path)) {
        $info = @lstat($path);
        if (!$info || ($info['mode'] & 0170000) !== 0040000 || $info['uid'] !== 0
            || (($info['mode'] & 0022) !== 0 && ($info['mode'] & 01000) === 0)) {
            throw new RuntimeException('unsupported_runtime');
        }
    }
    $entry = $web.'/keenetic-update.php';
    NfqwsKeeneticOfflineApply::read($entry, 65536);
    require_once $entry;
    if (NfqwsPlatform::current() !== 'keenetic-entware') throw new RuntimeException('unsupported_abi');
    $runner = new NfqwsKeeneticOfflineApply($arguments[1]);
    if ($arguments[0] === 'probe') exit($runner->probe());
    $job = $runner->install();
    echo json_encode(array_intersect_key($job, array_flip(['id', 'state', 'phase', 'code',
        'installed_version', 'core_state', 'settings_verified'])), JSON_THROW_ON_ERROR), PHP_EOL;
    exit($job['state'] === 'succeeded' ? 0 : 1);
} catch (Throwable $error) {
    $code = class_exists('AsusUpdatePrepare', false) ? AsusUpdatePrepare::code($error) : 'unsupported_runtime';
    echo json_encode(['code' => $code], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
