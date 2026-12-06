<?php
declare(strict_types=1);
require_once __DIR__.'/update-transport.php';

/** An operator can stage an exact signed release without changing the public feed. */
final class NfqwsOpenWrtStagedUpdateSource implements AsusUpdateSource
{
    public const DIRECTORY = 'openwrt-release';

    public function __construct(private AsusUpdateStore $store) {}

    private function path(string $name): string
    {
        $directory = $this->store->path(self::DIRECTORY);
        clearstatcache(true, $directory);
        $stat = @lstat($directory);
        if (!$stat || ($stat['mode'] & 0177777) !== 0040700 || $stat['uid'] !== 0) {
            throw new RuntimeException('invalid_channel');
        }
        return self::DIRECTORY.'/'.$name;
    }

    public function manifest(): array
    {
        $json = $this->store->readFile($this->path('openwrt-release.json'), 32768);
        $signature = $this->store->readFile($this->path('openwrt-release.sig'), 1024);
        if ($json === null || $signature === null) throw new RuntimeException('download_failed');
        return ['json' => $json, 'signature' => rtrim($signature, "\n")];
    }

    /** The normal package inspector authenticates the copied archive before opkg or apk runs. */
    public function download(array $package, string $destination): void
    {
        $size = $package['size'] ?? null;
        $filename = $package['filename'] ?? null;
        if (!is_int($size) || $size < 1 || $size > 33554432 || !is_string($filename)
            || !preg_match('/^nfqws2-native_[A-Za-z0-9._+-]+\.(?:ipk|apk)$/D', $filename)) {
            throw new RuntimeException('invalid_manifest');
        }
        $source = $this->store->path($this->path($filename));
        clearstatcache(true, $source);
        $stat = @lstat($source);
        if (!$stat || ($stat['mode'] & 0177777) !== 0100600 || $stat['uid'] !== 0
            || $stat['nlink'] !== 1 || $stat['size'] !== $size) {
            throw new RuntimeException('download_failed');
        }
        AsusUpdateStore::noLinks($destination);
        $input = @fopen($source, 'rb');
        if ($input === false) throw new RuntimeException('download_failed');
        $output = null;
        $copied = false;
        try {
            $actual = fstat($input);
            if (!$actual || $actual['dev'] !== $stat['dev'] || $actual['ino'] !== $stat['ino']) {
                throw new RuntimeException('download_failed');
            }
            $mask = umask(0077);
            try { $output = @fopen($destination, 'xb'); }
            finally { umask($mask); }
            if (!is_resource($output) || stream_copy_to_stream($input, $output, $size + 1) !== $size
                || !fflush($output)) throw new RuntimeException('download_failed');
            $copied = true;
        } finally {
            fclose($input);
            if (is_resource($output)) {
                fclose($output);
                if (!$copied) @unlink($destination);
            }
        }
    }
}
