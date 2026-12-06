<?php
declare(strict_types=1);

/** Call from the trusted installer after signed candidate selection, before including any copied source. */
final class NfqwsKeeneticPairBootstrapSources
{
    /** Stage only executable sources from the authenticated inbox. This does not launch them. */
    public static function stage(AsusUpdateStore $store, string $revision): string
    {
        if (!in_array(PHP_SAPI, ['cli', 'cgi-fcgi'], true) || isset($_SERVER['REQUEST_METHOD'])
            || !preg_match('/^Uid:\s+0\s+0\s+0\s+0\s*$/m', (string)file_get_contents('/proc/self/status'))
            || NfqwsPlatform::current() !== 'keenetic-entware') throw new RuntimeException('unsupported_runtime');
        $updater = new NfqwsKeeneticUpdate($store, localBootstrap: true);
        $candidate = $updater->manualBootstrapCandidate($revision);
        $package = $candidate['package'];
        $archive = $store->path('keenetic-release/'.$package['sha256'].'.ipk');
        $parent = AsusUpdateStore::installed('lib/nfqws2-asus');
        self::protectedParents($parent);
        $existing = self::existing($updater, $candidate, $archive, $parent);
        if ($existing !== null) return $existing;

        try {$lease = (new AsusUpdateGuard($store))->mutationLease();}
        catch (RuntimeException $error) {
            if ($error->getMessage() !== 'busy') throw $error;
            $existing = self::existing($updater, $candidate, $archive, $parent);
            if ($existing !== null) return $existing;
            throw $error;
        }
        $directory = null;
        $written = [];
        try {
            $existing = self::existing($updater, $candidate, $archive, $parent);
            if ($existing !== null) return $existing;
            $expected = ['size' => $package['size'], 'sha256' => $package['sha256']];
            if (self::fileProof($archive, 33554432) !== $expected) throw new RuntimeException('download_hash');
            $sources = NfqwsKeeneticPairPackage::bootstrapPayload($archive,
                $candidate['package_version'], $package['family'], $candidate['core_version']);
            if (self::fileProof($archive, 33554432) !== $expected) throw new RuntimeException('download_hash');

            $target = $parent.'/manual-pair-'.bin2hex(random_bytes(16));
            $mask = umask(0077);
            try {if (!mkdir($target, 0700)) throw new RuntimeException('unsupported_runtime');}
            finally {umask($mask);}
            $directory = $target;
            foreach ($sources as $name => $raw) {
                $path = $directory.'/'.$name;
                $mask = umask(0077);
                try {$handle = @fopen($path, 'xb');}
                finally {umask($mask);}
                if (!$handle) throw new RuntimeException('runtime_changed');
                $written[] = $path;
                try {
                    if (fwrite($handle, $raw) !== strlen($raw) || !fflush($handle) || !fsync($handle)) {
                        throw new RuntimeException('runtime_changed');
                    }
                } finally {fclose($handle);}
            }
            self::verify($candidate, $archive, $directory);
            NfqwsKeeneticPairFs::sync($directory);
            NfqwsKeeneticPairFs::sync($parent);
            return $directory;
        } catch (Throwable $error) {
            foreach ($written as $path) @unlink($path);
            if ($directory !== null) @rmdir($directory);
            throw $error;
        } finally {flock($lease, LOCK_UN);fclose($lease);}
    }

    private static function existing(NfqwsKeeneticUpdate $updater, array $candidate, string $archive, string $parent): ?string
    {
        $job = $updater->manualBootstrapOperation($candidate);
        if ($job === null) return null;
        if (!in_array($job['state'], ['preparing', 'prepared'], true)) throw new RuntimeException('busy');
        $directory = $parent.'/manual-pair-'.$job['request_id'];
        self::verify($candidate, $archive, $directory);
        return $directory;
    }

