<?php
require_once __DIR__.'/rollback-rebind.php';
require_once AsusManualRestoreApplication::path().'/update-manual-restore-guard.php';

/** Local request preparation only. A request never authorizes package installation. */
final class AsusManualRollbackRequest
{
    public function __construct(private AsusUpdateStore $store, private AsusUpdatePrepare $environment,
        private int $owner = 0, private ?Closure $stageRuntime = null, private ?Closure $admit = null,
        private ?string $panelId = null) {}

    private function archive(AsusUpdateCheckpoint $pins, array $entry): array
    {
        if ($entry['schema'] === 2) return $pins->pinnedMetadata($entry);

        // Legacy pins contain no metadata copy and still depend on their source operation.
        $relative = 'operations/'.$entry['source_operation'].'/rollback';
        $path = $this->store->path($relative);
        try {
            $manifest = AsusUpdateRollback::load($path, $this->owner);
            if ($manifest['version'] !== $entry['previous_version'] ||
                $manifest['architecture'] !== $entry['architecture'] || $manifest['foreign'] !== $entry['foreign'] ||
                $manifest['package']['size'] !== $entry['package']['size'] ||
                $manifest['package']['sha256'] !== $entry['package']['sha256'] || $manifest['metadata'] === []) {
                throw new RuntimeException('invalid_state');
            }
            $digest = hash_file('sha256', $path.'/snapshot.json');
            if ($digest === false) throw new RuntimeException('invalid_state');
            return ['relative'=>$relative.'/metadata', 'manifest_sha256'=>$digest, 'metadata'=>$manifest['metadata']];
        } catch (RuntimeException $error) {
            throw new RuntimeException('rollback_metadata_unavailable', 0, $error);
        }
    }

    private function copyMetadata(array $archive, string $stage): void
    {
        if (count($archive['metadata']) > 11) throw new RuntimeException('rollback_metadata_unavailable');
        $destination = $this->store->directory($stage.'/metadata');
        foreach ($archive['metadata'] as $name=>$proof) {
            $max = str_starts_with($name, 'busybox-') ? 1048576 : 131072;
            $path = $this->store->path($archive['relative'].'/'.$name);
            $stat = AsusUpdateSettingsIndex::protectedFile($path, $this->owner);
            if ($stat['size'] !== $proof['size'] || $stat['size'] > $max) {
                throw new RuntimeException('rollback_metadata_unavailable');
            }
            $raw = @file_get_contents($path, false, null, 0, $max + 1);
            if (!is_string($raw) || strlen($raw) !== $proof['size'] || !hash_equals($proof['sha256'], hash('sha256', $raw))) {
                throw new RuntimeException('rollback_metadata_unavailable');
            }
            $mask = umask(0077);
            try { $out = @fopen($destination.'/'.$name, 'xb'); } finally { umask($mask); }
            if (!$out) throw new RuntimeException('insufficient_space');
            try {
                if (fwrite($out, $raw) !== strlen($raw) || !fflush($out) || !fsync($out)) {
                    throw new RuntimeException('insufficient_space');
                }
            } finally { fclose($out); }
        }
    }

    public function prepare(string $installed, string $target, string $digest): array
    {
        foreach ([$installed, $target] as $version) {
            if (!preg_match('/^(?:[0-9]{1,6}\.){2}[0-9]{1,6}-asus[1-9][0-9]{0,5}\+b[1-9][0-9]{0,9}$/D', $version)) {
                throw new RuntimeException('invalid_request');
            }
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $digest)) throw new RuntimeException('invalid_request');
        $checkpoint = new AsusUpdateCheckpoint($this->store, $this->owner);
        return $checkpoint->withPreflight($this->environment, function(array $entry, $lease, callable $verify) use ($checkpoint, $installed, $target, $digest): array {
            if ($entry['installed_version'] !== $installed || $entry['previous_version'] !== $target ||
                !hash_equals($entry['package']['sha256'], $digest)) throw new RuntimeException('stale_revision');
            if ($this->admit !== null) ($this->admit)($entry);
            $archive = $this->archive($checkpoint, $entry);
            $stages = new AsusManualRollbackStage($this->store, $this->owner);
            $stages->makeRoom($lease);
            $this->store->directory('manual-restore');
            $id = bin2hex(random_bytes(16));
            if ($id === $entry['source_operation']) throw new RuntimeException('invalid_state');
            $stage = 'manual-restore/'.$id;
            if ($this->panelId !== null) $stages->bindWriter($id, $this->panelId);
            $directory = $this->store->directory($stage);
            try {
                $runtime = $directory.'/runtime';
                if ($this->stageRuntime !== null) ($this->stageRuntime)($runtime);
                else AsusUpdateRuntime::stage($runtime, [], $this->owner);
                $this->copyMetadata($archive, $stage);
                $rebound = (new AsusRollbackRebind($this->store, $this->owner))->stageHeld($id, $entry, $lease);
                if ($verify() !== $entry) throw new RuntimeException('stale_revision');
                $request = ['schema'=>1, 'state'=>'prepared', 'installation_supported'=>false,
                    'id'=>$id, 'boot_id'=>AsusUpdateStore::boot(), 'created_uptime'=>AsusUpdateStore::uptime(),
                    'source_operation'=>$entry['source_operation'], 'installed_version'=>$installed,
                    'target_version'=>$target, 'architecture'=>$entry['architecture'], 'source_sha256'=>$digest,
                    'runtime_sha256'=>$rebound['runtime_sha256'], 'artifact_sha256'=>$rebound['artifact_sha256'],
                    'data_sha256'=>$rebound['data_sha256'], 'owner_index'=>$entry['owner_index'],
                    'owner_receipts'=>array_intersect_key($entry['owner_receipts'], ['ark'=>true,'smartdns_draft'=>true]),
                    'foreign'=>$entry['foreign'], 'original_manifest_sha256'=>$archive['manifest_sha256'],
                    'original_metadata'=>$archive['metadata']];
                $raw = json_encode($request, JSON_THROW_ON_ERROR);
                $this->store->writeFile($stage.'/request.json', $raw);
                return $request + ['request_sha256'=>hash('sha256', $raw)];
            } catch (Throwable $error) {
                $stages->remove($stage);
                throw $error;
            }
        });
    }
}
