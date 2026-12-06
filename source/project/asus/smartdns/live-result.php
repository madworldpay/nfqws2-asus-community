<?php
/** Read the guardian's terminal proof without consuming or acknowledging it. */
final class AsusSmartDnsLiveResult
{
    private const LIMIT = 1024;
    private const RECEIPT_STAMP = ['dev','ino','mode','uid','gid','nlink','size','mtime','ctime'];
    private const DIRECTORY_STAMP = ['dev','ino','mode','uid','gid'];

    public function __construct(private string $root = '/jffs/nfqws2-asus-smartdns', private int $owner = 0) {}

    private static function id(string $value): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $value) === 1;
    }

    private static function boot(string $value): bool
    {
        return preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $value) === 1;
    }

    private static function sha(string $value): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function decimal(string $value, bool $zero = false): bool
    {
        return ($zero && $value === '0') || (preg_match('/^[1-9][0-9]{0,19}$/D', $value) === 1 &&
            (strlen($value) < 20 || strcmp($value, '18446744073709551615') <= 0));
    }

    private function directory(): ?array
    {
        for ($path=$this->root; $path !== '/' && $path !== '.'; $path=dirname($path)) {
            clearstatcache(true, $path);
            if (is_link($path)) throw new RuntimeException('invalid_state');
        }
        clearstatcache(true, $this->root);
        $stat = @lstat($this->root);
        if ($stat === false) return null;
        if (($stat['mode'] & 0177777) !== 0040700 || $stat['uid'] !== $this->owner) {
            throw new RuntimeException('invalid_state');
        }
        return array_intersect_key($stat, array_flip(self::DIRECTORY_STAMP));
    }

    private function stamp(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) return null;
        if (($stat['mode'] & 0177777) !== 0100600 || $stat['uid'] !== $this->owner || $stat['nlink'] !== 1 ||
            $stat['size'] < 1 || $stat['size'] > self::LIMIT) throw new RuntimeException('invalid_state');
        return array_intersect_key($stat, array_flip(self::RECEIPT_STAMP));
    }

    private static function descriptorStamp($file): array
    {
        $stat = fstat($file);
        if ($stat === false) throw new RuntimeException('invalid_state');
        return array_intersect_key($stat, array_flip(self::RECEIPT_STAMP));
    }

    private static function parse(string $raw): array
    {
        if (!str_ends_with($raw, "\n") || substr_count($raw, "\n") !== 1 || strpbrk($raw, "\0\r") !== false) {
            throw new RuntimeException('invalid_state');
        }
        $fields = explode("\t", substr($raw, 0, -1));
        if (count($fields) !== 9) throw new RuntimeException('invalid_state');
        [$schema,$phase,$request,$boot,$guard,$claim,$runtime,$engineProof,$pointerProof] = $fields;
        if ($schema !== '1' || !in_array($phase, ['committed','rolled_back'], true) ||
            !self::id($request) || !self::boot($boot) || !self::id($guard) || $guard === $request || !self::sha($claim) ||
            !self::id($runtime) || (($runtime === $request) !== ($phase === 'committed'))) {
            throw new RuntimeException('invalid_state');
        }
        $engine = explode(':', $engineProof);
        $pointer = explode(':', $pointerProof);
        if (count($engine) !== 7 || count($pointer) !== 3) throw new RuntimeException('invalid_state');
        [$port,$pid,$ticks,$device,$inode,$elf,$profile] = $engine;
        [$pointerDevice,$pointerInode,$pointerSha] = $pointer;
        if (!in_array($port, ['6054','6055'], true) || !preg_match('/^[1-9][0-9]{0,9}$/D', $pid) ||
            (float)$pid < 2 || (float)$pid > 2147483647 || !self::decimal($ticks) || !self::decimal($device, true) ||
            !self::decimal($inode) || !self::sha($elf) || !self::sha($profile) || !self::decimal($pointerDevice, true) ||
            !self::decimal($pointerInode) || !hash_equals(hash('sha256', "server=127.0.0.1#$port\n"), $pointerSha)) {
            throw new RuntimeException('invalid_state');
        }
        return ['schema'=>1, 'phase'=>$phase, 'request_id'=>$request, 'boot_id'=>$boot, 'guard_id'=>$guard,
            'claim_sha256'=>$claim, 'runtime_request_id'=>$runtime,
            'engine'=>['port'=>(int)$port, 'pid'=>(int)$pid, 'start_ticks'=>$ticks, 'device'=>$device, 'inode'=>$inode,
                'elf_sha256'=>$elf, 'profile_sha256'=>$profile],
            'pointer'=>['device'=>$pointerDevice, 'inode'=>$pointerInode, 'sha256'=>$pointerSha]];
    }

    public function read(string $boot, string $guard, string $request, string $claimSha256): ?array
    {
        if (!self::boot($boot) || !self::id($guard) || !self::id($request) || $guard === $request || !self::sha($claimSha256)) {
            throw new RuntimeException('invalid_request');
        }
        $directory = $this->directory();
        if ($directory === null) return null;
        $path = $this->root.'/live-result';
        $stamp = $this->stamp($path);
        if ($stamp === null) return null;
        $file = @fopen($path, 'rb');
        if (!$file) throw new RuntimeException('invalid_state');
        try {
            if (self::descriptorStamp($file) !== $stamp) throw new RuntimeException('invalid_state');
            $raw = stream_get_contents($file, self::LIMIT + 1);
            if (!is_string($raw) || strlen($raw) !== $stamp['size'] || self::descriptorStamp($file) !== $stamp ||
                $this->stamp($path) !== $stamp || $this->directory() !== $directory) {
                throw new RuntimeException('invalid_state');
            }
        } finally { fclose($file); }
        $result = self::parse($raw);
        if ($result['boot_id'] !== $boot || $result['guard_id'] !== $guard || $result['request_id'] !== $request ||
            !hash_equals($result['claim_sha256'], $claimSha256)) throw new RuntimeException('stale_state');
        return $result + ['result_sha256'=>hash('sha256', $raw), 'result_device'=>sprintf('%u', $stamp['dev']),
            'result_inode'=>sprintf('%u', $stamp['ino'])];
    }
}
