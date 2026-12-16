<?php
require_once __DIR__.'/update-lifecycle.php';

/** Separate authority for a single package-owned ASUS manual restore. */
final class AsusUpdateManualRestoreGuard
{
    private const MARKER = 'manual-active.json';
    private const TERMINAL = ['cancelled','restored','reverted'];
    private const RESTORING = ['restoring_original_services','restoring_target_services','restoring_successor_services'];
    private const QUIESCING = ['quiescing','successor_quiescing'];

    public function __construct(private AsusUpdateStore $store, private int $owner = 0,
        private string $opkg = '/opt/bin/opkg') {}

    private static function sha(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function descriptor(array $record): array
    {
        return ['schema'=>1, 'id'=>$record['id'], 'boot_id'=>$record['boot_id'],
            'request_sha256'=>$record['request_sha256'], 'capture_sha256'=>$record['capture_sha256']];
    }

    private function record(bool $includeTerminal = false): ?array
    {
        $raw = $this->store->readFile(self::MARKER, 1024);
        if ($raw === null) return null;
        $marker = json_decode($raw, true, 8);
        if (!is_array($marker) || array_keys($marker) !== ['schema','id','boot_id','request_sha256','capture_sha256'] ||
            $marker['schema'] !== 1 || !is_string($marker['id']) || !preg_match('/^[a-f0-9]{32}$/D', $marker['id']) ||
            !is_string($marker['boot_id']) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $marker['boot_id']) ||
            !self::sha($marker['request_sha256']) || !self::sha($marker['capture_sha256'])) {
            throw new RuntimeException('recovery_required');
        }
        $operation = 'manual-restore/'.$marker['id'].'/';
        $journal = $this->store->readFile($operation.'execution.json', 16384);
        // A pointer with no matching published operation cannot authorize or
        // reserve anything. A partially missing real generation fails closed.
        if ($journal === null && $this->store->readFile($operation.'request.json', 131072) === null &&
            $this->store->readFile($operation.'capture.json', 8192) === null) return null;
        $record = is_string($journal) ? json_decode($journal, true, 16) : null;
        $phases = [...self::TERMINAL, ...self::RESTORING, ...self::QUIESCING, 'target_ready', 'target_installing',
            'target_finalized', 'target_verified', 'successor_ready', 'successor_installing', 'successor_finalized',
            'successor_verified', 'recovery_required'];
        if (!is_array($record) || array_keys($record) !== ['schema','id','boot_id','request_sha256','capture_sha256',
                'worker','services','phase','target_manager','successor_manager','code'] ||
            $record['schema'] !== 1 || self::descriptor($record) !== $marker || !in_array($record['phase'], $phases, true)) {
            throw new RuntimeException('recovery_required');
        }
        if (!$includeTerminal && in_array($record['phase'], self::TERMINAL, true)) return null;
        foreach (['request'=>131072, 'capture'=>8192] as $file=>$limit) {
            $receipt = $this->store->readFile($operation.$file.'.json', $limit);
            if ($receipt === null || !hash_equals($marker[$file.'_sha256'], hash('sha256', $receipt))) {
                throw new RuntimeException('recovery_required');
            }
        }
        if ($raw !== $this->store->readFile(self::MARKER, 1024) ||
            $journal !== $this->store->readFile($operation.'execution.json', 16384)) {
            throw new RuntimeException('busy');
        }
        return $record;
    }

    /** A terminal journal is only disposable while its exact native receipts still agree. */
    public function completedStage(string $id): ?array
    {
        $record = $this->record(true);
        if ($record === null || $record['id'] !== $id || !in_array($record['phase'], self::TERMINAL, true)) return null;
        $target = $record['target_manager'] !== null;
        $successor = $record['successor_manager'] !== null;
        if ($record['phase'] === 'cancelled' ? $target || $successor : !$target || $successor !== ($record['phase'] === 'reverted'))
            return null;
        $path = 'manual-restore/'.$id.'/';
        foreach (['request'=>131072, 'capture'=>8192] as $file=>$limit) {
            $receipt = json_decode($this->store->readFile($path.$file.'.json', $limit) ?? '', true, 16);
            if (($receipt['id'] ?? null) !== $id || ($receipt['schema'] ?? null) !== 1 ||
                ($receipt['boot_id'] ?? null) !== $record['boot_id']) return null;
            if ($file === 'capture' && (($receipt['request_sha256'] ?? null) !== $record['request_sha256'] ||
                ($receipt['state'] ?? null) !== 'captured')) return null;
        }
        return $record;
    }

