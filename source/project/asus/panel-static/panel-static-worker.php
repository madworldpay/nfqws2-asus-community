<?php
declare(strict_types=1);

/** Root-owned transaction for one independently verified static panel change. */
final class AsusStaticPanelWorker
{
    private const SELECTOR_LIMIT = 512;
    private const MANIFEST_LIMIT = 32768;
    private const SIGNATURE_LIMIT = 1024;
    private const INDEX_LIMIT = 16384;
    private const ASSET = '/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\.[A-Za-z0-9_-]{8}\.(?:js|css)\z/';

    private string $physical;
    private string $root;
    private AsusShareRead $reader;

    public function __construct(
        private AsusUpdateStore $updates,
        private string $optAlias = '/opt',
        private int $owner = 0,
        private mixed $fault = null,
    ) {
        $physical = realpath($optAlias);
        if ($physical === false) throw new RuntimeException('invalid_panel_storage');
        $this->physical = $physical;
        $this->root = $physical.'/var/lib/nfqws2-asus/panel-static';
        $this->reader = new AsusShareRead($owner, $physical, $optAlias);
    }

    public function status(): array
    {
        return $this->statusForPin($this->compatibility());
    }

    private function statusForPin(string $pin): array
    {
        $root = $this->directory($this->root, false);
        if (!$root) return ['generation'=>0, 'active'=>null, 'previous'=>null];
        $current = $this->file($this->root.'/'.AsusStaticPanel::selectionName($pin), self::SELECTOR_LIMIT, 0600, true);
        return $current === null
            ? ['generation'=>0, 'active'=>null, 'previous'=>null]
            : (array)AsusStaticPanel::decodeSelection($current);
    }

    public function install(int $generation, string $input): array
    {
        return $this->transaction($generation, function (array $state, string $stage, array $trust) use ($input): array {
            $input = $this->inputDirectory($input);
            $payload = $input.'/payload';
            $this->inputDirectory($payload);
            $manifest = $this->file($input.'/manifest.json', self::MANIFEST_LIMIT, 0600);
            $signature = $this->file($input.'/manifest.sig', self::SIGNATURE_LIMIT, 0600);
            $files = AsusStaticPanel::manifestFiles($manifest, $trust['pin']);
            if ($files === null) throw new RuntimeException('invalid_panel_manifest');
            $names = $this->payloadNames($payload);
            $id = AsusStaticPanelAdmission::verify($manifest, $signature, $trust['key'], $trust['pin'], $names,
                fn(string $leaf) => $this->open($payload.'/'.$leaf, $files[$leaf]->size, 0600));
            if ($state['active'] === $id) throw new RuntimeException('panel_already_selected');
            $this->verifySelection($state['active'], $trust);

            $this->create($stage.'/manifest.json', $manifest);
            $this->create($stage.'/manifest.sig', $signature);
            foreach ($files as $leaf => $spec) {
                // Reopen only signed names. The verified private copy is what will be published.
                $this->copyPayload($payload.'/'.$leaf, $stage.'/'.$leaf, $spec->size);
            }
            $this->syncDirectory($stage);
            $this->checkpoint('staged');
            if ($this->file($stage.'/manifest.json', self::MANIFEST_LIMIT, 0600) !== $manifest ||
                $this->file($stage.'/manifest.sig', self::SIGNATURE_LIMIT, 0600) !== $signature) {
                throw new RuntimeException('invalid_panel_payload');
            }
            AsusStaticPanelAdmission::verify($manifest, $signature, $trust['key'], $trust['pin'], $names,
                fn(string $leaf) => $this->open($stage.'/'.$leaf, $files[$leaf]->size, 0600));

            $destinations = ['manifest.json'=>$this->root.'/manifests/'.$id.'.json',
                'manifest.sig'=>$this->root.'/manifests/'.$id.'.sig'];
            $fingerprints = ['manifest.json'=>[strlen($manifest), hash('sha256', $manifest)],
                'manifest.sig'=>[strlen($signature), hash('sha256', $signature)]];
            foreach ($files as $leaf => $spec) {
                $destinations[$leaf] = $this->payloadPath($id, $leaf);
                $fingerprints[$leaf] = [$spec->size, $spec->sha256];
                if ($leaf !== 'index.html') {
                    $factory = $this->physical.'/share/nfqws-asus-web/assets/'.$leaf;
                    $this->verifyExisting($factory, $spec->size, $spec->sha256, 0644);
                }
            }
            // Refuse the entire transition before publishing if any immutable filename collides.
            foreach ($destinations as $leaf => $destination) {
                [$size, $sha] = $fingerprints[$leaf];
                $this->verifyExisting($destination, $size, $sha, 0600);
            }
            foreach ($destinations as $leaf => $destination) {
                if ($this->stat($destination) === null && !@rename($stage.'/'.$leaf, $destination)) {
                    throw new RuntimeException('panel_storage_unavailable');
                }
            }
            foreach (['assets', 'indexes', 'manifests'] as $name) $this->syncDirectory($this->root.'/'.$name);
            $this->verifySelection($id, $trust);
            return ['generation'=>$state['generation']+1, 'active'=>$id, 'previous'=>$state['active']];
        });
    }

