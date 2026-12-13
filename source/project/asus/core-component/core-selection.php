<?php
declare(strict_types=1);

/** Storage for independently verified core payloads. Runtime quiescence belongs to its caller. */
final class AsusCoreSelection
{
    private const HASH = '/\A[a-f0-9]{64}\z/';
    private const MANIFEST_MAX = 4096;
    private const ENGINE_MAX = 2097152;
    private string $root;
    private string $factory;
    private string $statePath;
    private AsusShareRead $reader;

    public function __construct(
        private ?AsusUpdateStore $updates,
        string $opt,
        private string $publicKey,
        private string $compatibility,
        private string $factoryHash,
        private ?Closure $serviceLease = null,
    ) {
        $physical = realpath($opt);
        if ($physical === false || $physical === '/' || !self::hash($compatibility) || !self::hash($factoryHash)) {
            throw new RuntimeException('invalid_core_environment');
        }
        $this->root = $physical.'/var/lib/nfqws2-asus/core';
        $this->factory = $physical.'/usr/bin/nfqws2';
        $this->statePath = $this->root.'/selection-'.$compatibility.'.json';
        $this->reader = new AsusShareRead(0, $physical, $opt);
    }

    public function status(): array
    {
        if (!$this->privateDirectory($this->root, false) || !self::present($this->statePath)) {
            return ['generation'=>0, 'active'=>null, 'previous'=>null];
        }
        $state = AsusSupportSchema::decode($this->read($this->statePath, 512, [0600]), 512, 'invalid_core_selection');
        if (!self::keys($state, ['generation','active','previous']) || !is_int($state->generation) ||
            $state->generation < 1 || $state->generation >= PHP_INT_MAX ||
            ($state->active !== null && !self::hash($state->active)) ||
            ($state->previous !== null && !self::hash($state->previous)) ||
            $state->active === $state->previous) {
            throw new RuntimeException('invalid_core_selection');
        }
        return (array)$state;
    }

    public function executable(): string
    {
        return $this->verifiedExecutable($this->status()['active']);
    }

    public function candidateExecutable(?string $id): string
    {
        if ($id !== null && !self::hash($id)) throw new RuntimeException('invalid_core_input');
        return $this->verifiedExecutable($id);
    }

    /** Publish the verified copy without selecting it. The parser sees only that protected copy. */
    public function stage(string $input, callable $verifyParser): string
    {
        if (preg_match('/\A[a-z0-9][a-z0-9-]{0,47}\z/', $input) !== 1) {
            throw new RuntimeException('invalid_core_input');
        }
        return $this->withLease(function () use ($input, $verifyParser): string {
            $this->verifiedExecutable(null);
            $this->privateDirectory($this->root);
            $this->privateDirectory($this->root.'/incoming');
            $source = $this->root.'/incoming/'.$input;
            $this->privateDirectory($source);
            [$manifest, $signature, $bytes] = $this->bundle($source);
            $id = hash('sha256', $manifest);
            $objects = $this->root.'/objects';
            $this->privateDirectory($objects, true, true);
            $destination = $objects.'/'.$id;
            if ($this->privateDirectory($destination, false)) {
                $this->verifiedExecutable($id);
                if (!$verifyParser($destination.'/nfqws2')) throw new RuntimeException('incompatible_core');
                $this->verifiedExecutable($id);
                return $id;
            }
            $stage = $objects.'/.stage-'.bin2hex(random_bytes(12));
            if (!@mkdir($stage, 0700)) throw new RuntimeException('core_storage_unavailable');
            try {
                $this->write($stage.'/manifest.json', $manifest, 0600);
                $this->write($stage.'/manifest.sig', $signature, 0600);
                $this->write($stage.'/nfqws2', $bytes, 0500);
                $this->bundle($stage);
                if (!$verifyParser($stage.'/nfqws2')) throw new RuntimeException('incompatible_core');
                [$verifiedManifest] = $this->bundle($stage);
                if ($verifiedManifest !== $manifest) throw new RuntimeException('invalid_core_manifest');
                $this->syncDirectory($stage);
                if (self::present($destination) || !@rename($stage, $destination)) {
                    throw new RuntimeException('core_storage_unavailable');
                }
                $this->syncDirectory($objects);
                $this->verifiedExecutable($id);
                return $id;
            } finally {
                // This randomized, private stage contains only these three files.
                foreach (['nfqws2', 'manifest.sig', 'manifest.json'] as $name) @unlink($stage.'/'.$name);
                @rmdir($stage);
            }
        });
    }

    /** The caller keeps the service stopped during commit. A null target selects the verified factory ELF. */
    public function commitStopped(int $generation, ?string $id, callable $confirmStopped): array
    {
        if ($id !== null && !self::hash($id)) throw new RuntimeException('invalid_core_input');
        return $this->changeStopped($generation, static fn(array $state): ?string => $id, $confirmStopped);
    }

    /** Restore the authenticated predecessor, including the stock ELF. */
    public function rollbackStopped(int $generation, callable $confirmStopped): array
    {
        return $this->changeStopped($generation, static fn(array $state): ?string => $state['previous'], $confirmStopped);
    }

