<?php
require_once __DIR__.'/rollback-worker.php';

/** Durable private state for the first installer boundary and recovery. */
final class AsusManualRollbackExecution
{
    private const NEXT = [
        'quiescing'=>['target_ready','restoring_original_services','recovery_required'],
        'target_ready'=>['target_installing','restoring_original_services','recovery_required'],
        'target_installing'=>['target_finalized','successor_quiescing','recovery_required'],
        'target_finalized'=>['target_verified','successor_quiescing','recovery_required'],
        'target_verified'=>['restoring_target_services','successor_quiescing','recovery_required'],
        'restoring_target_services'=>['restored','successor_quiescing','recovery_required'],
        'restoring_original_services'=>['cancelled','recovery_required'],
        'successor_quiescing'=>['successor_ready','recovery_required'],
        'successor_ready'=>['successor_installing','successor_quiescing','recovery_required'],
        'successor_installing'=>['successor_finalized','successor_quiescing','recovery_required'],
        'successor_finalized'=>['successor_verified','successor_quiescing','recovery_required'],
        'successor_verified'=>['restoring_successor_services','successor_quiescing','recovery_required'],
        'restoring_successor_services'=>['reverted','successor_quiescing','recovery_required'],
        'recovery_required'=>['successor_quiescing','restoring_original_services'],
        'restored'=>[], 'reverted'=>[], 'cancelled'=>[],
    ];

    public function __construct(private AsusUpdateStore $store, private int $owner = 0) {}

    public function relative(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('invalid_request');
        return 'manual-restore/'.$id;
    }

    public function read(string $id): ?array
    {
        $raw = $this->store->readFile($this->relative($id).'/execution.json', 16384);
        if ($raw === null) return null;
        $value = json_decode($raw, true, 16);
        $this->validate($id, $value);
        return $value;
    }

    private function identity(mixed $value, string $boot): bool
    {
        return is_array($value) && array_keys($value) === ['pid','start_ticks','boot_id','exe','uid'] &&
            is_int($value['pid']) && $value['pid'] > 1 && $value['pid'] <= 2147483647 &&
            is_string($value['start_ticks']) && preg_match('/^[1-9][0-9]{0,19}$/D', $value['start_ticks']) &&
            $value['boot_id'] === $boot && $value['uid'] === $this->owner && is_string($value['exe']);
    }