    public function rollback(int $generation): array
    {
        return $this->transaction($generation, function (array $state, string $stage, array $trust): array {
            if ($state['active'] === $state['previous']) throw new RuntimeException('panel_rollback_unavailable');
            // The predecessor is independently authenticated even if the current index was damaged.
            $this->verifySelection($state['previous'], $trust);
            return ['generation'=>$state['generation']+1, 'active'=>$state['previous'], 'previous'=>$state['active']];
        });
    }

    private function transaction(int $generation, callable $prepare): array
    {
        if ($generation < 0 || $generation === PHP_INT_MAX) throw new RuntimeException('invalid_request');
        $lease = $this->updates->lease('apply.lock');
        try {
            $trust = $this->trust();
            $state = $this->statusForPin($trust['pin']);
            if ($state['generation'] !== $generation) throw new RuntimeException('stale_panel_generation');
            $selector = $this->root.'/'.AsusStaticPanel::selectionName($trust['pin']);
            $this->format();
            $this->cleanStages();
            $stage = $this->root.'/.stage-'.bin2hex(random_bytes(16));
            if (!@mkdir($stage, 0700)) throw new RuntimeException('panel_storage_unavailable');
            try {
                $next = $prepare($state, $stage, $trust);
                $this->create($stage.'/current.json', json_encode($next, JSON_THROW_ON_ERROR)."\n");
                $this->syncDirectory($stage);
                if ($this->statusForPin($trust['pin']) !== $state || $this->trust() !== $trust) throw new RuntimeException('stale_panel_generation');
                $this->checkpoint('before-selector-rename');
                if (!@rename($stage.'/current.json', $selector)) throw new RuntimeException('panel_storage_unavailable');
                $this->checkpoint('after-selector-rename');
                $this->syncDirectory($this->root);
                return $next;
            } finally {
                $this->removeStage($stage);
            }
        } finally {fclose($lease);}
    }

    private function trust(): array
    {
        return ['pin'=>$this->compatibility(),
            'key'=>$this->file($this->physical.'/share/nfqws2-asus/update-release-key.pem', 4096, 0644)];
    }

    private function compatibility(): string
    {
        $pin = $this->file($this->physical.'/share/nfqws2-asus/panel-backend.sha256', 65, 0644);
        if (preg_match('/\A[a-f0-9]{64}\n?\z/', $pin) !== 1) throw new RuntimeException('invalid_panel_compatibility');
        return rtrim($pin, "\n");
    }

    private function verifySelection(?string $id, array $trust): void
    {
        if ($id === null) {
            $this->file($this->physical.'/share/nfqws-asus-web/index.html', self::INDEX_LIMIT, 0644);
            return;
        }
        $manifest = $this->file($this->root.'/manifests/'.$id.'.json', self::MANIFEST_LIMIT, 0600);
        $signature = $this->file($this->root.'/manifests/'.$id.'.sig', self::SIGNATURE_LIMIT, 0600);
        if (!hash_equals($id, hash('sha256', $manifest))) throw new RuntimeException('invalid_panel_manifest');
        $files = AsusStaticPanel::manifestFiles($manifest, $trust['pin']);
        if ($files === null) throw new RuntimeException('invalid_panel_manifest');
        AsusStaticPanelAdmission::verify($manifest, $signature, $trust['key'], $trust['pin'], array_keys($files),
            fn(string $leaf) => $this->open($this->payloadPath($id, $leaf), $files[$leaf]->size, 0600));
    }

    private function payloadPath(string $id, string $leaf): string
    {return $leaf === 'index.html' ? $this->root.'/indexes/'.$id.'.html' : $this->root.'/assets/'.$leaf;}

