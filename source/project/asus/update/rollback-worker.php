<?php
require_once __DIR__.'/rollback-admission.php';

/** Prepare evidence for a manual restore. The installer must reattest it under opkg's POSIX lock. */
final class AsusManualRollbackWorker
{
    private const SEALS = [
        'successor_package'=>'successor/package.ipk',
        'successor_manifest'=>'successor/snapshot.json',
        'service_state'=>'service-state/snapshot.json',
    ];

    public function __construct(private AsusUpdateStore $store, private AsusUpdatePrepare $environment,
        private AsusUpdateLifecycle $lifecycle, private int $owner = 0) {}

    private function relative(string $id, string $requestDigest): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !self::sha($requestDigest)) {
            throw new RuntimeException('invalid_request');
        }
        return 'manual-restore/'.$id;
    }

    private static function sha(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function sync(string $path): void
    {
        $file = @fopen($path, 'rb');
        if (!$file) throw new RuntimeException('insufficient_space');
        try {
            if (!fsync($file)) throw new RuntimeException('insufficient_space');
        } finally {
            fclose($file);
        }
    }

    /** Flush copies and newly created directory entries before publishing their receipt. */
    private function syncCapture(string $directory): void
    {
        $paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,
            FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        $count = 0;
        foreach ($paths as $entry) {
            $path = $entry->getPathname();
            $stat = @lstat($path);
            if (++$count > 20000 || !$stat || $stat['uid'] !== $this->owner ||
                !in_array($stat['mode'] & 0170000, [0100000,0040000], true) ||
                (($stat['mode'] & 0170000) === 0100000 && $stat['nlink'] !== 1)) {
                throw new RuntimeException('capture_changed');
            }
            self::sync($path);
        }
        self::sync($directory);
    }

    private function write(string $relative, array $receipt): void
    {
        $directory = $this->store->path($relative);
        $raw = json_encode($receipt, JSON_THROW_ON_ERROR);
        $temp = $directory.'/.capture-'.bin2hex(random_bytes(12));
        $mask = umask(0077);
        try { $file = @fopen($temp, 'xb'); } finally { umask($mask); }
        if (!$file) throw new RuntimeException('insufficient_space');
        try {
            if (fwrite($file, $raw) !== strlen($raw) || !fflush($file) || !fsync($file) ||
                !rename($temp, $directory.'/capture.json')) throw new RuntimeException('insufficient_space');
            self::sync($directory);
        } finally {
            fclose($file);
            if (file_exists($temp)) unlink($temp);
        }
    }

    private function read(string $relative, string $id, string $requestDigest): ?array
    {
        $raw = $this->store->readFile($relative.'/capture.json', 8192);
        if ($raw === null) return null;
        $receipt = json_decode($raw, true, 16);
        if (!is_array($receipt) || array_keys($receipt) !== ['schema','id','request_sha256','boot_id','worker',
            'state','attestation_sha256','seals','code'] || $receipt['schema'] !== 1 || $receipt['id'] !== $id ||
            $receipt['request_sha256'] !== $requestDigest || !self::sha($receipt['attestation_sha256']) ||
            !in_array($receipt['state'], ['capturing','captured','capture_failed'], true)) {
            throw new RuntimeException('capture_changed');
        }
        $worker = $receipt['worker'];
        $runtime = $this->store->path($relative.'/runtime').'/';
        if (!is_array($worker) || array_keys($worker) !== ['pid','start_ticks','boot_id','exe','uid'] ||
            !is_int($worker['pid']) || $worker['pid'] <= 1 || $worker['pid'] > 2147483647 ||
            !is_string($worker['start_ticks']) || !preg_match('/^[1-9][0-9]{0,19}$/D', $worker['start_ticks']) ||
            !is_string($worker['boot_id']) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $worker['boot_id']) ||
            $worker['boot_id'] !== $receipt['boot_id'] || $worker['uid'] !== $this->owner ||
            !is_string($worker['exe']) || !str_starts_with($worker['exe'], $runtime)) {
            throw new RuntimeException('capture_changed');
        }
        $seals = $receipt['seals'];
        if ($receipt['state'] === 'captured') {
            if (!is_array($seals) || array_keys($seals) !== [...array_keys(self::SEALS), 'settings'] ||
                array_filter($seals, static fn($seal): bool => !self::sha($seal)) !== []) {
                throw new RuntimeException('capture_changed');
            }
        } elseif ($seals !== null) throw new RuntimeException('capture_changed');
        $code = $receipt['code'];
        if ($receipt['state'] === 'capture_failed' ? !is_string($code) : $code !== null) {
            throw new RuntimeException('capture_changed');
        }
        return $receipt;
    }

    private function seals(string $directory): array
    {
        $paths = array_map(static fn(string $name): string => $directory.'/'.$name, self::SEALS);
        $paths['settings'] = AsusUpdateSnapshot::indexPath($directory.'/settings');
        $seals = [];
        foreach ($paths as $key=>$path) {
            AsusUpdateSettingsIndex::protectedFile($path, $this->owner);
            $digest = @hash_file('sha256', $path);
            if (!is_string($digest)) throw new RuntimeException('capture_changed');
            $seals[$key] = $digest;
        }
        return $seals;
    }

    private static function report(string $id, string $state, ?string $code = null): array
    {
        return ['schema'=>1, 'state'=>$state, 'id'=>$id, 'installation_supported'=>false, 'code'=>$code];
    }

    /** Inspect capture progress only. A receipt alone grants no permission to install. */
    public function status(string $id, string $requestDigest): array
    {
        $relative = $this->relative($id, $requestDigest);
        $receipt = $this->read($relative, $id, $requestDigest);
        if ($receipt === null) return self::report($id, 'awaiting_capture');
        $state = $receipt['state'];
        if ($state === 'capturing' && !AsusUpdateLifecycle::alive($receipt['worker'])) $state = 'interrupted';
        return self::report($id, $state, $receipt['code']);
    }

    /** Return the sealed copies for a trusted launcher or hook. Caller owns the update lease. */
    public function evidence(string $id, string $requestDigest, bool $matchInstalled = false): array
    {
        $relative = $this->relative($id, $requestDigest);
        $raw = $this->store->readFile($relative.'/capture.json', 8192);
        $receipt = $this->read($relative, $id, $requestDigest);
        if ($receipt === null || $receipt['state'] !== 'captured' || $receipt['boot_id'] !== AsusUpdateStore::boot()) {
            throw new RuntimeException('capture_incomplete');
        }
        $directory = $this->store->path($relative.'/capture');
        try {
            if ($receipt['seals'] !== $this->seals($directory)) throw new RuntimeException('capture_changed');
            $manifest = AsusUpdateRollback::load($directory.'/successor', $this->owner);
            foreach (AsusUpdateSnapshot::backupFiles($directory.'/settings', $this->owner) as $_) {}
            $service = $this->lifecycle->checkpointState($directory.'/service-state');
            if ($matchInstalled) {
                $env = $this->environment->environment();
                if ($receipt['attestation_sha256'] !== AsusUpdateRollback::attest($env)['sha256']) {
                    throw new RuntimeException('capture_changed');
                }
                $this->verifyCopies($env, $directory);
            }
            if ($raw === null || $raw !== $this->store->readFile($relative.'/capture.json', 8192) ||
                $receipt !== $this->read($relative, $id, $requestDigest)) throw new RuntimeException('capture_changed');
            return ['digest'=>hash('sha256', $raw), 'directory'=>$directory, 'service'=>$service, 'successor'=>$manifest];
        } catch (RuntimeException $error) {
            throw new RuntimeException('capture_changed', 0, $error);
        }
    }

    public function capture(string $id, string $requestDigest): array
    {
        $relative = $this->relative($id, $requestDigest);
        $worker = AsusUpdateLifecycle::identity(getmypid());
        return (new AsusRollbackAdmission($this->store, $this->environment, $this->owner))->withAdmission(
            $id, $requestDigest, $worker, function(array $request, array $runtime, callable $recheck) use (
                $relative, $id, $requestDigest, $worker
            ): array {
                $directory = $this->store->path($relative.'/capture');
                $prior = $this->read($relative, $id, $requestDigest);
                $env = $this->environment->environment();
                $attestation = AsusUpdateRollback::attest($env);
                if ($attestation['version'] !== $request['installed_version'] ||
                    $attestation['architecture'] !== $request['architecture']) throw new RuntimeException('version_mismatch');
                if ($prior !== null) {
                    if ($prior['state'] !== 'captured') throw new RuntimeException('capture_incomplete');
                    try {
                        if ($prior['attestation_sha256'] !== $attestation['sha256'] || $prior['seals'] !== $this->seals($directory)) {
                            throw new RuntimeException('capture_changed');
                        }
                        $this->verifyCopies($env, $directory);
                    } catch (RuntimeException $error) {
                        throw new RuntimeException('capture_changed', 0, $error);
                    }
                    return self::report($id, 'captured');
                }
                if (@lstat($directory) !== false) throw new RuntimeException('capture_changed');
                $receipt = ['schema'=>1, 'id'=>$id, 'request_sha256'=>$requestDigest, 'boot_id'=>$request['boot_id'],
                    'worker'=>$worker, 'state'=>'capturing', 'attestation_sha256'=>$attestation['sha256'], 'seals'=>null, 'code'=>null];
                $this->write($relative, $receipt);
                try {
                    $this->store->directory($relative.'/capture');
                    $previousService = $this->lifecycle->checkpoint($directory.'/service-state');
                    AsusUpdateSnapshot::capture($env['opt'], $directory.'/settings', $this->owner);
                    $env['defaults'] = AsusUpdatePackage::manualRestoreDefaults($this->store->path($relative.'/restore-candidate.ipk'),
                        $env['opt'], $this->owner);
                    $postinst = "#!/bin/sh\nexec ".implode(' ', array_map('escapeshellarg',
                        [...$runtime['argv'], '--', 'restore-successor-finalize', $id]))."\n";
                    AsusUpdateRollback::capture($env, $directory.'/successor', $directory.'/settings', $postinst);
                    $this->syncCapture($directory);
                    $recheck();
                    $current = $this->environment->environment();
                    if (AsusUpdateRollback::attest($current) !== $attestation || $this->lifecycle->intent() !== $previousService['intent']) {
                        throw new RuntimeException('settings_changed');
                    }
                    $this->verifyCopies($current, $directory);
                    $receipt['seals'] = $this->seals($directory);
                    $receipt['state'] = 'captured';
                    $this->write($relative, $receipt);
                } catch (Throwable $error) {
                    $receipt['state'] = 'capture_failed';
                    $receipt['seals'] = null;
                    $receipt['code'] = AsusUpdatePrepare::code($error);
                    $this->write($relative, $receipt);
                    throw $error;
                }
                return self::report($id, 'captured');
            }
        );
    }

    private function verifyCopies(array $environment, string $directory): void
    {
        AsusUpdateRollback::verifyInstalled($environment, $directory.'/successor', $directory.'/settings');
        $this->lifecycle->checkpointState($directory.'/service-state');
    }
}
