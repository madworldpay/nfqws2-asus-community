<?php
declare(strict_types=1);
require_once __DIR__.'/update-package.php';
require_once __DIR__.'/update-store.php';

/** Bounded, read-only payload proofs for the four signed migration archives. */
final class NfqwsKeeneticPairPackage
{
    private static function read($stream, int $length): string
    {
        $raw = '';
        while (strlen($raw) < $length) {
            $part = gzread($stream, min(65536, $length - strlen($raw)));
            if (!is_string($part) || $part === '') throw new RuntimeException('invalid_package');
            $raw .= $part;
        }
        return $raw;
    }

    private static function header(string $raw): ?array
    {
        if ($raw === str_repeat("\0", 512)) return null;
        $octal = static function(int $offset, int $length) use ($raw): int {
            $v = trim(substr($raw, $offset, $length), " \0");
            if (!preg_match('/^[0-7]{1,11}$/D', $v)) throw new RuntimeException('invalid_package');
            return (int)octdec($v);
        };
        if (array_sum(unpack('C*', substr_replace($raw, str_repeat(' ', 8), 148, 8))) !== $octal(148, 8)) {
            throw new RuntimeException('invalid_package');
        }
        $name = rtrim(substr($raw, 0, 100), "\0");$prefix = rtrim(substr($raw, 345, 155), "\0");
        if ($prefix !== '') $name = $prefix.'/'.$name;
        if (str_starts_with($name, './')) $name = substr($name, 2);
        $type = $raw[156];if ($type === '5') $name = rtrim($name, '/');
        $size = $octal(124, 12);$mode = $octal(100, 8);
        if (!preg_match('~^[A-Za-z0-9_@+.-]+(?:/[A-Za-z0-9_@+.-]+)*$~D', $name)
            || array_intersect(explode('/', $name), ['.', '..']) || strlen($name) > 512
            || !in_array($type, ["\0", '0', '5'], true) || $size > 33554432 || $mode > 0777
            || $octal(108, 8) !== 0 || ($type === '5' && $size !== 0)) throw new RuntimeException('invalid_package');
        return ['name' => $name, 'size' => $size, 'mode' => $mode, 'directory' => $type === '5'];
    }

    public static function inventory(string $path, string $name, string $version, string $arch, ?string $core = null): array
    {
        $sources = null;
        return self::scan($path, $name, $version, $arch, $core, $sources);
    }

    public static function bootstrapFilename(string $name): ?string
    {
        if ($name === 'lib/nfqws2-asus/keenetic-pair-bootstrap.php') return 'pair-bootstrap.php';
        return preg_match('~^share/nfqws-asus-web/(platform-profile\.json|[A-Za-z0-9_][A-Za-z0-9_.-]*\.php)$~D',
            $name, $match) ? $match[1] : null;
    }

    public static function bootstrapPayload(string $path, string $version, string $arch, string $core): array
    {
        $sources = [];
        self::scan($path, 'nfqws2-keenetic-community', $version, $arch, $core, $sources);
        return $sources;
    }