    private function changeStopped(int $generation, callable $target, callable $confirmStopped): array
    {
        return $this->withLease(function () use ($generation, $target, $confirmStopped): array {
            $state = $this->status();
            if ($generation !== $state['generation'] || $generation >= PHP_INT_MAX - 1) {
                throw new RuntimeException('stale_core_generation');
            }
            $next = $target($state);
            if ($next === $state['active']) throw new RuntimeException('core_already_selected');
            $this->verifiedExecutable($next);
            if (!$confirmStopped()) throw new RuntimeException('core_running');
            $next = ['generation'=>$generation+1, 'active'=>$next, 'previous'=>$state['active']];
            $temp = $this->root.'/.select-'.bin2hex(random_bytes(12));
            try {
                $this->write($temp, json_encode($next, JSON_THROW_ON_ERROR)."\n", 0600);
                if (!$confirmStopped() || $this->status() !== $state) {
                    throw new RuntimeException('core_state_changed');
                }
                $this->verifiedExecutable($next['active']);
                if (!@rename($temp, $this->statePath)) throw new RuntimeException('core_storage_unavailable');
                $this->syncDirectory($this->root);
                return $this->status();
            } finally {
                @unlink($temp);
            }
        });
    }

    private function verifiedExecutable(?string $id): string
    {
        if ($id === null) {
            $bytes = $this->read($this->factory, self::ENGINE_MAX, [0555, 0755]);
            if (!hash_equals($this->factoryHash, hash('sha256', $bytes))) throw new RuntimeException('factory_core_changed');
            return $this->factory;
        }
        $path = $this->root.'/objects/'.$id;
        $this->privateDirectory($this->root.'/objects');
        $this->privateDirectory($path);
        [$manifest] = $this->bundle($path);
        if (!hash_equals($id, hash('sha256', $manifest))) throw new RuntimeException('invalid_core_manifest');
        return $path.'/nfqws2';
    }

    private function bundle(string $directory): array
    {
        if (@scandir($directory) !== ['.', '..', 'manifest.json', 'manifest.sig', 'nfqws2']) {
            throw new RuntimeException('invalid_core_bundle');
        }
        $json = $this->read($directory.'/manifest.json', self::MANIFEST_MAX, [0600]);
        $signature = $this->read($directory.'/manifest.sig', 1024, [0600]);
        AsusPackageManifest::verifySignature($json, $signature, $this->publicKey);
        $pin = AsusSupportSchema::decode($json, self::MANIFEST_MAX, 'invalid_core_manifest');
        if (!self::keys($pin, ['schema','family','compatibility','engine']) || $pin->schema !== 1 ||
            $pin->family !== 'aarch64-3.10' || $pin->compatibility !== $this->compatibility ||
            !self::keys($pin->engine, ['size','sha256']) || !is_int($pin->engine->size) ||
            $pin->engine->size < 64 || $pin->engine->size > self::ENGINE_MAX || !self::hash($pin->engine->sha256)) {
            throw new RuntimeException('invalid_core_manifest');
        }
        $bytes = $this->read($directory.'/nfqws2', self::ENGINE_MAX, [0500]);
        if (strlen($bytes) !== $pin->engine->size || !hash_equals($pin->engine->sha256, hash('sha256', $bytes)) ||
            !str_starts_with($bytes, "\x7fELF\x02\x01\x01") || substr($bytes, 18, 2) !== "\xb7\x00") {
            throw new RuntimeException('invalid_core_payload');
        }
        return [$json, $signature, $bytes];
    }

    private function read(string $path, int $limit, array $modes): string
    {
        $stat = $this->reader->stat($path);
        if (!$stat || $stat['uid'] !== 0 || $stat['gid'] !== 0 || !in_array($stat['mode'] & 07777, $modes, true)) {
            throw new RuntimeException('unsafe_core_path');
        }
        return $this->reader->bytes($path, $limit);
    }

    private function privateDirectory(string $path, bool $mustExist = true, bool $create = false): bool
    {
        if (!self::present($path)) {
            if (!$mustExist) return false;
            if (!$create || !$this->reader->directory(dirname($path)) || !@mkdir($path, 0700)) {
                throw new RuntimeException('unsafe_core_path');
            }
            $this->syncDirectory(dirname($path));
        }
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat || $stat['uid'] !== 0 || $stat['gid'] !== 0 || ($stat['mode'] & 0177777) !== 0040700 ||
            !$this->reader->directory($path)) throw new RuntimeException('unsafe_core_path');
        return true;
    }

    private function withLease(callable $work): mixed
    {
        if ($this->serviceLease !== null) {
            ($this->serviceLease)();
            return $work();
        }
        if ($this->updates === null) throw new RuntimeException('core_selection_read_only');
        $lease = $this->updates->lease('apply.lock');
        try {
            return $work();
        } finally {
            fclose($lease);
        }
    }

    private function write(string $path, string $data, int $mode): void
    {
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (!$file) throw new RuntimeException('core_storage_unavailable');
        try {
            if (fwrite($file, $data) !== strlen($data) || !fflush($file) || !chmod($path, $mode) || !fsync($file)) {
                throw new RuntimeException('core_storage_unavailable');
            }
        } finally {
            fclose($file);
        }
    }

    private function syncDirectory(string $path): void
    {
        $dir = @fopen($path, 'rb');
        if (!$dir) throw new RuntimeException('core_storage_unavailable');
        try {
            if (!fsync($dir)) throw new RuntimeException('core_storage_unavailable');
        } finally {
            fclose($dir);
        }
    }

    private static function present(string $path): bool
    {
        clearstatcache(true, $path);
        return @lstat($path) !== false;
    }

    private static function keys(mixed $value, array $keys): bool
    {
        return $value instanceof stdClass && count((array)$value) === count($keys) &&
            array_diff_key(array_fill_keys($keys, true), (array)$value) === [];
    }

    private static function hash(mixed $value): bool
    {
        return is_string($value) && preg_match(self::HASH, $value) === 1;
    }
}
