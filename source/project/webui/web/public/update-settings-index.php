<?php
require_once __DIR__.'/update-store.php';

/** Protected, streaming settings inventory for ASUS updates and their rollback. */
final class AsusUpdateSettingsIndex
{
    public const HEADER = 'snapshot-v2.json';
    public const STAGING = 'staging-v2.json';
    public const RECORDS = 'snapshot-files.jsonl';
    public const STAGING_TEMP = '.stage-staging-v2.json';

    // The header has only fixed fields and up to two entries per stock resource.
    private const HEADER_LIMIT = 262144;
    private const RECORD_LIMIT = 8192;
    private const META_KEYS = ['mode', 'size', 'sha256', 'uid', 'gid'];

    private static function isSha(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    public static function validFile(string $relative, array $meta, int $owner): bool
    {
        $config = in_array($relative, [
            'etc/nfqws-asus-web/auth.json',
            'etc/nfqws-asus-web/device-profiles-lab/active.json',
            'etc/nfqws-asus-web/device-profiles-lab/draft.json',
            'etc/nfqws-asus-web/device-profiles-lab/last-good.json',
            'etc/nfqws-asus-web/smartdns/layout.json',
            'etc/nfqws-asus-web/support-relay.json',
            'etc/nfqws-asus-web/update-channel.json',
        ], true) || preg_match('~^etc/nfqws-asus-web/device-profiles-lab/library/saved-[a-f0-9]{16}\.json$~D', $relative) === 1;
        if (!$config && (strlen($relative) > 4095 ||
            preg_match('~^etc/nfqws2/(?:[a-zA-Z0-9_.-]{1,128}/)*[a-zA-Z0-9_.-]{1,128}$~D', $relative) !== 1 ||
            array_intersect(explode('/', $relative), ['.', '..']))) {
            return false;
        }
        if (array_keys($meta) !== self::META_KEYS ||
            !is_int($meta['mode']) || $meta['mode'] < 0 || $meta['mode'] > 0777 ||
            !is_int($meta['size']) || $meta['size'] < 0 || !self::isSha($meta['sha256']) ||
            !is_int($meta['uid']) || $meta['uid'] < 0 || $meta['uid'] > 4294967295 ||
            !is_int($meta['gid']) || $meta['gid'] < 0 || $meta['gid'] > 4294967295) {
            return false;
        }
        if ($meta['uid'] === $owner) {
            return true;
        }
        if ($meta['uid'] !== 65534) {
            return false;
        }
        if (preg_match('~^etc/nfqws2/lists/[a-zA-Z0-9_.-]+$~D', $relative) === 1) {
            return true;
        }
        // Only these two types of saved lists can be written by the learner.
        return ($meta['mode'] & 0022) === 0 && preg_match(
            '~^etc/nfqws2/(?:device-profiles/(?:stock|saved-[a-f0-9]{16})|strategy-picker/[a-f0-9]{32}/(?:stock|saved-[a-f0-9]{16}))/lists/[a-zA-Z0-9_.-]{1,128}$~D',
            $relative
        ) === 1;
    }

    private static function stockResources(array $resources): void
    {
        if (count($resources) > 1024) {
            throw new RuntimeException('invalid_state');
        }
        foreach ($resources as $relative => $meta) {
            if (!is_string($relative) ||
                preg_match('~^etc/nfqws2/(?:lua|blobs)/(?!\.{1,2}$)[a-zA-Z0-9_.-]{1,128}$~D', $relative) !== 1 ||
                !is_array($meta) || count($meta) !== 2 || !is_int($meta['bytes'] ?? null) ||
                $meta['bytes'] < 0 || !self::isSha($meta['sha256'] ?? null)) {
                throw new RuntimeException('invalid_state');
            }
        }
    }

    private static function header(array $header): void
    {
        if (array_keys($header) !== ['schema', 'bytes', 'sha256', 'count', 'total', 'package_resources'] ||
            $header['schema'] !== 2 || !is_int($header['bytes']) || $header['bytes'] < 0 ||
            !self::isSha($header['sha256']) || !is_int($header['count']) || $header['count'] < 0 ||
            !is_int($header['total']) || $header['total'] < 0 || !is_array($header['package_resources'])) {
            throw new RuntimeException('invalid_state');
        }
        self::stockResources($header['package_resources']);
    }

    private static function directory(string $directory, int $owner): void
    {
        AsusUpdateStore::noLinks($directory);
        clearstatcache(true, $directory);
        $info = @lstat($directory);
        if (!$info || ($info['mode'] & 0177777) !== 0040700 || $info['uid'] !== $owner) {
            throw new RuntimeException('invalid_state');
        }
    }

    /** Validate the exact fixed index files before reading or pruning them. */
    public static function protectedFile(string $path, int $owner): array
    {
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);
        $info = @lstat($path);
        if (!$info || ($info['mode'] & 0177777) !== 0100600 ||
            $info['uid'] !== $owner || $info['nlink'] !== 1 || $info['size'] < 0) {
            throw new RuntimeException('invalid_state');
        }
        return $info;
    }

