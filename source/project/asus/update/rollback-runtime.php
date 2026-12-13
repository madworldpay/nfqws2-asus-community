<?php
require_once __DIR__.'/rollback-execution.php';
require_once AsusManualRestoreApplication::path().'/update-manual-restore-guard.php';

/** Host-specific service transitions and target package finalization. */
interface AsusManualRestoreHost
{
    public function admit(array $request, string $operation): void;
    /** @return array{dns:'native'|'smartdns',core:'running'|'waiting_for_wan'|'stopped',web:bool,dns_profile_hash:?string} */
    public function services(): array;
    public function quiesce(): void;
    public function quiesced(): bool;
    public function restoreServices(array $services, string $serviceCheckpoint): void;
    public function healthy(): bool;
    public function finalizeTarget(array $request, string $operation, string $settings): void;
    public function verifyTarget(array $request, string $operation): void;
}

/** Closed operation shared by its staged coordinator, native preflight and opkg hooks. */
final class AsusManualRollbackRuntime
{
    private AsusManualRollbackExecution $journal;
    private AsusRollbackAdmission $admission;
    private AsusManualRollbackWorker $capture;
    private AsusUpdateManualRestoreGuard $guard;

    public function __construct(private AsusUpdateStore $store, private AsusUpdatePrepare $environment,
        AsusUpdateLifecycle $lifecycle, private AsusManualRestoreHost $host, private int $owner = 0,
        private string $opkg = '/opt/bin/opkg')
    {
        $this->journal = new AsusManualRollbackExecution($store, $owner);
        $this->admission = new AsusRollbackAdmission($store, $environment, $owner);
        $this->capture = new AsusManualRollbackWorker($store, $environment, $lifecycle, $owner);
        $this->guard = new AsusUpdateManualRestoreGuard($store, $owner, $opkg);
    }

    private function path(string $id): string { return $this->store->path($this->journal->relative($id)); }

    private function phase(array $record, string $phase, array $fields = []): array
    {
        $next = array_replace($record, ['phase'=>$phase], $fields);
        $this->journal->write($record['id'], $record, $next);
        return $next;
    }

    private function state(string $id): array
    {
        $value = $this->journal->read($id);
        if ($value === null || $value['boot_id'] !== AsusUpdateStore::boot()) throw new RuntimeException('stale_execution');
        return $value;
    }

    private function stagedProcess(?array $current, string $id, array $runtime): array
    {
        if ($current === null || $current['uid'] !== $this->owner || !in_array($current['exe'],
            [$runtime['argv'][0], $this->path($id).'/runtime/php'], true)) throw new RuntimeException('stale_process');
        return $current;
    }