    private function validate(string $id, mixed $value): void
    {
        if (!is_array($value) || array_keys($value) !== ['schema','id','boot_id','request_sha256','capture_sha256',
            'worker','services','phase','target_manager','successor_manager','code'] || $value['schema'] !== 1 ||
            $value['id'] !== $id || !is_string($value['phase']) || !array_key_exists($value['phase'], self::NEXT) ||
            !is_string($value['boot_id']) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $value['boot_id']) ||
            !is_array($value['services']) || array_keys($value['services']) !== ['dns','core','web','dns_profile_hash'] ||
            !in_array($value['services']['dns'], ['native','smartdns'], true) ||
            !in_array($value['services']['core'], ['running','waiting_for_wan','stopped'], true) ||
            !is_bool($value['services']['web'])) throw new RuntimeException('invalid_state');
        $profile = $value['services']['dns_profile_hash'];
        if ($value['services']['dns'] === 'smartdns'
            ? !is_string($profile) || !preg_match('/^[a-f0-9]{64}$/D', $profile) : $profile !== null) {
            throw new RuntimeException('invalid_state');
        }
        foreach (['request_sha256','capture_sha256'] as $name) {
            if (!is_string($value[$name]) || !preg_match('/^[a-f0-9]{64}$/D', $value[$name])) {
                throw new RuntimeException('invalid_state');
            }
        }
        $code = $value['code'];
        if ($code !== null && (!is_string($code) || !preg_match('/^[a-z_]{1,48}$/D', $code))) {
            throw new RuntimeException('invalid_state');
        }
        $runtime = $this->store->path($this->relative($id)).'/runtime/';
        $workerExe = $value['worker']['exe'] ?? null;
        if (!$this->identity($value['worker'], $value['boot_id']) ||
            $workerExe !== $runtime.'php' && !preg_match('~^'.preg_quote($runtime, '~').'lib/ld[a-zA-Z0-9_.-]+$~D', $workerExe)) {
            throw new RuntimeException('invalid_state');
        }
        foreach (['target_manager','successor_manager'] as $name) {
            if ($value[$name] !== null &&
                (!$this->identity($value[$name], $value['boot_id']) || $value[$name]['exe'] !== $runtime.'update-launch')) {
                throw new RuntimeException('invalid_state');
            }
        }
        $target = $value['target_manager'] !== null;
        $successor = $value['successor_manager'] !== null;
        if ($successor && !$target ||
            in_array($value['phase'], ['quiescing','target_ready','restoring_original_services','cancelled'], true) && $target ||
            str_starts_with($value['phase'], 'target_') && $value['phase'] !== 'target_ready' && !$target ||
            in_array($value['phase'], ['restoring_target_services','restored','successor_quiescing','successor_ready'], true) && !$target ||
            in_array($value['phase'], ['successor_installing','successor_finalized','successor_verified','restoring_successor_services','reverted'], true) && !$successor) {
            throw new RuntimeException('invalid_state');
        }
    }

    /** Compare and replace one exact generation while serializing duplicate hook invocations. */
    public function write(string $id, ?array $before, array $after): void
    {
        $directory = $this->store->path($this->relative($id));
        $this->validate($id, $after);
        $lockPath = $directory.'/execution.lock';
        AsusUpdateStore::noLinks($lockPath);
        $mask = umask(0077);
        try { $lock = @fopen($lockPath, 'c+b'); } finally { umask($mask); }
        if (!$lock) throw new RuntimeException('invalid_state');
        try {
            $named = AsusUpdateSettingsIndex::protectedFile($lockPath, $this->owner);
            $opened = fstat($lock);
            if (!$opened || $opened['dev'] !== $named['dev'] || $opened['ino'] !== $named['ino'] ||
                $named['size'] !== 0 || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('busy');
            if ($before !== $this->read($id)) throw new RuntimeException('stale_execution');
            if ($before === null) {
                if ($after['phase'] !== 'quiescing') throw new RuntimeException('stale_execution');
            } elseif ($before['phase'] === $after['phase']) {
                $takeover = array_replace($before, ['worker'=>$after['worker']]);
                $retry = in_array($before['phase'], ['successor_quiescing','restoring_original_services','recovery_required'], true) &&
                    $after === array_replace($before, ['code'=>$after['code']]);
                if (self::NEXT[$before['phase']] === [] || $after !== $takeover && !$retry) {
                    throw new RuntimeException('stale_execution');
                }
            } else {
                if (!in_array($after['phase'], self::NEXT[$before['phase']], true)) throw new RuntimeException('stale_execution');
                foreach (['boot_id','request_sha256','capture_sha256','worker','services'] as $key) {
                    if ($before[$key] !== $after[$key]) throw new RuntimeException('stale_execution');
                }
                foreach (['target','successor'] as $role) {
                    if ($after['phase'] !== $role.'_installing' && $before[$role.'_manager'] !== $after[$role.'_manager']) {
                        throw new RuntimeException('stale_execution');
                    }
                }
            }
            $this->publish($directory, $after);
        } finally {
            fclose($lock);
        }
    }

    private function publish(string $directory, array $value): void
    {
        $raw = json_encode($value, JSON_THROW_ON_ERROR);
        $name = $directory.'/.execution-'.bin2hex(random_bytes(12));
        $mask = umask(0077);
        try { $file = @fopen($name, 'xb'); } finally { umask($mask); }
        if (!$file) throw new RuntimeException('insufficient_space');
        try {
            if (fwrite($file, $raw) !== strlen($raw) || !fflush($file) || !fsync($file) ||
                !rename($name, $directory.'/execution.json')) throw new RuntimeException('insufficient_space');
            $parent = @fopen($directory, 'rb');
            if (!$parent) throw new RuntimeException('insufficient_space');
            try {
                if (!fsync($parent)) throw new RuntimeException('insufficient_space');
            } finally {
                fclose($parent);
            }
        } finally {
            fclose($file);
            if (file_exists($name)) unlink($name);
        }
    }
}
