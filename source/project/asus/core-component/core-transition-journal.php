<?php
declare(strict_types=1);

/** The caller holds the package and core lifecycle locks for mutations. */
final class AsusCoreTransitionJournal
{
    private const LIMIT = 1024;
    private string $path;
    private array $directory;

    public function __construct(private string $root, private int $owner = 0)
    {
        $this->root = rtrim($root, '/');
        if (!str_starts_with($this->root, '/') || str_contains($root, "\0") ||
            array_intersect(['', '.', '..'], explode('/', substr($this->root, 1)))) {
            throw new RuntimeException('unsafe_core_path');
        }
        $this->path = $this->root.'/transition.json';
        $this->directory = $this->directoryStat();
    }

    public function read(): ?array
    {
        return $this->load()['record'] ?? null;
    }

    public function begin(array $record): void
    {
        $record = self::validate($record);
        $raw = json_encode($record, JSON_THROW_ON_ERROR)."\n";
        $this->requireEmpty();

        $temporary = $this->root.'/.transition-'.bin2hex(random_bytes(16));
        $mask = umask(0077);
        try {
            $file = @fopen($temporary, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) throw new RuntimeException('core_storage_unavailable');
        try {
            if (fwrite($file, $raw) !== strlen($raw) || !fflush($file) || !fsync($file)) {
                throw new RuntimeException('core_storage_unavailable');
            }
            $written = fstat($file);
            if ($written === false || $written['uid'] !== $this->owner || ($written['mode'] & 0177777) !== 0100600 ||
                $written['nlink'] !== 1) {
                throw new RuntimeException('unsafe_core_path');
            }
            $this->requireEmpty();
            if (!@rename($temporary, $this->path)) throw new RuntimeException('core_storage_unavailable');
            $this->syncDirectory();
        } finally {
            fclose($file);
            if (self::stat($temporary) !== false) @unlink($temporary);
        }
    }

    public function clear(array $expected): void
    {
        $expected = self::validate($expected);
        $current = $this->load();
        if ($current === null || $current['record'] !== $expected) {
            throw new RuntimeException('stale_core_transition');
        }
        $this->assertDirectory();
        $named = self::stat($this->path);
        if ($named === false || !self::sameFile($current['stat'], $named)) {
            throw new RuntimeException('unsafe_core_path');
        }
        if (!@unlink($this->path)) throw new RuntimeException('core_storage_unavailable');
        $this->syncDirectory();
    }

    private function requireEmpty(): void
    {
        if ($this->load() !== null) throw new RuntimeException('core_transition_pending');
    }

    private function load(): ?array
    {
        $this->assertDirectory();
        $before = self::stat($this->path);
        if ($before === false) return null;
        if (($before['mode'] & 0177777) !== 0100600 || $before['uid'] !== $this->owner ||
            $before['nlink'] !== 1 || $before['size'] > self::LIMIT) {
            throw new RuntimeException('unsafe_core_path');
        }
        $file = @fopen($this->path, 'rb');
        if ($file === false) throw new RuntimeException('core_storage_unavailable');
        try {
            $opened = fstat($file);
            if ($opened === false || !self::sameFile($before, $opened)) {
                throw new RuntimeException('unsafe_core_path');
            }
            $raw = stream_get_contents($file, self::LIMIT + 1);
            $after = fstat($file);
            $named = self::stat($this->path);
            if ($raw === false || strlen($raw) !== $before['size'] ||
                $after === false || $named === false ||
                !self::sameFile($before, $after) || !self::sameFile($before, $named)) {
                throw new RuntimeException('unsafe_core_path');
            }
            $this->assertDirectory();
        } finally {
            fclose($file);
        }
        try {
            $record = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('invalid_core_transition', 0, $error);
        }
        return ['record' => self::validate($record), 'stat' => $before];
    }

    private function directoryStat(): array
    {
        $root = self::stat($this->root);
        if ($root === false || ($root['mode'] & 0177777) !== 0040700 || $root['uid'] !== $this->owner) {
            throw new RuntimeException('unsafe_core_path');
        }
        for ($parent = dirname($this->root); $parent !== '/'; $parent = dirname($parent)) {
            $stat = self::stat($parent);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0040000) {
                throw new RuntimeException('unsafe_core_path');
            }
        }
        return $root;
    }

    private function assertDirectory(): void
    {
        if (!self::sameDirectory($this->directory, $this->directoryStat())) {
            throw new RuntimeException('unsafe_core_path');
        }
    }

    private function syncDirectory(): void
    {
        $this->assertDirectory();
        $directory = @fopen($this->root, 'rb');
        if ($directory === false) throw new RuntimeException('core_storage_unavailable');
        try {
            $stat = fstat($directory);
            if ($stat === false || !self::sameDirectory($this->directory, $stat)) {
                throw new RuntimeException('unsafe_core_path');
            }
            if (!fsync($directory)) throw new RuntimeException('core_storage_unavailable');
        } finally {
            fclose($directory);
        }
    }

    private static function stat(string $path): array|false
    {
        clearstatcache(true, $path);
        return @lstat($path);
    }

    private static function sameDirectory(array $first, array $second): bool
    {
        return $first['dev'] === $second['dev'] && $first['ino'] === $second['ino'] &&
            $first['mode'] === $second['mode'] && $first['uid'] === $second['uid'];
    }

    private static function sameFile(array $first, array $second): bool
    {
        foreach (['dev', 'ino', 'mode', 'uid', 'gid', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
            if ($first[$field] !== $second[$field]) return false;
        }
        return true;
    }

    private static function keys(mixed $value, array $keys): bool
    {
        return is_array($value) && count($value) === count($keys) &&
            array_diff_key(array_fill_keys($keys, true), $value) === [];
    }

    private static function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    private static function validate(mixed $record): array
    {
        if (!self::keys($record, ['schema', 'boot', 'queue', 'config_sha256', 'selection', 'target']) ||
            $record['schema'] !== 1 || !is_string($record['boot']) ||
            !preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $record['boot']) ||
            !is_int($record['queue']) || $record['queue'] < 1 || $record['queue'] > 65535 ||
            !self::hash($record['config_sha256']) ||
            ($record['target'] !== null && !self::hash($record['target']))) {
            throw new RuntimeException('invalid_core_transition');
        }
        $selection = $record['selection'];
        if (!self::keys($selection, ['generation', 'active', 'previous'])) {
            throw new RuntimeException('invalid_core_transition');
        }
        $generation = $selection['generation'];
        $active = $selection['active'];
        $previous = $selection['previous'];
        if (!is_int($generation) || $generation < 0 || $generation > PHP_INT_MAX - 3 ||
            ($active !== null && !self::hash($active)) || ($previous !== null && !self::hash($previous)) ||
            ($generation === 0 ? $active !== null || $previous !== null : $active === $previous) ||
            $record['target'] === $active) {
            throw new RuntimeException('invalid_core_transition');
        }
        return [
            'schema' => 1,
            'boot' => $record['boot'],
            'queue' => $record['queue'],
            'config_sha256' => $record['config_sha256'],
            'selection' => ['generation' => $generation, 'active' => $active, 'previous' => $previous],
            'target' => $record['target'],
        ];
    }
}