    private function bound(string $id): array
    {
        $record = $this->state($id);
        [$request, $runtime] = $this->admission->staged($id, $record['request_sha256']);
        $this->stagedProcess(AsusUpdateLifecycle::identity(getmypid()), $id, $runtime);
        $this->stagedProcess($record['worker'], $id, $runtime);
        if (!AsusUpdateLifecycle::alive($record['worker']) || !AsusUpdateGuard::ancestor($record['worker']['pid'])) {
            throw new RuntimeException('stale_process');
        }
        try {
            $probe = $this->store->lease('apply.lock', true);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'busy') throw $error;
        }
        if (isset($probe)) {
            fclose($probe);
            throw new RuntimeException('stale_execution');
        }
        $evidence = $this->capture->evidence($id, $record['request_sha256']);
        if ($record['capture_sha256'] !== $evidence['digest']) throw new RuntimeException('capture_changed');
        return [$record, $request, $evidence];
    }

    private function managerGone(?array $identity): void
    {
        if ($identity === null) return;
        $proc = '/proc/'.$identity['pid'];
        $raw = @file_get_contents($proc.'/stat');
        if ($raw === false && !is_dir($proc)) return;
        $fields = is_string($raw) && preg_match('/^\d+ \(.*\) (.*)$/sD', trim($raw), $parts)
            ? preg_split('/\s+/', trim($parts[1])) : [];
        if (!isset($fields[19]) ||
            $fields[19] === $identity['start_ticks'] && !in_array($fields[0], ['Z','X'], true)) {
            throw new RuntimeException('opkg_busy');
        }
    }

    private function launcher(string $id): array
    {
        $status = @file_get_contents('/proc/self/status');
        if (!is_string($status) || !preg_match('/^PPid:\s+([1-9][0-9]*)$/m', $status, $match)) {
            throw new RuntimeException('stale_process');
        }
        $process = AsusUpdateLifecycle::identity((int)$match[1]);
        if ($process === null || $process['uid'] !== $this->owner || $process['exe'] !== $this->path($id).'/runtime/update-launch') {
            throw new RuntimeException('stale_process');
        }
        return $process;
    }

    private function guardedManager(?array $before): void
    {
        $binary = realpath($this->opkg);
        $process = $before === null ? null : AsusUpdateLifecycle::identity($before['pid']);
        if ($process === null || $binary === false || $process !== array_replace($before, ['exe'=>$binary]) ||
            !AsusUpdateGuard::ancestor($process['pid'])) throw new RuntimeException('stale_process');
    }

    private function quiesced(): void
    {
        if (!$this->host->quiesced()) throw new RuntimeException('dns_restore_required');
    }

    /** Called by the staged PHP child while the native launcher owns opkg's POSIX lock. */
    public function preflight(string $id, string $mode): void
    {
        if (!in_array($mode, ['target','successor','verify'], true)) throw new RuntimeException('invalid_request');
        $installer = $this->launcher($id);
        [$record, $request, $evidence] = $this->bound($id);
        $this->quiesced();
        if ($mode === 'verify') {
            $role = match($record['phase']) {
                'target_finalized'=>'target', 'successor_finalized'=>'successor',
                default=>throw new RuntimeException('invalid_state'),
            };
            $this->managerGone($record[$role.'_manager']);
            $env = $this->environment->environment();
            if ($env['pending'] || $env['installed'] !== $request[$role === 'target' ? 'target_version' : 'installed_version']) {
                throw new RuntimeException('version_mismatch');
            }
            if ($role === 'target') {
                AsusUpdateRollback::assertForeign($env, ['version'=>$request['target_version'],
                    'architecture'=>$request['architecture'], 'foreign'=>$request['foreign']]);
                $this->host->verifyTarget($request, $this->path($id));
            } else {
                AsusUpdateRollback::verifyInstalled($env, $evidence['directory'].'/successor', $evidence['directory'].'/settings');
            }
            $this->phase($record, $role.'_verified');
            return;
        }
        if ($record['phase'] !== $mode.'_ready') throw new RuntimeException('invalid_state');
        if ($mode === 'target') {
            $this->capture->evidence($id, $record['request_sha256'], true);
        } else {
            $this->managerGone($record['target_manager']);
            $this->managerGone($record['successor_manager']);
            $env = $this->environment->rollbackEnvironment();
            $env['candidate_version'] = $request['target_version'];
            AsusUpdateRollback::assertForeign($env, $evidence['successor']);
        }
        $this->phase($record, $mode.'_installing', [$mode.'_manager'=>$installer]);
    }

    /** Called only by the sealed package's postinst while the exact manager is alive. */
    public function finalize(string $id, string $role): void
    {
        if (!in_array($role, ['target','successor'], true)) throw new RuntimeException('invalid_request');
        [$record, $request, $evidence] = $this->bound($id);
        if ($record['phase'] !== $role.'_installing') throw new RuntimeException('stale_execution');
        $this->guardedManager($record[$role.'_manager']);
        $settings = $evidence['directory'].'/settings';
        if ($role === 'target') {
            $env = $this->environment->rollbackEnvironment();
            $env['candidate_version'] = $request['installed_version'];
            AsusUpdateRollback::assertForeign($env, ['version'=>$request['target_version'],
                'architecture'=>$request['architecture'], 'foreign'=>$request['foreign']]);
            $this->host->finalizeTarget($request, $this->path($id), $settings);
        } else {
            $env = $this->environment->rollbackEnvironment();
            $env['candidate_version'] = $request['target_version'];
            AsusUpdateRollback::finalize($env, $evidence['directory'].'/successor', $settings);
        }
        $this->phase($record, $role.'_finalized');
    }

    private function launch(string $id, string $mode): void
    {
        $argv = [$this->path($id).'/runtime/update-launch', $id, $mode];
        $mask=umask(0077);
        try {
            $process = @proc_open($argv,
                [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']], $pipes, '/');
        } finally {umask($mask);}
        if (!is_resource($process)) throw new RuntimeException('launch_failed');
        $status = proc_close($process);
        if ($status === 73 && ($mode === 'verify' || $this->state($id)['phase'] === $mode.'_ready')) {
            throw new RuntimeException('opkg_busy');
        }
        if ($status !== 0) throw new RuntimeException('install_failed');
    }

    private function restoreServices(array $record, array $evidence): void
    {
        $this->host->restoreServices($record['services'], $evidence['directory'].'/service-state');
        if ($this->host->services() !== $record['services'] || !$this->host->healthy()) {
            throw new RuntimeException('web_health_failed');
        }
    }

    private function summary(array $record): array
    { return ['id'=>$record['id'], 'state'=>$record['phase'], 'code'=>$record['code']]; }

    /** A private reader for an exact staged request, including after a reboot. */
    public function receipt(string $id,string $requestDigest):array
    {
        $operation=$this->journal->relative($id);
        $execution=$this->store->readFile($operation.'/execution.json',16384);
        $record=$this->journal->read($id);
        $request=$this->store->readFile($operation.'/request.json',131072);
        $capture=$this->store->readFile($operation.'/capture.json',8192);
        if($record===null||$record['request_sha256']!==$requestDigest||$request===null||$capture===null||$execution===null||
            !hash_equals($requestDigest,hash('sha256',$request))||
            !hash_equals($record['capture_sha256'],hash('sha256',$capture))||
            $execution!==$this->store->readFile($operation.'/execution.json',16384)||
            $record!==$this->journal->read($id))throw new RuntimeException('stale_execution');
        $request=json_decode($request,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($request)||($request['id']??null)!==$id||($request['boot_id']??null)!==$record['boot_id'])
            throw new RuntimeException('stale_execution');
        $version=match($record['phase']){
            'restored'=>$request['target_version'],
            'cancelled','reverted'=>$request['installed_version'],
            default=>null,
        };
        return ['schema'=>1]+$this->summary($record)+['installed_version'=>$version,
            'request_sha256'=>$requestDigest,'execution_sha256'=>hash('sha256',$execution)];
    }

    private function backOut(string $id, array $evidence, Throwable $failure): array
    {
        $record = $this->state($id);
        $code = AsusUpdatePrepare::code($failure);
        try {
            if ($record['target_manager'] === null) {
                $this->capture->evidence($id, $record['request_sha256'], true);
                $record = $this->phase($record, 'restoring_original_services', ['code'=>$code]);
                $this->restoreServices($record, $evidence);
                return $this->phase($record, 'cancelled');
            }
            $this->managerGone($record['target_manager']);
            $this->managerGone($record['successor_manager']);
            $record = $this->phase($record, 'successor_quiescing', ['code'=>$code]);
            $this->host->quiesce();
            $this->quiesced();
            $this->phase($record, 'successor_ready');
            $this->launch($id, 'successor');
            $this->launch($id, 'verify');
            $record = $this->state($id);
            if ($record['phase'] !== 'successor_verified') throw new RuntimeException('rollback_failed');
            $record = $this->phase($record, 'restoring_successor_services');
            $this->restoreServices($record, $evidence);
            return $this->phase($record, 'reverted');
        } catch (Throwable $error) {
            return $this->phase($this->state($id), 'recovery_required', ['code'=>AsusUpdatePrepare::code($error)]);
        }
    }

    public function run(string $id, string $requestDigest): array
    {
        $worker = AsusUpdateLifecycle::identity(getmypid());
        return $this->admission->withAdmission($id, $requestDigest, $worker, function (array $request, array $runtime,
            callable $recheck) use ($id, $requestDigest, $worker): array {
            $this->stagedProcess($worker, $id, $runtime);
            $this->host->admit($request, $this->path($id));
            $recheck();
            $services = $this->host->services();
            $evidence = $this->capture->evidence($id, $requestDigest, true);
            if (($services['core'] ?? null) !== $evidence['service']['intent']['mode']) {
                throw new RuntimeException('intent_mismatch');
            }
            $record = ['schema'=>1, 'id'=>$id, 'boot_id'=>$request['boot_id'], 'request_sha256'=>$requestDigest,
                'capture_sha256'=>$evidence['digest'], 'worker'=>$worker, 'services'=>$services, 'phase'=>'quiescing',
                'target_manager'=>null, 'successor_manager'=>null, 'code'=>null];
            $this->journal->write($id, null, $record);
            $this->guard->claim($record);
            try {
                $this->host->quiesce();
                $this->quiesced();
                $this->phase($record, 'target_ready');
                $this->launch($id, 'target');
                $this->launch($id, 'verify');
                $record = $this->state($id);
                if ($record['phase'] !== 'target_verified') throw new RuntimeException('invalid_state');
                $record = $this->phase($record, 'restoring_target_services');
                $this->restoreServices($record, $evidence);
                return $this->summary($this->phase($record, 'restored'));
            } catch (Throwable $failure) {
                return $this->summary($this->backOut($id, $evidence, $failure));
            }
        });
    }

    /** Reacquire the update lease after an interrupted staged coordinator. Before
     * taking over, prove both recorded managers are gone. Never replay a target. */
    public function recover(string $id, string $requestDigest): array
    {
        $lease = $this->store->lease('apply.lock');
        try {
            $record = $this->state($id);
            if ($record['request_sha256'] !== $requestDigest || $this->store->status()['active'] !== null ||
                in_array($record['phase'], ['restored','reverted','cancelled'], true)) throw new RuntimeException('stale_execution');
            if (AsusUpdateLifecycle::alive($record['worker'])) throw new RuntimeException('busy');
            $this->managerGone($record['target_manager']);
            $this->managerGone($record['successor_manager']);
            [, $runtime] = $this->admission->staged($id, $requestDigest);
            $worker = $this->stagedProcess(AsusUpdateLifecycle::identity(getmypid()), $id, $runtime);
            $evidence = $this->capture->evidence($id, $requestDigest);
            if ($record['capture_sha256'] !== $evidence['digest']) throw new RuntimeException('capture_changed');
            $record = $this->phase($record, $record['phase'], ['worker'=>$worker]);
            $this->guard->claim($record);
            return $this->summary($this->backOut($id, $evidence, new RuntimeException('interrupted')));
        } finally {
            fclose($lease);
        }
    }
}
