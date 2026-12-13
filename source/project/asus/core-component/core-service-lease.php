<?php
declare(strict_types=1);

/** Authenticate the two ordinary S51 leases without taking new locks. */
final class AsusCoreServiceLease
{
    public static function assertHeld(): void
    {
        self::assertRoot();
        $opt = self::directoryRoot('/opt');
        $updates = $opt.'/var/lib/nfqws2-asus/updates';
        for ($directory = $updates; $directory !== $opt; $directory = dirname($directory)) {
            self::assertDirectory($directory, $directory === $updates);
        }
        self::assertDescriptor(8, $updates.'/apply.lock', 'READ');
        self::assertDescriptor(9, self::controlLock(), 'WRITE');
    }

    /** All S51 actions and the package hooks use one lock under a protected firmware path. */
    public static function controlLock(): string
    {
        self::assertRoot();
        self::assertDirectory('/jffs', false);
        $directory = '/jffs/nfqws2-asus-core';
        clearstatcache(true, $directory);
        if (@lstat($directory) === false) {
            $mask = umask(0077);
            try { @mkdir($directory, 0700); }
            finally { umask($mask); }
        }
        self::assertDirectory($directory, true);
        $path = $directory.'/control.lock';
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat !== false && (($stat['mode'] & 0177777) !== 0100600 ||
            $stat['uid'] !== 0 || $stat['gid'] !== 0 || $stat['nlink'] !== 1)) {
            throw new RuntimeException('core_service_lease_required');
        }
        return $path;
    }

    /** The package hook fences the race after this read-only observation. */
    public static function assertNoOpkgWriter(): void
    {
        self::assertRoot();
        $directory = self::directoryRoot('/opt').'/tmp';
        self::assertDirectory($directory, false);
        $path = $directory.'/opkg.lock';
        clearstatcache(true, $path);
        $expected = @lstat($path);
        if ($expected === false) {
            self::assertDirectory($directory, false);
            clearstatcache(true, $path);
            if (@lstat($path) !== false) throw new RuntimeException('opkg_state_unverified');
            return;
        }
        if (($expected['mode'] & 0170000) !== 0100000 || ($expected['mode'] & 0022) !== 0 ||
            $expected['uid'] !== 0 || $expected['gid'] !== 0 || $expected['nlink'] !== 1) {
            throw new RuntimeException('opkg_state_unverified');
        }
        $file = @fopen($path, 'rb');
        if ($file === false) throw new RuntimeException('opkg_state_unverified');
        try {
            $opened = fstat($file);
            if ($opened === false || !self::sameFile($expected, $opened)) {
                throw new RuntimeException('opkg_state_unverified');
            }
            $busy = self::opkgWriter($expected);
            self::assertDirectory($directory, false);
            clearstatcache(true, $path);
            $named = @lstat($path);
            $after = fstat($file);
            if ($named === false || $after === false ||
                !self::sameFile($expected, $named) || !self::sameFile($expected, $after)) {
                throw new RuntimeException('opkg_state_unverified');
            }
            if ($busy) throw new RuntimeException('opkg_busy');
        } finally {
            fclose($file);
        }
    }

    private static function assertRoot(): void
    {
        $status = @file_get_contents('/proc/self/status', false, null, 0, 16385);
        if (PHP_INT_SIZE !== 8 || $status === false || strlen($status) > 16384 ||
            preg_match('/^Uid:[ \t]+0[ \t]+0[ \t]+0[ \t]+0$/m', $status) !== 1) {
            throw new RuntimeException('core_service_lease_required');
        }
    }

    private static function directoryRoot(string $alias, bool $allowSticky = false): string
    {
        clearstatcache(true);
        $link = @lstat($alias);
        $root = realpath($alias);
        if ($link === false || $link['uid'] !== 0 || $link['gid'] !== 0 ||
            $root === false || $root === '/' || !is_dir($root)) {
            throw new RuntimeException('core_service_lease_required');
        }
        self::assertDirectory($root, false, $allowSticky);
        return $root;
    }

    private static function assertDirectory(string $path, bool $private, bool $allowSticky = false): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 ||
            $stat['uid'] !== 0 || $stat['gid'] !== 0 ||
            (($stat['mode'] & 0022) !== 0 && !($allowSticky && ($stat['mode'] & 01000) !== 0)) ||
            ($private && ($stat['mode'] & 07777) !== 0700)) {
            throw new RuntimeException('core_service_lease_required');
        }
    }

    private static function assertDescriptor(int $fd, string $path, string $mode): void
    {
        clearstatcache(true);
        $expected = @lstat($path);
        if ($expected === false || ($expected['mode'] & 0177777) !== 0100600 ||
            $expected['uid'] !== 0 || $expected['gid'] !== 0 || $expected['nlink'] !== 1 ||
            !self::descriptorLocked($fd, $expected, $mode)) {
            throw new RuntimeException('core_service_lease_required');
        }
        clearstatcache(true, $path);
        $named = @lstat($path);
        if ($named === false || !self::sameFile($expected, $named)) {
            throw new RuntimeException('core_service_lease_required');
        }
    }

    private static function descriptorLocked(int $fd, array $expected, string $mode): bool
    {
        $path = '/proc/self/fd/'.$fd;
        clearstatcache(true, $path);
        $actual = @stat($path);
        if ($actual === false || !self::sameFile($expected, $actual)) return false;

        $info = @file_get_contents('/proc/self/fdinfo/'.$fd, false, null, 0, 4097);
        if ($info === false || strlen($info) > 4096 ||
            preg_match_all('/^lock:[ \t]+([^\n]+)$/m', $info, $rows) !== 1 ||
            preg_match('/\A[0-9]+:[ \t]+FLOCK[ \t]+ADVISORY[ \t]+(READ|WRITE)[ \t]+-?[0-9]+[ \t]+'
                .'([a-f0-9]{1,8}):([a-f0-9]{1,8}):([0-9]+)[ \t]+0[ \t]+EOF\z/i', $rows[1][0], $lock) !== 1) {
            return false;
        }
        clearstatcache(true, $path);
        $after = @stat($path);
        return $lock[1] === $mode && self::sameLock($expected, $lock[2], $lock[3], $lock[4]) &&
            $after !== false && self::sameFile($expected, $after);
    }

    private static function opkgWriter(array $expected): bool
    {
        $locks = @file_get_contents('/proc/locks', false, null, 0, 262145);
        if ($locks === false || strlen($locks) > 262144 || str_contains($locks, "\0") ||
            ($locks !== '' && !str_ends_with($locks, "\n"))) {
            throw new RuntimeException('opkg_state_unverified');
        }
        foreach (explode("\n", $locks) as $row) {
            if (!preg_match('/\A[0-9]+:[ \t]+(?:->[ \t]+)*POSIX[ \t]+/', $row)) continue;
            if (!preg_match('/\A[0-9]+:[ \t]+((?:->[ \t]+)*)POSIX[ \t]+(?:ADVISORY|MANDATORY)[ \t]+'
                .'(READ|WRITE)[ \t]+-?[0-9]+[ \t]+([a-f0-9]{1,8}):([a-f0-9]{1,8}):([0-9]+)[ \t]+'
                .'[0-9]+[ \t]+(?:[0-9]+|EOF)\z/i', $row, $lock)) {
                throw new RuntimeException('opkg_state_unverified');
            }
            if (($lock[1] !== '' || $lock[2] === 'WRITE') && self::sameLock($expected, $lock[3], $lock[4], $lock[5])) {
                return true;
            }
        }
        return false;
    }

    private static function sameLock(array $expected, string $deviceMajor, string $deviceMinor, string $inode): bool
    {
        // Linux dev_t uses non-contiguous bits for its major and minor numbers.
        $device = $expected['dev'];
        $major = (($device >> 8) & 0xfff) | (($device >> 32) & 0xfffff000);
        $minor = ($device & 0xff) | (($device >> 12) & 0xffffff00);
        return hexdec($deviceMajor) === $major && hexdec($deviceMinor) === $minor &&
            $inode === sprintf('%u', $expected['ino']);
    }

    private static function sameFile(array $expected, array $actual): bool
    {
        foreach (['dev', 'ino', 'mode', 'uid', 'gid', 'nlink'] as $field) {
            if ($expected[$field] !== $actual[$field]) return false;
        }
        return true;
    }
}