    /** Caller holds the updater lease and has durably saved the execution journal. */
    public function claim(array $record): void
    {
        $current = $this->record();
        $marker = self::descriptor($record);
        if ($current !== null && self::descriptor($current) !== $marker) throw new RuntimeException('busy');
        $raw = json_encode($marker, JSON_THROW_ON_ERROR);
        if ($this->store->readFile(self::MARKER, 1024) !== $raw) {
            $this->store->writeFile(self::MARKER, $raw);
            foreach ([$this->store->path(self::MARKER), $this->store->path()] as $path) {
                $file = @fopen($path, 'rb');
                if (!$file) throw new RuntimeException('insufficient_space');
                try { if (!fsync($file)) throw new RuntimeException('insufficient_space'); }
                finally { fclose($file); }
            }
        }
        if ($this->record() !== $record) throw new RuntimeException('stale_execution');
    }

    public function assertIdle(): void
    {
        $record = $this->record();
        if ($record === null) return;
        $worker = $record['worker'];
        if (is_array($worker) && AsusUpdateLifecycle::alive($worker)) throw new RuntimeException('busy');
        throw new RuntimeException('recovery_required');
    }

    private function installer(array $record): bool
    {
        $role = match($record['phase']) {
            'target_installing'=>'target_manager', 'successor_installing'=>'successor_manager', default=>null,
        };
        if ($role === null || !is_array($record[$role])) return false;
        $identity = $record[$role];
        $exe = realpath($this->opkg);
        return is_int($identity['pid'] ?? null) && $exe !== false && ($identity['uid'] ?? null) === $this->owner &&
            ($identity['boot_id'] ?? null) === $record['boot_id'] &&
            ($identity['exe'] ?? null) === $this->store->path('manual-restore/'.$record['id'].'/runtime/update-launch') &&
            AsusUpdateLifecycle::identity($identity['pid']) === array_replace($identity, ['exe'=>$exe]) &&
            AsusUpdateGuard::ancestor($identity['pid']);
    }

    public function authorize(string $action): bool
    {
        $record = $this->record();
        if ($record === null || $record['boot_id'] !== AsusUpdateStore::boot()) return false;
        $worker = $record['worker'];
        $root = $this->store->path('manual-restore/'.$record['id'].'/runtime').'/';
        if (!is_array($worker) || ($worker['uid'] ?? null) !== $this->owner || ($worker['boot_id'] ?? null) !== $record['boot_id'] ||
            !is_string($worker['exe'] ?? null) ||
            ($worker['exe'] !== $root.'php' && !preg_match('~^'.preg_quote($root,'~').'lib/ld[a-zA-Z0-9_.-]+$~D', $worker['exe'])) ||
            !AsusUpdateLifecycle::alive($worker) || !AsusUpdateGuard::ancestor($worker['pid'])) return false;
        try {
            $lease = $this->store->lease('apply.lock', true);
            fclose($lease);
            return false;
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'busy') throw $error;
        }
        $quiescing = in_array($record['phase'], self::QUIESCING, true);
        $restoring = in_array($record['phase'], self::RESTORING, true);
        return match($action) {
            'core-stop' => $quiescing,
            'web-stop','dns-restore' => $quiescing || $this->installer($record),
            'hook-prerm' => $this->installer($record),
            'core-start' => $restoring && in_array($record['services']['core'] ?? null, ['running','waiting_for_wan'], true),
            'web-start' => $restoring && ($record['services']['web'] ?? null) === true,
            'dns-resume' => $restoring && ($record['services']['dns'] ?? null) === 'smartdns',
            default => false,
        };
    }
}