    private static function scan(string $path, string $name, string $version, string $arch, ?string $core, ?array &$sources): array
    {
        $control = AsusUpdatePackage::nativeControl($path);
        if (($control['Package'] ?? null) !== $name || ($control['Version'] ?? null) !== $version
            || ($control['Architecture'] ?? null) !== $arch
            || ($core !== null && !in_array('nfqws2-keenetic (= '.$core.')', array_map('trim', explode(',', $control['Depends'] ?? '')), true))) {
            throw new RuntimeException('invalid_package');
        }
        $outer = gzopen($path, 'rb');if (!$outer) throw new RuntimeException('invalid_package');
        $temporary = dirname($path).'/.pair-data-'.bin2hex(random_bytes(8));
        $out = fopen($temporary, 'xb');chmod($temporary, 0600);$data = null;$found = false;
        try {
            for ($n = 0; $n < 4; $n++) {
                $h = self::header(self::read($outer, 512));if ($h === null) break;
                for ($left = $h['size']; $left > 0;) {
                    $part = self::read($outer, min(65536, $left));$left -= strlen($part);
                    if ($h['name'] === 'data.tar.gz' && fwrite($out, $part) !== strlen($part)) throw new RuntimeException('insufficient_space');
                }
                if ($h['size'] % 512) self::read($outer, 512 - $h['size'] % 512);
                if ($h['name'] === 'data.tar.gz') {$found = true;break;}
            }
            if (!$found || !fflush($out)) throw new RuntimeException('invalid_package');
            fclose($out);$out = null;$data = gzopen($temporary, 'rb');$files = [];$seen = [];$total = 0;$sourceBytes = 0;
            for ($n = 0; $n < 16384; $n++) {
                $h = self::header(self::read($data, 512));
                if ($h === null) {if ($files === []) throw new RuntimeException('invalid_package');ksort($files);return $files;}
                $file = $h['name'];
                // This transaction must not replace its interpreter, package manager or Entware libraries.
                if (!str_starts_with($file.'/', 'opt/') || isset($seen[$file])
                    || preg_match('~^opt/(?:bin|sbin)(?:/|$)|^opt/lib/(?:opkg|php[0-9]*)(?:/|$)|^opt/lib/[^/]+\.(?:so|a)~', $file)) {
                    throw new RuntimeException('invalid_package');
                }
                $seen[$file] = true;if ($h['directory']) continue;
                $total += $h['size'];if ($total > 134217728) throw new RuntimeException('invalid_package');
                $relative = substr($file, 4);
                $source = $sources !== null ? self::bootstrapFilename($relative) : null;
                if ($source !== null) {
                    $sourceBytes += $h['size'];
                    if (isset($sources[$source]) || ($h['mode'] & 0022) !== 0 || $h['size'] < 1
                        || $h['size'] > 4194304 || $sourceBytes > 33554432) throw new RuntimeException('runtime_limit');
                    $sources[$source] = '';
                }
                $hash = hash_init('sha256');
                for ($left = $h['size']; $left > 0;) {
                    $part = self::read($data, min(65536, $left));
                    hash_update($hash, $part);
                    if ($source !== null) $sources[$source] .= $part;
                    $left -= strlen($part);
                }
                if ($h['size'] % 512) self::read($data, 512 - $h['size'] % 512);
                $files[$relative] = ['mode' => $h['mode'], 'size' => $h['size'], 'sha256' => hash_final($hash)];
            }
            throw new RuntimeException('invalid_package');
        } finally {
            if (is_resource($outer)) gzclose($outer);if (is_resource($data)) gzclose($data);
            if (is_resource($out)) fclose($out);@unlink($temporary);
        }
    }

    public static function factory(string $name): bool
    {
        return in_array($name, ['etc/nfqws2/blobs/quic_initial.bin', 'etc/nfqws2/blobs/tls_clienthello.bin',
            'etc/nfqws2/lua/zapret-pcap.lua.gz', 'etc/nfqws2/lua/zapret-obfs.lua.gz', 'etc/nfqws2/lua/zapret-lib.lua.gz',
            'etc/nfqws2/lua/zapret-auto.lua.gz', 'etc/nfqws2/lua/zapret-antidpi.lua.gz', 'etc/nfqws2/lua/zapret-tests.lua.gz'], true);
    }

    public static function mutable(string $name): bool
    {
        return (str_starts_with($name, 'etc/nfqws2/') && !self::factory($name))
            || str_starts_with($name, 'etc/nfqws-asus-web/');
    }

    public static function verifyFile(string $name, array $meta): void
    {
        $path = AsusUpdateStore::installed($name);AsusUpdateStore::noLinks($path);clearstatcache(true, $path);$s = @lstat($path);
        if (!$s || ($s['mode'] & 0170000) !== 0100000 || $s['uid'] !== 0 || $s['nlink'] !== 1
            || ($s['mode'] & 07777) !== $meta['mode'] || $s['size'] !== $meta['size']
            || hash_file('sha256', $path) !== $meta['sha256']) throw new RuntimeException('settings_changed');
    }

    public static function verify(array $files): void
    {
        foreach ($files as $name => $meta) if (!self::mutable($name)) self::verifyFile($name, $meta);
    }
}