    private static function protectedParents(string $directory): void
    {
        for ($path = $directory; $path !== '/'; $path = dirname($path)) {
            $stat = @lstat($path);
            if (!$stat || ($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== 0
                || (($stat['mode'] & 0022) !== 0 && ($stat['mode'] & 01000) === 0)) {
                throw new RuntimeException('unsupported_runtime');
            }
        }
    }

    private static function fileProof(string $path, int $cap): array
    {
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0177777) !== 0100600 || $stat['uid'] !== 0 || $stat['nlink'] !== 1
            || $stat['size'] < 1 || $stat['size'] > $cap) throw new RuntimeException('runtime_changed');
        $keys = array_flip(['dev', 'ino', 'uid', 'gid', 'mode', 'nlink', 'size', 'mtime', 'ctime']);
        $handle = @fopen($path, 'rb');
        if (!$handle) throw new RuntimeException('runtime_changed');
        try {
            $initial = fstat($handle);
            if (!$initial || array_intersect_key($initial, $keys) !== array_intersect_key($stat, $keys)) {
                throw new RuntimeException('runtime_changed');
            }
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $handle, $stat['size']) !== $stat['size']) {
                throw new RuntimeException('runtime_changed');
            }
            $final = fstat($handle);
            clearstatcache(true, $path);
            $named = @lstat($path);
            if (!$final || !$named || array_intersect_key($final, $keys) !== array_intersect_key($initial, $keys)
                || array_intersect_key($named, $keys) !== array_intersect_key($initial, $keys)) {
                throw new RuntimeException('runtime_changed');
            }
            return ['size' => $stat['size'], 'sha256' => hash_final($hash)];
        } finally {fclose($handle);}
    }

    public static function verify(array $candidate, string $archive, string $directory): void
    {
        $opt = realpath('/opt');
        if ($opt === false || $opt === '/' || !in_array(dirname($directory), ['/opt/lib/nfqws2-asus', $opt.'/lib/nfqws2-asus'], true)
            || !preg_match('/^manual-pair-[a-f0-9]{32}$/D', basename($directory))) {
            throw new RuntimeException('unsupported_runtime');
        }
        $directory = $opt.'/lib/nfqws2-asus/'.basename($directory);
        self::protectedParents($directory);
        if ((fileperms($directory) & 0777) !== 0700) throw new RuntimeException('unsupported_runtime');
        $package = $candidate['package'];
        $expectedArchive = ['size' => $package['size'], 'sha256' => $package['sha256']];
        if (self::fileProof($archive, 33554432) !== $expectedArchive) throw new RuntimeException('download_hash');
        $inventory = NfqwsKeeneticPairPackage::inventory($archive, 'nfqws2-keenetic-community',
            $candidate['package_version'], $package['family'], $candidate['core_version']);
        if (self::fileProof($archive, 33554432) !== $expectedArchive) throw new RuntimeException('download_hash');
        $expected = [];
        $bytes = 0;
        foreach ($inventory as $path => $metadata) {
            $name = NfqwsKeeneticPairPackage::bootstrapFilename($path);
            if ($name === null) continue;
            if (isset($expected[$name]) || ($metadata['mode'] & 0022) !== 0) throw new RuntimeException('runtime_changed');
            $bytes += $metadata['size'];
            if ($bytes > 33554432) throw new RuntimeException('runtime_limit');
            $expected[$name] = ['size' => $metadata['size'], 'sha256' => $metadata['sha256']];
        }
        $present = @scandir($directory);
        $names = array_keys($expected);sort($names, SORT_STRING);
        if (!isset($expected['pair-bootstrap.php'], $expected['keenetic-update.php'], $expected['platform-profile.json'])
            || $present === false || array_values(array_diff($present, ['.', '..'])) !== $names) {
            throw new RuntimeException('runtime_changed');
        }
        foreach ($expected as $name => $proof) {
            if (self::fileProof($directory.'/'.$name, 4194304) !== $proof) throw new RuntimeException('runtime_changed');
        }
    }
}
