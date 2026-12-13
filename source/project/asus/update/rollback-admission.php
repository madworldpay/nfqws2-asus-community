<?php
require_once __DIR__.'/rollback-request.php';
require_once AsusManualRestoreApplication::path().'/update-guard.php';

/** Local admission to successor capture. No ticket, package call, or service transition. */
final class AsusRollbackAdmission
{
    private const SHA_KEYS = ['source_sha256','runtime_sha256','artifact_sha256','data_sha256',
        'foreign','original_manifest_sha256'];
    private const KEYS = ['schema','state','installation_supported','id','boot_id','created_uptime','source_operation',
        'installed_version','target_version','architecture','source_sha256','runtime_sha256','artifact_sha256',
        'data_sha256','owner_index','owner_receipts','foreign','original_manifest_sha256','original_metadata'];
    private const METADATA = ['control','conffiles','preinst','postinst','prerm','postrm','md5sums','sha256sums',
        'busybox-migration-aarch64-3.10','busybox-migration-armv7-2.6','busybox-migration-armv7-3.2'];

    public function __construct(private AsusUpdateStore $store, private AsusUpdatePrepare $environment,
        private int $owner = 0, private ?Closure $processInspector = null) {}

    private function privateDirectory(string $path): void
    {
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0177777) !== 0040700 || $stat['uid'] !== $this->owner) {
            throw new RuntimeException('invalid_state');
        }
    }

    private static function sha(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private function request(string $relative, string $id, string $digest, bool $unconsumed = true): array
    {
        if ($unconsumed && $this->store->readFile($relative.'/execution.json', 16384) !== null) {
            throw new RuntimeException('stale_request');
        }
        $raw = $this->store->readFile($relative.'/request.json');
        if ($raw === null || !hash_equals($digest, hash('sha256', $raw))) throw new RuntimeException('stale_request');
        $value = json_decode($raw, true, 16);
        if (!is_array($value) || array_keys($value) !== self::KEYS || $value['id'] !== $id ||
            $value['schema'] !== 1 || $value['state'] !== 'prepared' || $value['installation_supported'] !== false ||
            $value['boot_id'] !== AsusUpdateStore::boot() ||
            (!is_int($value['created_uptime']) && !is_float($value['created_uptime'])) ||
            !is_finite((float)$value['created_uptime']) || $value['created_uptime'] < 0 ||
            $value['created_uptime'] > AsusUpdateStore::uptime()) throw new RuntimeException('stale_request');
        foreach (self::SHA_KEYS as $key) if (!self::sha($value[$key])) throw new RuntimeException('stale_request');
        return $value;
    }

    /** Read a bound private generation throughout execution, including after consumption. */
    public function staged(string $id, string $requestDigest): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !self::sha($requestDigest)) throw new RuntimeException('invalid_request');
        $relative = 'manual-restore/'.$id;
        $directory = $this->store->path($relative);
        $this->privateDirectory($directory);
        $request = $this->request($relative, $id, $requestDigest, false);
        $runtime = AsusUpdateRuntime::load($directory.'/runtime', $this->owner);
        if (!hash_equals($request['runtime_sha256'], $runtime['digest'])) throw new RuntimeException('runtime_changed');
        $package = $this->store->path($relative.'/restore-candidate.ipk');
        $stat = AsusUpdateSettingsIndex::protectedFile($package, $this->owner);
        if ($stat['size'] < 1 || $stat['size'] > 67108864 ||
            !hash_equals($request['artifact_sha256'], (string)@hash_file('sha256', $package))) {
            throw new RuntimeException('invalid_package');
        }
        $this->verifyMetadata($directory.'/metadata', $request['original_metadata']);
        if ($request !== $this->request($relative, $id, $requestDigest, false)) throw new RuntimeException('stale_request');
        return [$request, $runtime];
    }

    private function process(?array $worker, string $boot, array $runtime, string $directory): void
    {
        if ($worker === null || !is_int($worker['pid'] ?? null) || $worker['pid'] <= 1 ||
            $worker['pid'] > 2147483647 || !is_string($worker['start_ticks'] ?? null) ||
            !preg_match('/^[1-9][0-9]{0,19}$/D', $worker['start_ticks']) || ($worker['boot_id'] ?? null) !== $boot ||
            ($worker['uid'] ?? null) !== $this->owner ||
            !in_array($worker['exe'] ?? null, [$runtime['argv'][0], $directory.'/runtime/php'], true)) {
            throw new RuntimeException('stale_process');
        }
        $pid = $worker['pid'];
        $actual = $this->processInspector !== null ? ($this->processInspector)($pid) : [
            'identity'=>AsusUpdateLifecycle::identity($pid), 'ancestor'=>AsusUpdateGuard::ancestor($pid),
        ];
        if (($actual['identity'] ?? null) !== $worker || ($actual['ancestor'] ?? null) !== true) {
            throw new RuntimeException('stale_process');
        }
    }

    private function verifyMetadata(string $directory, mixed $metadata): void
    {
        $this->privateDirectory($directory);
        if (!is_array($metadata) || $metadata === [] || count($metadata) > count(self::METADATA) ||
            array_diff(array_keys($metadata), self::METADATA)) throw new RuntimeException('rollback_metadata_unavailable');
        $names = @scandir($directory);
        if ($names === false || array_diff($names, ['.','..', ...array_keys($metadata)])) {
            throw new RuntimeException('rollback_metadata_unavailable');
        }
        foreach ($metadata as $name=>$proof) {
            $sizeLimit = str_starts_with($name, 'busybox-') ? 1048576 : 131072;
            $path = $directory.'/'.$name;
            if (!is_array($proof) || array_keys($proof) !== ['mode','size','sha256','uid','gid'] ||
                !is_int($proof['mode']) || $proof['mode'] < 0 || $proof['mode'] > 0777 ||
                !is_int($proof['size']) || $proof['size'] < 0 || $proof['size'] > $sizeLimit ||
                !self::sha($proof['sha256']) || $proof['uid'] !== $this->owner || !is_int($proof['gid']) || $proof['gid'] < 0) {
                throw new RuntimeException('rollback_metadata_unavailable');
            }
            try {
                $stat = AsusUpdateSettingsIndex::protectedFile($path, $this->owner);
            } catch (RuntimeException $error) {
                throw new RuntimeException('rollback_metadata_unavailable', 0, $error);
            }
            if ($stat['size'] !== $proof['size'] || !hash_equals($proof['sha256'], (string)@hash_file('sha256', $path))) {
                throw new RuntimeException('rollback_metadata_unavailable');
            }
        }
    }

    public function check(string $id, string $requestDigest, ?array $worker): array
    {
        return $this->withAdmission($id, $requestDigest, $worker, static fn(): array => [
            'schema'=>1, 'state'=>'admitted_for_capture', 'id'=>$id, 'request_sha256'=>$requestDigest,
            'installation_supported'=>false,
        ]);
    }

    /** Run staged coordinator work under the ordinary updater's exclusive lease. */
    public function withAdmission(string $id, string $requestDigest, ?array $worker, callable $work): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !self::sha($requestDigest)) throw new RuntimeException('invalid_request');
        $relative = 'manual-restore/'.$id;
        $directory = $this->store->path($relative);
        $this->privateDirectory(dirname($directory));
        $this->privateDirectory($directory);
        $request = $this->request($relative, $id, $requestDigest);
        $checkpoint = new AsusUpdateCheckpoint($this->store, $this->owner);
        return $checkpoint->withPreflight($this->environment, function(array $entry, $lease, callable $verify) use (
            $id, $request, $worker, $relative, $directory, $requestDigest, $work
        ): array {
            $expected = ['source_operation'=>$entry['source_operation'], 'installed_version'=>$entry['installed_version'],
                'target_version'=>$entry['previous_version'], 'architecture'=>$entry['architecture'],
                'source_sha256'=>$entry['package']['sha256'], 'owner_index'=>$entry['owner_index'],
                'owner_receipts'=>array_intersect_key($entry['owner_receipts'], ['ark'=>true,'smartdns_draft'=>true]),
                'foreign'=>$entry['foreign']];
            foreach ($expected as $name=>$value) if ($request[$name] !== $value) throw new RuntimeException('stale_request');
            $recheck = function() use ($directory, $relative, $request, $worker, $id, $requestDigest, $verify, $entry): array {
                [$current, $runtime] = $this->staged($id, $requestDigest);
                $this->process($worker, $request['boot_id'], $runtime, $directory);
                if ($current !== $request || $verify() !== $entry || $this->request($relative, $id, $requestDigest) !== $request) {
                    throw new RuntimeException('stale_request');
                }
                $this->process($worker, $request['boot_id'], $runtime, $directory);
                return $runtime;
            };
            return $work($request, $recheck(), $recheck);
        });
    }
}