    private function checkpoint(string $point): void
    {if ($this->fault !== null) ($this->fault)($point);}

    private function format(): void
    {
        foreach ([$this->root, $this->root.'/assets', $this->root.'/indexes', $this->root.'/manifests'] as $path) {
            if ($this->directory($path, false)) continue;
            if (!$this->reader->directory(dirname($path)) || !@mkdir($path, 0700) || !$this->directory($path)) {
                throw new RuntimeException('invalid_panel_storage');
            }
            $this->syncDirectory(dirname($path));
        }
    }

    private function directory(string $path, bool $required=true): bool
    {
        $info = $this->stat($path);
        if ($info === null && !$required) return false;
        if ($info === null || $info['uid'] !== $this->owner || ($info['mode'] & 0177777) !== 0040700
            || !$this->reader->directory($path)) throw new RuntimeException('invalid_panel_storage');
        return true;
    }

    private function inputDirectory(string $path): string
    {
        if (!str_starts_with($path, '/') || preg_match('/[\x00-\x1f\x7f]/', $path) ||
            array_intersect(['.', '..', ''], explode('/', substr($path, 1)))) throw new RuntimeException('invalid_panel_payload');
        if (str_starts_with($path, $this->optAlias.'/')) $path = $this->physical.substr($path, strlen($this->optAlias));
        AsusUpdateStore::noLinks($path);
        $info = $this->stat($path);
        if ($info === null || $info['uid'] !== $this->owner || ($info['mode'] & 0177777) !== 0040700) {
            throw new RuntimeException('invalid_panel_payload');
        }
        return $path;
    }

    private function payloadNames(string $path): array
    {
        $directory = @opendir($path);
        if ($directory === false) throw new RuntimeException('invalid_panel_payload');
        try {
            $names = [];
            while (($leaf = readdir($directory)) !== false) {
                if ($leaf === '.' || $leaf === '..') continue;
                if (($leaf !== 'index.html' && preg_match(self::ASSET, $leaf) !== 1) || count($names) === 128) {
                    throw new RuntimeException('invalid_panel_payload');
                }
                $names[] = $leaf;
            }
            return $names;
        } finally {closedir($directory);}
    }

