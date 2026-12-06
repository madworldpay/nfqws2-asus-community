<?php
require_once __DIR__.'/live-result.php';

/** Recheck the native result before publishing the durable PHP acknowledgement. */
final class AsusSmartDnsLiveAck
{
    private const CLAIM_LIMIT = 512;
    private const ACK_LIMIT = 256;
    private const FILE_KEYS = ['dev','ino','mode','uid','gid','nlink','size','mtime','ctime'];
    private const DIRECTORY_KEYS = ['dev','ino','mode','uid','gid'];

    public function __construct(private string $root = '/jffs/nfqws2-asus-smartdns', private int $owner = 0) {}

    private static function fields(array|false $stat, array $keys): ?array
    {
        return $stat === false ? null : array_intersect_key($stat, array_flip($keys));
    }

    private function directory(): ?array
    {
        if (!str_starts_with($this->root, '/') || $this->root === '/' || str_ends_with($this->root, '/') ||
            preg_match('~(?:^|/)\.{1,2}(?:/|$)~D', $this->root)) throw new RuntimeException('invalid_state');
        $directory = null;
        for ($path=$this->root; $path !== '/'; $path=dirname($path)) {
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false) continue;
            if (($stat['mode'] & 0170000) !== 0040000 ||
                !in_array($stat['uid'], [0,$this->owner], true)) throw new RuntimeException('invalid_state');
            if ($path === $this->root) {
                if ($stat['uid'] !== $this->owner || ($stat['mode'] & 07777) !== 0700) {
                    throw new RuntimeException('invalid_state');
                }
                $directory = self::fields($stat, self::DIRECTORY_KEYS);
            } elseif (($stat['mode'] & 0022) !== 0 &&
                !($path === '/tmp' && $stat['uid'] === 0 && ($stat['mode'] & 07777) === 01777)) {
                throw new RuntimeException('invalid_state');
            }
        }
        return $directory;
    }

    private function stamp(string $path, int $limit, array $links = [1]): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) return null;
        if (($stat['mode'] & 0177777) !== 0100600 || $stat['uid'] !== $this->owner ||
            !in_array($stat['nlink'], $links, true) || $stat['size'] < 0 || $stat['size'] > $limit) {
            throw new RuntimeException('invalid_state');
        }
        return self::fields($stat, self::FILE_KEYS);
    }

    private function readExact($held, string $path, array $stamp, int $limit): string
    {
        if (self::fields(fstat($held), self::FILE_KEYS) !== $stamp || !@rewind($held)) {
            throw new RuntimeException('invalid_state');
        }
        $raw = @stream_get_contents($held, $limit + 1);
        if (!is_string($raw) || strlen($raw) !== $stamp['size'] ||
            self::fields(fstat($held), self::FILE_KEYS) !== $stamp ||
            $this->stamp($path, $limit, [$stamp['nlink']]) !== $stamp) {
            throw new RuntimeException('invalid_state');
        }
        return $raw;
    }

    public function readClaimed(string $boot, string $guard, string $request): ?array
    {
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $boot) ||
            !preg_match('/^[a-f0-9]{32}$/D', $guard) || !preg_match('/^[a-f0-9]{32}$/D', $request) || $guard === $request) {
            throw new RuntimeException('invalid_request');
        }
        $directory = $this->directory();
        if ($directory === null) return null;
        $path = $this->root.'/live-request.claimed';
        $stamp = $this->stamp($path, self::CLAIM_LIMIT);
        if ($stamp === null) return null;
        $held = @fopen($path, 'rb');
        if (!$held) throw new RuntimeException('invalid_state');
        try {
            $raw = $this->readExact($held, $path, $stamp, self::CLAIM_LIMIT);
            if ($this->directory() !== $directory) throw new RuntimeException('invalid_state');
        } finally { fclose($held); }
        if (!preg_match('/^1\t[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\t[a-f0-9]{32}\t[a-f0-9]{32}'.
            '(?:\t[a-f0-9]{64}){5}\t(?:6054|6055)\t[0-9]{1,16}\.[0-9]{3}\n$/D', $raw)) {
            throw new RuntimeException('invalid_state');
        }
        $parts = explode("\t", substr($raw, 0, -1));
        if ($parts[1] !== $boot || $parts[2] !== $guard || $parts[3] !== $request) {
            throw new RuntimeException('stale_state');
        }
        return [
            'schema'=>1, 'boot_id'=>$boot, 'guard_id'=>$guard, 'request_id'=>$request,
            'active_profile_hash'=>$parts[4], 'profile_hash'=>$parts[5], 'config_sha256'=>$parts[6],
            'bundle_digest'=>$parts[7], 'executable_sha256'=>$parts[8], 'port'=>(int)$parts[9],
            'expires_uptime'=>$parts[10], 'claim_sha256'=>hash('sha256', $raw), 'stamp'=>$stamp,
        ];
    }

    private static function assertNative(array $result, array $claim, mixed $native): void
    {
        $engine = $result['engine'];
        $pointer = $result['pointer'];
        $committed = $result['phase'] === 'committed';
        if (!is_array($native) ||
            ($committed && ($engine['port'] !== $claim['port'] || $engine['profile_sha256'] !== $claim['profile_hash'] ||
                            $engine['elf_sha256'] !== $claim['executable_sha256'])) ||
            (!$committed && ($engine['port'] === $claim['port'] || $engine['profile_sha256'] !== $claim['active_profile_hash']))) {
            throw new RuntimeException('stale_state');
        }
        $expected = [
            'schema'=>'2', 'phase'=>'confirmed', 'boot_id'=>$result['boot_id'], 'request_id'=>$result['guard_id'],
            'runtime_request_id'=>$result['runtime_request_id'], 'runtime_port'=>(string)$engine['port'],
            'runtime_pid'=>(string)$engine['pid'], 'runtime_ticks'=>$engine['start_ticks'],
            'runtime_pointer'=>implode(':', [$pointer['device'],$pointer['inode'],$pointer['sha256']]),
            'profile_hash'=>$engine['profile_sha256'],
        ];
        foreach ($expected as $field=>$value) {
            if (($native[$field] ?? null) !== $value) throw new RuntimeException('stale_state');
        }
    }

    public function publish(string $ack, array $claim, callable $readNative): array
    {
        $boot = $claim['boot_id'] ?? null;
        $guard = $claim['guard_id'] ?? null;
        $request = $claim['request_id'] ?? null;
        if (!is_string($boot) || !is_string($guard) || !is_string($request) ||
            strlen($ack) > self::ACK_LIMIT || $ack === '') throw new RuntimeException('invalid_request');
        $currentBoot = trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id', false, null, 0, 65));
        if ($boot !== $currentBoot) throw new RuntimeException('stale_state');

        $directoryStamp = $this->directory();
        $lockPath = $this->root.'/state.lock';
        $lockStamp = $this->stamp($lockPath, 0);
        if ($directoryStamp === null || $lockStamp === null || !($lock = @fopen($lockPath, 'r+b'))) {
            throw new RuntimeException('invalid_state');
        }
        try {
            if (!flock($lock, LOCK_EX|LOCK_NB)) throw new RuntimeException('busy');
            $directory = @fopen($this->root, 'rb');
            if (!$directory) throw new RuntimeException('invalid_state');
            try {
                $checkLock = function () use ($directory, $directoryStamp, $lock, $lockPath, $lockStamp): void {
                    if ($this->directory() !== $directoryStamp ||
                        self::fields(fstat($directory), self::DIRECTORY_KEYS) !== $directoryStamp ||
                        $this->stamp($lockPath, 0) !== $lockStamp ||
                        self::fields(fstat($lock), self::FILE_KEYS) !== $lockStamp) throw new RuntimeException('invalid_state');
                };
                $checkLock();
                if ($this->readClaimed($boot, $guard, $request) !== $claim) throw new RuntimeException('stale_state');
                $reader = new AsusSmartDnsLiveResult($this->root, $this->owner);
                $readResult = fn() => $reader->read($boot, $guard, $request, $claim['claim_sha256']);
                $result = $readResult();
                if ($result === null) throw new RuntimeException('stale_state');
                $expected = implode("\t", ['1',$request,$boot,$guard,$result['result_sha256'],
                    $result['result_device'],$result['result_inode']])."\n";
                if (!hash_equals($expected, $ack)) throw new RuntimeException('stale_state');
                $native = $readNative();
                self::assertNative($result, $claim, $native);

                $verify = function () use ($readNative, $native, $readResult, $result, $checkLock, $boot, $guard, $request, $claim): void {
                    $checkLock();
                    if ($readNative() !== $native || $this->readClaimed($boot, $guard, $request) !== $claim ||
                        $readResult() !== $result) throw new RuntimeException('stale_state');
                    $checkLock();
                };
                $this->publishFile($request, $ack, $directory, $verify);
                return ['state'=>'acknowledged', 'request_id'=>$request];
            } finally { fclose($directory); }
        } finally { fclose($lock); }
    }

    private function publishFile(string $request, string $ack, $directory, callable $verify): void
    {
        $path = $this->root.'/live-ack';
        $stage = $this->root.'/.live-ack-'.$request.'.new';
        $existing = $this->stamp($path, self::ACK_LIMIT, [1,2]);
        $staged = $this->stamp($stage, self::ACK_LIMIT, [1,2]);
        if ($existing !== null && $existing['nlink'] === 1) {
            if ($staged !== null) throw new RuntimeException('stale_state');
            $name = $path;
            $stamp = $existing;
        } else {
            if (($staged['nlink'] ?? 1) !== ($existing['nlink'] ?? 1) || ($existing !== null && $staged === null)) {
                throw new RuntimeException('stale_state');
            }
            $name = $stage;
            $stamp = $staged;
        }
        $created = $stamp === null;
        $mask = umask(0077);
        try { $file = @fopen($name, $created ? 'x+b' : 'r+b'); } finally { umask($mask); }
        if (!$file) throw new RuntimeException($created ? 'storage_unavailable' : 'invalid_state');
        try {
            if ($created) {
                if (@fwrite($file, $ack) !== strlen($ack) || !@fflush($file) || !@fsync($file)) {
                    throw new RuntimeException('storage_unavailable');
                }
                $stamp = $this->stamp($name, self::ACK_LIMIT);
            }
            if ($stamp === null || $this->readExact($file, $name, $stamp, self::ACK_LIMIT) !== $ack) {
                throw new RuntimeException('stale_state');
            }
            $verify();
            if ($name === $stage) {
                if ($this->readExact($file, $stage, $stamp, self::ACK_LIMIT) !== $ack) {
                    throw new RuntimeException('stale_state');
                }
                if ($existing === null && !@link($stage, $path)) {
                    clearstatcache(true, $path);
                    throw new RuntimeException(@lstat($path) === false ? 'storage_unavailable' : 'stale_state');
                }
                // A restart between link and unlink may leave both names.
                // Only an exact pair backed by this descriptor can finish.
                $pair = $this->stamp($stage, self::ACK_LIMIT, [2]);
                if ($pair === null || $this->readExact($file, $stage, $pair, self::ACK_LIMIT) !== $ack ||
                    $this->stamp($path, self::ACK_LIMIT, [2]) !== $pair) throw new RuntimeException('stale_state');
                if (!@unlink($stage)) throw new RuntimeException('storage_unavailable');
            }
            $published = $this->stamp($path, self::ACK_LIMIT);
            if ($published === null || $this->readExact($file, $path, $published, self::ACK_LIMIT) !== $ack) {
                throw new RuntimeException('stale_state');
            }
            if (!@fsync($file) || !@fsync($directory)) throw new RuntimeException('storage_unavailable');
            $verify();
            if ($this->readExact($file, $path, $published, self::ACK_LIMIT) !== $ack) {
                throw new RuntimeException('stale_state');
            }
        } finally {
            if ($created) {
                // Discard only our still-private staging inode on failure.
                // Leave an already linked pair for an exact retry.
                clearstatcache(true, $stage);
                $named = @lstat($stage);
                $held = fstat($file);
                if ($named !== false && $held !== false && ($named['mode'] & 0177777) === 0100600 &&
                    $named['uid'] === $this->owner && $named['nlink'] === 1 &&
                    $named['dev'] === $held['dev'] && $named['ino'] === $held['ino']) @unlink($stage);
            }
            fclose($file);
        }
    }
}