/** Fixed-size custody of the active restore generation; only the held preparer can retire it. */
final class AsusManualRollbackStage
{
    private const ACTIVE = 'manual-restore';
    private const RETIRED = 'manual-retired';
    private const RECEIPT = 'manual-retired.json';
    private const WRITER = 'manual-stage-writer.json';
    // The full stage includes runtime, owner copies and package-manager recovery payload.
    private const TREE_DEPTH = 24;
    private const TREE_ENTRIES = 16384;

    public function __construct(private AsusUpdateStore $store, private int $owner = 0) {}

    private static function id(mixed $id): bool
    { return is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1; }

    private function present(string $relative): bool
    {
        $path = $this->store->path($relative);
        clearstatcache(true, $path);
        return @lstat($path) !== false;
    }

    private function children(string $relative): array
    {
        if (!$this->present($relative)) return [];
        return $this->directoryChildren($this->store->path($relative));
    }

    private function directoryChildren(string $path, bool $quarantined = false): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $mask = $quarantined ? 0177022 : 0177777;
        $expected = $quarantined ? 0040000 : 0040700;
        if (!$stat || ($stat['mode'] & $mask) !== $expected || $stat['uid'] !== $this->owner)
            throw new RuntimeException('invalid_state');
        $files = @scandir($path);
        if ($files === false) throw new RuntimeException('invalid_state');
        return array_values(array_diff($files, ['.', '..']));
    }

    private function json(string $relative, int $limit): ?array
    {
        $raw = $this->store->readFile($relative, $limit);
        if ($raw === null) return null;
        $value = json_decode($raw, true, 16);
        if (!is_array($value)) throw new RuntimeException('invalid_state');
        return $value;
    }

    private function alive(mixed $identity, string $boot): bool
    {
        if (!is_array($identity) || array_keys($identity) !== ['pid','start_ticks','boot_id','exe','uid'] ||
            !is_int($identity['pid']) || $identity['pid'] < 2 || $identity['pid'] > 2147483647 ||
            !is_string($identity['start_ticks']) || !preg_match('/^[1-9][0-9]{0,19}$/D', $identity['start_ticks']) ||
            $identity['boot_id'] !== $boot || !is_string($identity['exe']) || $identity['uid'] !== $this->owner) {
            throw new RuntimeException('invalid_state');
        }
        if ($boot !== AsusUpdateStore::boot()) return false;
        // The native launcher execs opkg. Owner, PID and start ticks remain fixed across exec.
        $proc = '/proc/'.$identity['pid'];
        $raw = @file_get_contents($proc.'/stat');
        if ($raw === false && !is_dir($proc)) return false;
        $fields = is_string($raw) && preg_match('/^\d+ \(.*\) (.*)$/sD', trim($raw), $parts)
            ? preg_split('/\s+/', trim($parts[1])) : [];
        return !isset($fields[19]) || $fields[19] === $identity['start_ticks'] && !in_array($fields[0], ['Z','X'], true);
    }

    private function abandoned(string $id): bool
    {
        $writer = $this->json(self::WRITER, 4096);
        if ($writer === null || array_keys($writer) !== ['schema','stage','panel','worker'] || $writer['schema'] !== 1 ||
            $writer['stage'] !== $id || !self::id($writer['panel'])) return false;
        $panel = $this->json('manual-panel/'.$writer['panel'].'.json', 4096);
        $boot = $panel['boot'] ?? null;
        if (!is_string($boot) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $boot) ||
            ($panel['id'] ?? null) !== $writer['panel'] || ($panel['worker'] ?? null) !== $writer['worker'] ||
            !in_array($panel['state'] ?? null, ['preparing','applying','failed'], true) || $this->alive($writer['worker'], $boot)) return false;
        $staged = $panel['staged'] ?? null;
        if ($staged !== null) {
            if (!is_array($staged) || array_keys($staged) !== ['id','sha256','child'] || $staged['id'] !== $id ||
                !is_string($staged['sha256']) || $staged['child'] !== null && $this->alive($staged['child'], $boot)) return false;
            $request = $this->store->readFile(self::ACTIVE.'/'.$id.'/request.json', 131072);
            if ($request === null || !hash_equals(hash('sha256', $request), $staged['sha256'])) return false;
        } elseif ($panel['state'] === 'applying') return false;
        $marker = $this->json('manual-active.json', 1024);
        if (($marker['id'] ?? null) === $id) return false;
        foreach (['capture','capture.json','execution.lock','execution.json'] as $name) {
            if ($this->present(self::ACTIVE.'/'.$id.'/'.$name)) return false;
        }
        return true;
    }

    private function obsolete(string $id): ?array
    {
        if (!self::id($id)) return null;
        $guard = new AsusUpdateManualRestoreGuard($this->store, $this->owner);
        $guard->assertIdle();
        $record = $guard->completedStage($id);
        if ($record === null) return $this->abandoned($id)
            ? ['schema'=>1,'id'=>$id,'phase'=>'before_activation','execution_sha256'=>null] : null;
        $runtime = $this->store->path(self::ACTIVE.'/'.$id.'/runtime').'/';
        $workerExe = $record['worker']['exe'] ?? null;
        if ($workerExe !== $runtime.'php' && (!is_string($workerExe) ||
            !preg_match('~^'.preg_quote($runtime, '~').'lib/ld[a-zA-Z0-9_.-]+$~D', $workerExe))) return null;
        foreach (['target_manager','successor_manager'] as $key) {
            if ($record[$key] !== null && ($record[$key]['exe'] ?? null) !== $runtime.'update-launch') return null;
        }
        foreach (['worker','target_manager','successor_manager'] as $key) {
            if ($record[$key] !== null && $this->alive($record[$key], $record['boot_id'])) return null;
        }
        $raw = $this->store->readFile(self::ACTIVE.'/'.$id.'/execution.json', 16384);
        if ($raw === null || json_decode($raw, true, 16) !== $record) return null;
        return ['schema'=>1,'id'=>$id,'phase'=>$record['phase'],'execution_sha256'=>hash('sha256', $raw)];
    }

    public function available(): bool
    {
        try {
            $this->retiredStage();
            $active = $this->children(self::ACTIVE);
            return $active === [] || count($active) === 1 && $this->obsolete($active[0]) !== null;
        } catch (RuntimeException $error) { return false; }
    }

    private function retiredStage(): ?string
    {
        $retired = $this->children(self::RETIRED);
        if ($retired === []) return null;
        $receipt = $this->json(self::RECEIPT, 4096);
        if (count($retired) !== 1 || !self::id($retired[0]) || $receipt === null ||
            array_keys($receipt) !== ['schema','id','phase','execution_sha256'] || $receipt['schema'] !== 1 ||
            $receipt['id'] !== $retired[0] || $this->present(self::ACTIVE.'/'.$retired[0])) {
            throw new RuntimeException('invalid_state');
        }
        $phase = $receipt['phase'];
        $digest = $receipt['execution_sha256'];
        if ($phase === 'before_activation' ? $digest !== null :
            !in_array($phase, ['restored','reverted','cancelled'], true) || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw new RuntimeException('invalid_state');
        }
        return self::RETIRED.'/'.$retired[0];
    }

    private function sync(string $path): void
    {
        $file = @fopen($path, 'rb');
        if (!$file) throw new RuntimeException('insufficient_space');
        try { if (!fsync($file)) throw new RuntimeException('insufficient_space'); } finally { fclose($file); }
    }

    private function publish(string $relative, array $value): void
    {
        $this->store->writeFile($relative, json_encode($value, JSON_THROW_ON_ERROR));
        $this->sync($this->store->path($relative));
        $this->sync($this->store->path());
    }

    /** Caller holds the updater lease. Publish custody before creating the stage. */
    public function bindWriter(string $id, string $panelId): void
    {
        if (!self::id($id) || !self::id($panelId)) throw new RuntimeException('invalid_request');
        $worker = AsusUpdateLifecycle::identity(getmypid());
        $panel = $this->json('manual-panel/'.$panelId.'.json', 4096);
        if ($this->store->readFile('manual-panel-current.json', 32) !== $panelId || ($panel['state'] ?? null) !== 'preparing' ||
            $worker === null || $worker['uid'] !== $this->owner || ($panel['worker'] ?? null) !== $worker) {
            throw new RuntimeException('stale_request');
        }
        $this->publish(self::WRITER, ['schema'=>1,'stage'=>$id,'panel'=>$panelId,'worker'=>$worker]);
    }

    /** Caller holds the exclusive updater lease; active phase and child checks also hold the short panel lock. */
    public function makeRoom($lease): void
    {
        $held = is_resource($lease) ? fstat($lease) : false;
        if ($this->store->readFile('apply.lock', 0) === null || !$held) throw new RuntimeException('busy');
        $named = lstat($this->store->path('apply.lock'));
        if (!$named || $held['dev'] !== $named['dev'] || $held['ino'] !== $named['ino'] ||
            !flock($lease, LOCK_EX | LOCK_NB)) throw new RuntimeException('busy');
        $this->purgeRetired($this->retiredStage());
        $retired = $this->store->withRetryLock(function(): ?string {
            $active = $this->children(self::ACTIVE);
            if ($active === []) return null;
            $receipt = count($active) === 1 ? $this->obsolete($active[0]) : null;
            if ($receipt === null) throw new RuntimeException('busy');
            $from = self::ACTIVE.'/'.$active[0];
            $this->tree($from);
            $retiredRoot = $this->store->directory(self::RETIRED);
            $this->publish(self::RECEIPT, $receipt);
            $to = self::RETIRED.'/'.$active[0];
            if (!rename($this->store->path($from), $this->store->path($to))) throw new RuntimeException('invalid_state');
            $this->sync($this->store->path(self::ACTIVE));
            $this->sync($retiredRoot);
            return $to;
        });
        $this->purgeRetired($retired);
    }

    private function purgeRetired(?string $relative): void
    {
        if ($relative === null) return;
        $this->remove($relative);
        $this->sync($this->store->path(self::RETIRED));
    }

    private function quarantinedDirectory(string $name): bool
    {
        return preg_match('~^quarantine/(?:migration|relay)-[a-f0-9]{16}$~D', $name) === 1 ||
            preg_match('~^quarantine/migration-[a-f0-9]{16}/(?:(?:snapshot|stage\.[1-9][0-9]*)(?:/(?:lists|blobs)(?:/[a-zA-Z0-9_.@+-]+)*)?|(?:blob-snapshot|blob-stage\.[1-9][0-9]*)(?:/blobs(?:/[a-zA-Z0-9_.@+-]+)*)?)$~D', $name) === 1;
    }

    private function verifyQuarantinedFile(string $name, string $path, array $stat, array $index): void
    {
        $meta = $index[$name] ?? null;
        $mutable = preg_match('~^quarantine/migration-[a-f0-9]{16}/(?:snapshot|stage\.[1-9][0-9]*)/lists/[a-zA-Z0-9_.-]+$~D', $name) === 1;
        if (!preg_match('~^quarantine/(?:(?:default|owner)-[a-f0-9]{16}|relay-[a-f0-9]{16}/(?:metadata\.json|file)|migration-[a-f0-9]{16}/.+)$~D', $name) ||
            !is_array($meta) || array_keys($meta) !== ['mode','size','sha256','uid'] || ($stat['mode'] & 0177000) !== 0100000 ||
            (!$mutable && ($stat['mode'] & 0022) !== 0) || $stat['nlink'] !== 1 ||
            ($stat['uid'] !== $this->owner && !($mutable && $stat['uid'] === 65534)) || $stat['uid'] !== $meta['uid'] ||
            ($stat['mode'] & 0777) !== $meta['mode'] || $stat['size'] !== $meta['size'] || $stat['size'] > 67108864 ||
            !is_string($meta['sha256']) || !preg_match('/^[a-f0-9]{64}$/D', $meta['sha256']) ||
            @hash_file('sha256', $path) !== $meta['sha256']) throw new RuntimeException('invalid_state');
    }

    private function tree(string $relative): array
    {
        $paths = [];
        $root = $this->store->path($relative);
        $settings = $root.'/capture/settings/etc/';
        $successor = $root.'/capture/successor';
        $quarantine = $successor.'/quarantine/';
        $migration = $successor.'/aux/migration/';
        $index = [];
        if ($this->present($relative.'/capture/successor/quarantine')) {
            $receipt = $this->json($relative.'/capture/successor/cleanup-index.json', NfqwsUpdateSnapshotLimits::ASUS_ROLLBACK_JSON);
            if ($receipt === null || array_keys($receipt) !== ['files'] || !is_array($receipt['files']) ||
                count($receipt['files']) > NfqwsUpdateSnapshotLimits::ASUS_ROLLBACK_INDEX_FILES) throw new RuntimeException('invalid_state');
            $index = $receipt['files'];
        }
        $walk = function(string $directory, int $depth) use (&$walk, &$paths, $settings, $migration, $successor, $quarantine, $index): void {
            if ($depth > self::TREE_DEPTH || count($paths) >= self::TREE_ENTRIES) throw new RuntimeException('invalid_state');
            $children = $this->directoryChildren($directory, str_starts_with($directory, $quarantine));
            if ($directory === $successor && in_array('cleanup-index.json', $children, true)) {
                // A failed purge can resume with the original proof until all quarantine files are gone.
                $children = [...array_diff($children, ['cleanup-index.json']), 'cleanup-index.json'];
            }
            foreach ($children as $name) {
                $path = $directory.'/'.$name;
                $quarantined = str_starts_with($path, $quarantine);
                $pattern = str_starts_with($path, $migration) || str_starts_with($path, $quarantine.'migration-')
                    ? '/^[a-zA-Z0-9_.@+-]{1,128}$/D' : '/^[a-zA-Z0-9_.+-]{1,128}$/D';
                if (!preg_match($pattern, $name)) throw new RuntimeException('invalid_state');
                AsusUpdateStore::noLinks($path);
                $stat = lstat($path);
                if (!$stat || count($paths) >= self::TREE_ENTRIES) throw new RuntimeException('invalid_state');
                $mode = $stat['mode'] & 0177777;
                if ($quarantined) {
                    $indexed = substr($path, strlen($successor) + 1);
                    if (($mode & 0170000) === 0040000) {
                        if (!$this->quarantinedDirectory($indexed)) throw new RuntimeException('invalid_state');
                        $walk($path, $depth + 1);
                    } else {
                        $this->verifyQuarantinedFile($indexed, $path, $stat, $index);
                        $paths[$path] = false;
                    }
                    continue;
                }
                if ($stat['uid'] !== $this->owner) throw new RuntimeException('invalid_state');
                if ($mode === 0040700) $walk($path, $depth + 1);
                else {
                    // Private settings copies retain the original permissions for restore.
                    $snapshot = str_starts_with($path, $settings) && ($mode & 0177000) === 0100000;
                    if ((!$snapshot && !in_array($mode, [0100600,0100700], true)) || $stat['nlink'] !== 1)
                        throw new RuntimeException('invalid_state');
                    $paths[$path] = false;
                }
            }
            $paths[$directory] = true;
        };
        $walk($root, 0);
        return $paths;
    }

    public function remove(string $relative): void
    {
        if (preg_match('~^(?:manual-restore|manual-retired)/[a-f0-9]{32}$~D', $relative) !== 1) throw new RuntimeException('invalid_request');
        foreach ($this->tree($relative) as $path=>$directory) {
            if ($directory ? !@rmdir($path) : !@unlink($path)) throw new RuntimeException('invalid_state');
        }
    }
}
