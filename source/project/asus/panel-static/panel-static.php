<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2).'/share/nfqws-asus-web/update-manifest.php';
require_once dirname(__DIR__, 2).'/share/nfqws-asus-web/share-read.php';

/**
 * Read-only entry point for the static panel selector.
 * The writer admits exact assets only after verifying the signed source package.
 */
final class AsusStaticPanel
{
    private const MAX_INDEX_BYTES = 16384;
    private const MAX_MANIFEST_BYTES = 32768;
    private const MAX_ASSET_BYTES = 8388608;
    private AsusShareRead $paths;
    private string $physical;

    public function __construct(
        private string $store,
        private string $factoryIndex,
        private string $compatibility,
        private ?string $trustedKey,
        private int $owner = 0,
        string $optAlias = '/opt',
    ) {
        $physical = realpath($optAlias);
        $prefix = $optAlias.'/';
        if ($physical === false || !str_starts_with($store, $prefix) || !str_starts_with($factoryIndex, $prefix)) {
            throw new RuntimeException('panel_index_unavailable');
        }
        $this->paths = new AsusShareRead($owner, $physical, $optAlias);
        $this->physical = $physical;
        $this->store = $physical.substr($store, strlen($optAlias));
        $this->factoryIndex = $physical.substr($factoryIndex, strlen($optAlias));
    }

    public static function installed(): self
    {
        $panel = new self(
            '/opt/var/lib/nfqws2-asus/panel-static',
            '/opt/share/nfqws-asus-web/index.html',
            '',
            null,
        );
        $shared = $panel->physical.'/share/nfqws2-asus';
        $pin = trim($panel->readFile($shared.'/panel-backend.sha256', 65, 0644) ?? '');
        if (self::id($pin)) {
            $panel->compatibility = $pin;
            $panel->trustedKey = $panel->readFile($shared.'/update-release-key.pem', 4096, 0644);
        }
        return $panel;
    }

    public static function decodeSelection(string $raw): stdClass
    {
        $state = AsusSupportSchema::decode($raw, 512, 'invalid_panel_selector');
        if (!self::hasKeys($state, ['generation', 'active', 'previous'])
            || !is_int($state->generation) || $state->generation < 1
            || ($state->active !== null && !self::id($state->active))
            || ($state->previous !== null && !self::id($state->previous))
            || ($state->active !== null && $state->active === $state->previous)) {
            throw new RuntimeException('invalid_panel_selector');
        }
        return $state;
    }

    public static function selectionName(string $pin): string
    {
        if (!self::id($pin)) {
            throw new RuntimeException('invalid_panel_compatibility');
        }
        return 'current-'.$pin.'.json';
    }

    public function index(): string
    {
        $index = $this->selectedIndex();
        if ($index !== null) {
            return $index;
        }

        $factory = $this->readFile($this->factoryIndex, self::MAX_INDEX_BYTES, 0644);
        if ($factory === null) {
            throw new RuntimeException('panel_index_unavailable');
        }
        return $factory;
    }

    private function selectedIndex(): ?string
    {
        if ($this->trustedKey === null
            || !$this->privateDirectory($this->store)
            || !$this->privateDirectory($this->store.'/manifests')
            || !$this->privateDirectory($this->store.'/indexes')) {
            return null;
        }

        try {
            $rawState = $this->readFile($this->store.'/'.self::selectionName($this->compatibility), 512, 0600);
            $state = self::decodeSelection($rawState ?? '');
            if ($state->active === null) {
                return null;
            }

            $rawManifest = $this->readFile(
                $this->store.'/manifests/'.$state->active.'.json',
                self::MAX_MANIFEST_BYTES,
                0600,
            );
            if ($rawManifest === null || !hash_equals($state->active, hash('sha256', $rawManifest))) {
                return null;
            }
            $signature = $this->readFile($this->store.'/manifests/'.$state->active.'.sig', 1024, 0600);
            if ($signature === null) {
                return null;
            }
            AsusPackageManifest::verifySignature($rawManifest, $signature, $this->trustedKey);

            $files = self::manifestFiles($rawManifest, $this->compatibility);
            $pin = $files['index.html'] ?? null;
            if ($pin === null) {
                return null;
            }

            $body = $this->readFile($this->store.'/indexes/'.$state->active.'.html', $pin->size, 0600);
            return $body !== null && strlen($body) === $pin->size && hash_equals($pin->sha256, hash('sha256', $body))
                ? $body : null;
        } catch (RuntimeException) {
            return null;
        }
    }

    public static function manifestFiles(string $raw, string $compatibility): ?array
    {
        $manifest = AsusSupportSchema::decode($raw, self::MAX_MANIFEST_BYTES, 'invalid_panel_manifest');
        if (!self::hasKeys($manifest, ['schema', 'arch', 'build', 'package_sha256', 'compatible_payload', 'files'])
            || $manifest->schema !== 1 || $manifest->arch !== 'aarch64-3.10'
            || !is_int($manifest->build) || $manifest->build < 1
            || !self::id($manifest->package_sha256)
            || !self::id($manifest->compatible_payload)
            || !hash_equals($compatibility, $manifest->compatible_payload)
            || !($manifest->files instanceof stdClass)) {
            return null;
        }

        $files = (array)$manifest->files;
        if (!isset($files['index.html']) || count($files) < 2 || count($files) > 128) {
            return null;
        }
        foreach ($files as $name => $pin) {
            $index = $name === 'index.html';
            $limit = $index ? self::MAX_INDEX_BYTES : self::MAX_ASSET_BYTES;
            if ((!$index && !preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\.[A-Za-z0-9_-]{8}\.(?:js|css)\z/', (string)$name))
                || !self::hasKeys($pin, ['sha256', 'size'])
                || !self::id($pin->sha256) || !is_int($pin->size) || $pin->size < 1 || $pin->size > $limit) {
                return null;
            }
        }
        return $files;
    }

    private static function hasKeys(mixed $value, array $keys): bool
    {
        return $value instanceof stdClass && count((array)$value) === count($keys)
            && array_diff_key(array_fill_keys($keys, true), (array)$value) === [];
    }

    private static function id(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    private function privateDirectory(string $path): bool
    {
        if (!$this->paths->directory($path)) {
            return false;
        }
        clearstatcache(true, $path);
        $info = @lstat($path);
        return $info !== false && $info['uid'] === $this->owner && ($info['mode'] & 0177777) === 0040700;
    }

    private function readFile(string $path, int $limit, int $mode): ?string
    {
        // A selector rename between lstat and open permits a second fresh lookup.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            if (!$this->paths->directory(dirname($path))) {
                return null;
            }
            clearstatcache(true, $path);
            $before = @lstat($path);
            if ($before === false || $before['uid'] !== $this->owner || $before['nlink'] !== 1
                || ($before['mode'] & 0177777) !== (0100000 | $mode)) {
                return null;
            }

            $file = @fopen($path, 'rb');
            if ($file === false) {
                continue;
            }
            try {
                $opened = fstat($file);
                if ($opened === false || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']) {
                    continue;
                }
                if ($opened['mode'] !== $before['mode'] || $opened['uid'] !== $this->owner
                    || $opened['nlink'] > 1 || $opened['size'] < 1 || $opened['size'] > $limit) {
                    return null;
                }

                $data = stream_get_contents($file, $limit + 1);
                return is_string($data) && strlen($data) === $opened['size']
                    && $this->paths->directory(dirname($path)) ? $data : null;
            } finally {
                fclose($file);
            }
        }
        return null;
    }
}