    private static function unchanged($input, string $path, array $expected, int $owner): void
    {
        $opened = fstat($input);
        $current = self::protectedFile($path, $owner);
        foreach (['dev', 'ino', 'uid', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $key) {
            if (!$opened || $opened[$key] !== $expected[$key] || $current[$key] !== $expected[$key]) {
                throw new RuntimeException('invalid_state');
            }
        }
    }

    private static function writePrivate(string $path, int $owner, callable $write): void
    {
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);
        if (@lstat($path) !== false) {
            throw new RuntimeException('invalid_state');
        }
        $mask = umask(0077);
        try {
            $stream = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (!$stream) {
            throw new RuntimeException('insufficient_space');
        }
        try {
            self::unchanged($stream, $path, self::protectedFile($path, $owner), $owner);
            $write($stream);
            if (!fflush($stream) || !fsync($stream)) {
                throw new RuntimeException('insufficient_space');
            }
            self::unchanged($stream, $path, self::protectedFile($path, $owner), $owner);
        } finally {
            fclose($stream);
        }
    }

    private static function syncDirectory(string $directory): void
    {
        $stream = @fopen($directory, 'rb');
        if (!$stream) {
            throw new RuntimeException('insufficient_space');
        }
        try {
            if (!fsync($stream)) {
                throw new RuntimeException('insufficient_space');
            }
        } finally {
            fclose($stream);
        }
    }

    private static function publish(string $directory, string $source, string $target, int $owner): void
    {
        self::directory($directory, $owner);
        self::protectedFile($directory.'/'.$source, $owner);
        $destination = $directory.'/'.$target;
        clearstatcache(true, $destination);
        // The enclosing operation holds its existing worker lease in both writers.
        if (@lstat($destination) !== false || !rename($directory.'/'.$source, $destination)) {
            throw new RuntimeException('invalid_state');
        }
        self::syncDirectory($directory);
    }

    private static function add(int $total, int $size): int
    {
        if ($size > PHP_INT_MAX - $total) {
            throw new RuntimeException('output_limit');
        }
        return $total + $size;
    }

    private static function accept(string $relative, array $meta, ?string $previous, array &$stock, int $owner): void
    {
        if (!self::validFile($relative, $meta, $owner) ||
            ($previous !== null && strcmp($previous, $relative) >= 0)) {
            throw new RuntimeException('invalid_state');
        }
        if (isset($stock[$relative])) {
            if ($stock[$relative]['bytes'] !== $meta['size'] || !hash_equals($stock[$relative]['sha256'], $meta['sha256'])) {
                throw new RuntimeException('invalid_state');
            }
            unset($stock[$relative]);
        }
    }

    /** Files must be ordered by bytewise comparison of the full relative path. */
    public static function write(string $directory, iterable $files, array $resources, int $owner): array
    {
        self::directory($directory, $owner);
        self::stockResources($resources);
        foreach ([self::HEADER, self::STAGING, self::STAGING_TEMP] as $name) {
            clearstatcache(true, $directory.'/'.$name);
            if (@lstat($directory.'/'.$name) !== false) {
                throw new RuntimeException('invalid_state');
            }
        }
        $bytes = $count = $total = 0;
        $hash = hash_init('sha256');
        self::writePrivate($directory.'/'.self::RECORDS, $owner,
            function ($stream) use ($files, $resources, $owner, $hash, &$bytes, &$count, &$total): void {
                $previous = null;
                foreach ($files as $relative => $meta) {
                    if (!is_string($relative) || !is_array($meta)) {
                        throw new RuntimeException('invalid_state');
                    }
                    self::accept($relative, $meta, $previous, $resources, $owner);
                    $line = json_encode([$relative, $meta], JSON_THROW_ON_ERROR)."\n";
                    $size = strlen($line);
                    if ($size > self::RECORD_LIMIT || fwrite($stream, $line) !== $size) {
                        throw new RuntimeException('insufficient_space');
                    }
                    hash_update($hash, $line);
                    $bytes = self::add($bytes, $size);
                    $total = self::add($total, $meta['size']);
                    ++$count;
                    $previous = $relative;
                }
                if ($resources !== []) {
                    throw new RuntimeException('invalid_state');
                }
            });
        $header = ['schema'=>2, 'bytes'=>$bytes, 'sha256'=>hash_final($hash), 'count'=>$count,
            'total'=>$total, 'package_resources'=>$resources];
        $raw = json_encode($header, JSON_THROW_ON_ERROR);
        if (strlen($raw) > self::HEADER_LIMIT) {
            throw new RuntimeException('invalid_state');
        }
        self::writePrivate($directory.'/'.self::STAGING_TEMP, $owner, static function ($stream) use ($raw): void {
            if (fwrite($stream, $raw) !== strlen($raw)) {
                throw new RuntimeException('insufficient_space');
            }
        });
        self::publish($directory, self::STAGING_TEMP, self::STAGING, $owner);
        return $header;
    }

    public static function read(string $directory, int $owner, bool $staging = false): array
    {
        self::directory($directory, $owner);
        $path = $directory.'/'.($staging ? self::STAGING : self::HEADER);
        $expected = self::protectedFile($path, $owner);
        if ($expected['size'] > self::HEADER_LIMIT) {
            throw new RuntimeException('invalid_state');
        }
        $input = @fopen($path, 'rb');
        if (!$input) {
            throw new RuntimeException('invalid_state');
        }
        try {
            self::unchanged($input, $path, $expected, $owner);
            $raw = stream_get_contents($input, self::HEADER_LIMIT + 1);
            if (!is_string($raw) || strlen($raw) !== $expected['size']) {
                throw new RuntimeException('invalid_state');
            }
            self::unchanged($input, $path, $expected, $owner);
        } finally {
            fclose($input);
        }
        try {
            $header = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('invalid_state', 0, $error);
        }
        if (!is_array($header)) {
            throw new RuntimeException('invalid_state');
        }
        self::header($header);
        return $header;
    }

    private static function records($stream): Generator
    {
        while (($line = fgets($stream, self::RECORD_LIMIT + 1)) !== false) {
            if (!str_ends_with($line, "\n")) {
                throw new RuntimeException('invalid_state');
            }
            try {
                $record = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new RuntimeException('invalid_state', 0, $error);
            }
            if (!is_array($record) || array_keys($record) !== [0, 1] ||
                !is_string($record[0]) || !is_array($record[1])) {
                throw new RuntimeException('invalid_state');
            }
            yield [$line, $record[0], $record[1]];
        }
        if (!feof($stream)) {
            throw new RuntimeException('invalid_state');
        }
    }

    public static function files(string $directory, array $header, int $owner): Generator
    {
        self::header($header);
        self::directory($directory, $owner);
        $path = $directory.'/'.self::RECORDS;
        $expected = self::protectedFile($path, $owner);
        if ($expected['size'] !== $header['bytes']) {
            throw new RuntimeException('invalid_state');
        }
        $input = @fopen($path, 'rb');
        if (!$input) {
            throw new RuntimeException('invalid_state');
        }
        try {
            if (!flock($input, LOCK_SH | LOCK_NB)) {
                throw new RuntimeException('invalid_state');
            }
            self::unchanged($input, $path, $expected, $owner);
            $hash = hash_init('sha256');
            $count = $total = 0;
            $previous = null;
            $stock = $header['package_resources'];
            foreach (self::records($input) as [$line, $relative, $meta]) {
                self::accept($relative, $meta, $previous, $stock, $owner);
                $total = self::add($total, $meta['size']);
                hash_update($hash, $line);
                ++$count;
                $previous = $relative;
            }
            if ($count !== $header['count'] || $total !== $header['total'] || $stock !== [] ||
                !hash_equals($header['sha256'], hash_final($hash)) || !rewind($input)) {
                throw new RuntimeException('invalid_state');
            }
            self::unchanged($input, $path, $expected, $owner);
            foreach (self::records($input) as [, $relative, $meta]) {
                yield $relative => $meta;
            }
        } finally {
            fclose($input);
        }
    }

    public static function commit(string $directory, int $owner): void
    {
        $files = self::files($directory, self::read($directory, $owner, true), $owner);
        // Starting iteration validates the entire index before any record is exposed.
        $files->valid();
        unset($files);
        self::publish($directory, self::STAGING, self::HEADER, $owner);
    }
}
