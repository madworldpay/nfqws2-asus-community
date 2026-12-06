<?php
require_once __DIR__.'/live-result.php';
require_once __DIR__.'/live-stage.php';

/** Caller holds the updater/configuration leases and owns ACK publication. */
final class AsusSmartDnsLiveCommit
{
    public function __construct(
        private AsusSmartDnsStore $store,
        private AsusSmartDnsLiveStage $stage,
        private AsusSmartDnsLiveResult $results,
        private AsusSmartDnsLifecycle $lifecycle,
        private Closure $installedArtifact,
        private ?Closure $directorySync = null,
    ) {}

    private static function nativeMatch(array $receipt, ?array $native): void
    {
        $engine = $receipt['engine'];
        $pointer = $receipt['pointer'];
        $expected = ['schema'=>'2','phase'=>'confirmed','boot_id'=>$receipt['boot_id'],
            'request_id'=>$receipt['guard_id'],'runtime_request_id'=>$receipt['runtime_request_id'],
            'runtime_port'=>(string)$engine['port'],'runtime_pid'=>(string)$engine['pid'],
            'runtime_ticks'=>$engine['start_ticks'],'runtime_pointer'=>implode(':',[$pointer['device'],$pointer['inode'],$pointer['sha256']]),
            'profile_hash'=>$engine['profile_sha256']];
        foreach ($expected as $field=>$value) {
            if (($native[$field] ?? null) !== $value) throw new RuntimeException('stale_state');
        }
    }

    private function archive(string $elf): string
    {
        $artifact = ($this->installedArtifact)();
        $sha = $artifact['sha256'] ?? null;
        $installedElf = $artifact['files']['smartdns']['sha256'] ?? null;
        if (!is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D', $sha) ||
            !is_string($installedElf) || !hash_equals($elf, $installedElf)) {
            throw new RuntimeException('engine_changed');
        }
        return $sha;
    }

    private function sync(): void
    {
        $path = $this->store->directory(false);
        if ($path === null) throw new RuntimeException('storage_unavailable');
        if ($this->directorySync !== null) {
            if (($this->directorySync)($path) === false) throw new RuntimeException('storage_unavailable');
            return;
        }
        $identity = static function(array|false $stat): ?array {
            return $stat === false ? null : array_intersect_key($stat, ['dev'=>true,'ino'=>true,'mode'=>true,'uid'=>true,'gid'=>true]);
        };
        clearstatcache(true, $path);
        $before = $identity(@lstat($path));
        if ($before === null) throw new RuntimeException('storage_unavailable');
        $directory = @fopen($path, 'rb');
        if (!$directory) throw new RuntimeException('storage_unavailable');
        try {
            if ($identity(fstat($directory)) !== $before || !fsync($directory)) throw new RuntimeException('storage_unavailable');
            clearstatcache(true, $path);
            if ($identity(@lstat($path)) !== $before) throw new RuntimeException('storage_unavailable');
        } finally { fclose($directory); }
    }

    public function reconcile(string $boot, string $guard, string $request, string $claimSha256, callable $nativeState): string
    {
        $receipt = $this->results->read($boot, $guard, $request, $claimSha256);
        if ($receipt === null) throw new RuntimeException('stale_state');
        $native = $nativeState();
        self::nativeMatch($receipt, $native);
        $elf = $receipt['engine']['elf_sha256'];
        $archive = $this->archive($elf);

        $view = $this->store->view();
        $job = $view['job'];
        $live = $view['live_operation'];
        $active = $view['active'];
        $backup = $active['backup_id'] ?? null;
        if (($job['state'] ?? null) !== 'confirmed' || ($job['request_id'] ?? null) !== $guard ||
            $backup === null || ($job['backup_id'] ?? null) !== $backup || $job['profile_hash'] !== $active['profile_hash'] ||
            ($live['request_id'] ?? null) !== $request) throw new RuntimeException('stale_state');
        $candidate = $this->stage->readProfile($request, $live['profile_hash']);
        $hash = $receipt['engine']['profile_sha256'];
        $committed = $receipt['phase'] === 'committed';
        $profile = $committed ? $candidate : $active['profile'];
        $state = $committed ? 'applied' : 'rolled_back';
        if (AsusSmartDnsProfile::hash($profile) !== $hash || (!$committed &&
            (($job['runtime_request_id'] ?? $guard) !== $receipt['runtime_request_id'] || $live['active_profile_hash'] !== $hash))) {
            throw new RuntimeException('stale_state');
        }
        $intent = $this->store->intent();
        if ($intent !== null && ($intent['source_request_id'] !== $guard || $intent['engine_sha'] !== $archive)) {
            throw new RuntimeException('stale_state');
        }
        if ($this->results->read($boot, $guard, $request, $claimSha256) !== $receipt || $nativeState() !== $native) {
            throw new RuntimeException('stale_state');
        }
        $code = !$committed && $live['state'] === 'rolled_back' ? $live['code'] : null;
        if ($committed) $this->store->commitLive($request, $profile, $native);
        else $this->store->finishLive($request, $state, $code);

        if ($this->archive($elf) !== $archive) throw new RuntimeException('engine_changed');
        $expectedIntent = ['schema_version'=>1,'profile'=>$profile,'profile_hash'=>$hash,
            'engine_sha'=>$archive,'source_request_id'=>$guard];
        if ($this->store->intent() !== $expectedIntent) $this->lifecycle->remember();
        $this->sync();

        if ($this->archive($elf) !== $archive) throw new RuntimeException('engine_changed');
        $verified = $this->store->view();
        $active = $verified['active'];
        $job = $verified['job'];
        $done = $verified['live_operation'];
        if (($active['profile'] ?? null) !== $profile || $active['profile_hash'] !== $hash || $active['backup_id'] !== $backup ||
            ($job['request_id'] ?? null) !== $guard || $job['state'] !== 'confirmed' || $job['profile_hash'] !== $hash ||
            $job['backup_id'] !== $backup || ($job['runtime_request_id'] ?? $guard) !== $receipt['runtime_request_id'] ||
            ($done['request_id'] ?? null) !== $request || $done['state'] !== $state || $done['code'] !== $code ||
            $done['profile_hash'] !== $live['profile_hash'] || $done['active_profile_hash'] !== $live['active_profile_hash'] ||
            $this->store->intent() !== $expectedIntent || $this->results->read($boot, $guard, $request, $claimSha256) !== $receipt ||
            $nativeState() !== $native) throw new RuntimeException('stale_state');

        return implode("\t",['1',$request,$boot,$guard,$receipt['result_sha256'],$receipt['result_device'],$receipt['result_inode']])."\n";
    }
}