    private function stat(string $path): ?array
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        return $info === false ? null : $info;
    }

    private function open(string $path, int $limit, int $mode, bool $missing=false)
    {
        if (str_starts_with($path, $this->physical.'/')) {
            if (!$this->reader->directory(dirname($path))) throw new RuntimeException('invalid_panel_storage');
        } else {
            $this->inputDirectory(dirname($path));
        }
        $before = $this->stat($path);
        if ($before === null && $missing) return null;
        if (!$before || $before['uid'] !== $this->owner || $before['nlink'] !== 1 ||
            ($before['mode'] & 0177777) !== (0100000 | $mode) || $before['size'] < 1 || $before['size'] > $limit) {
            throw new RuntimeException('invalid_panel_payload');
        }
        $file = @fopen($path, 'rbe');
        if (!$file) throw new RuntimeException('invalid_panel_payload');
        if (fstat($file) !== $before) {
            fclose($file);
            throw new RuntimeException('invalid_panel_payload');
        }
        return $file;
    }

    private function file(string $path, int $limit, int $mode, bool $missing=false): ?string
    {
        $file = $this->open($path, $limit, $mode, $missing);
        if ($file === null) return null;
        try {
            $before = fstat($file);
            $bytes = stream_get_contents($file, $limit+1);
            if (!is_string($bytes) || strlen($bytes) !== $before['size']) throw new RuntimeException('invalid_panel_payload');
            return $bytes;
        } finally {fclose($file);}
    }

    private function create(string $path, string $bytes): void
    {
        $this->write($path, static function ($file) use ($bytes): void {
            if (fwrite($file, $bytes) !== strlen($bytes)) throw new RuntimeException('panel_storage_unavailable');
        });
    }

    private function copyPayload(string $source, string $destination, int $size): void
    {
        $in = $this->open($source, $size, 0600);
        try {
            $this->write($destination, static function ($out) use ($in, $size): void {
                if (stream_copy_to_stream($in, $out, $size+1) !== $size) {
                    throw new RuntimeException('invalid_panel_payload');
                }
            });
        } finally {fclose($in);}
    }

    private function write(string $path, callable $fill): void
    {
        if (!function_exists('fsync')) throw new RuntimeException('panel_storage_unavailable');
        $mask = umask(0077);
        try {$file = @fopen($path, 'xb');} finally {umask($mask);}
        if (!$file) throw new RuntimeException('panel_storage_unavailable');
        try {
            $fill($file);
            if (!fflush($file) || !fsync($file)) throw new RuntimeException('panel_storage_unavailable');
        } finally {fclose($file);}
    }

    private function verifyExisting(string $path, int $size, string $sha, int $mode): void
    {
        $existing = $this->open($path, $size, $mode, true);
        if ($existing === null) return;
        try {
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $existing, $size+1) !== $size || !hash_equals($sha, hash_final($hash))) {
                throw new RuntimeException('panel_asset_collision');
            }
        } finally {fclose($existing);}
    }

    private function syncDirectory(string $path): void
    {
        if (!function_exists('fsync') || !$this->reader->directory($path)) throw new RuntimeException('panel_storage_unavailable');
        $before = $this->stat($path);
        $directory = @fopen($path, 'rbe');
        if (!$directory) throw new RuntimeException('panel_storage_unavailable');
        try {
            $opened = fstat($directory);
            if ($before === null || !$opened || $before['dev'] !== $opened['dev'] || $before['ino'] !== $opened['ino']
                || !fsync($directory)) throw new RuntimeException('panel_storage_unavailable');
        } finally {fclose($directory);}
    }

    private function cleanStages(): void
    {
        foreach (new DirectoryIterator($this->root) as $entry) {
            if (preg_match('/\A\.stage-[a-f0-9]{32}\z/', $entry->getFilename()) !== 1) continue;
            $this->removeStage($entry->getPathname());
        }
    }

    private function removeStage(string $stage): void
    {
        $info = $this->stat($stage);
        if ($info === null || $info['uid'] !== $this->owner || $info['mode'] !== 0040700 ||
            !$this->reader->directory($stage)) return;
        foreach (scandir($stage) ?: [] as $leaf) {
            if ($leaf === '.' || $leaf === '..') continue;
            $file = $stage.'/'.$leaf;
            $info = $this->stat($file);
            if ($info !== null && $info['uid'] === $this->owner && ($info['mode'] & 0177777) === 0100600 && $info['nlink'] === 1) @unlink($file);
        }
        @rmdir($stage);
    }
}

/** This file is installed under /opt/lib/nfqws-asus-web. */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? ($argv[0] ?? '')) === __FILE__) {
    if (!in_array(PHP_SAPI, ['cli', 'cgi-fcgi'], true) || isset($_SERVER['REQUEST_METHOD']) ||
        !preg_match('/^Uid:[\t ]+0[\t ]+0[\t ]+0[\t ]+0[\t ]*$/m', (string)@file_get_contents('/proc/self/status'))) exit(2);
    $args = $argv ?? [];
    array_shift($args);
    if (($args[0] ?? null) === '--') array_shift($args);
    $action = $args[0] ?? '';
    $generation = $args[1] ?? '';
    $valid = $action === 'status' && count($args) === 1 ||
        (($action === 'install' && count($args) === 3 || $action === 'rollback' && count($args) === 2) &&
            preg_match('/\A(?:0|[1-9][0-9]*)\z/', $generation) && (string)(int)$generation === $generation);
    if (!$valid) exit(2);
    try {
        $web = dirname(__DIR__, 2).'/share/nfqws-asus-web';
        require_once $web.'/update-store.php';
        require_once __DIR__.'/component-admission.php';
        if (NfqwsPlatform::current() !== 'asus-entware' || PHP_INT_SIZE !== 8 || php_uname('m') !== 'aarch64') throw new RuntimeException('unsupported_runtime');
        $worker = new AsusStaticPanelWorker(new AsusUpdateStore());
        $state = match ($action) {
            'status' => $worker->status(),
            'install' => $worker->install((int)$generation, $args[2]),
            'rollback' => $worker->rollback((int)$generation),
        };
        echo json_encode($state, JSON_THROW_ON_ERROR)."\n";
    } catch (Throwable $error) {
        $code = $error instanceof RuntimeException && preg_match('/\A[a-z_]{1,64}\z/', $error->getMessage())
            ? $error->getMessage() : 'panel_worker_failed';
        file_put_contents('php://stderr', $code."\n");
        exit(1);
    }
}
