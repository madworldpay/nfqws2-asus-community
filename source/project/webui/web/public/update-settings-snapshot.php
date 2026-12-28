<?php
require_once __DIR__.'/update-store.php';
require_once __DIR__.'/update-snapshot-limits.php';
require_once __DIR__.'/update-settings-index.php';
require_once __DIR__.'/resource-paths.php';

final class AsusUpdateSnapshot
{
    private const LEGACY_WRITE_BYTES = 524288;
    private const SPACE_RESERVE = 16777216;
    private const FILE_BYTES = 8388608;
    private const SMARTDNS_LAYOUT = 'etc/nfqws-asus-web/smartdns/layout.json';
    private const WEB_FILES = [
        'etc/nfqws-asus-web/auth.json',
        'etc/nfqws-asus-web/device-profiles-lab/active.json',
        'etc/nfqws-asus-web/device-profiles-lab/draft.json',
        'etc/nfqws-asus-web/device-profiles-lab/last-good.json',
        self::SMARTDNS_LAYOUT,
        'etc/nfqws-asus-web/support-relay.json',
        'etc/nfqws-asus-web/update-channel.json',
    ];

    private static function ownerAllowed(string $relative, array $stat, int $owner): bool
    {
        if ($stat['uid'] === $owner) return true;
        if ($stat['uid'] !== 65534 || ($stat['mode'] & 0170000) !== 0100000) return false;
        if (preg_match('~^etc/nfqws2/lists/[a-zA-Z0-9_.-]+$~D', $relative) === 1) return true;
        return ($stat['mode'] & 0022) === 0 && preg_match(
            '~^etc/nfqws2/(?:device-profiles/(?:stock|saved-[a-f0-9]{16})|strategy-picker/[a-f0-9]{32}/(?:stock|saved-[a-f0-9]{16}))/lists/(?!\.{1,2}$)[a-zA-Z0-9_.-]{1,128}$~D',
            $relative
        ) === 1;
    }

    private static function record(string $path, string $relative, array $stat, int $owner): array
    {
        if (!self::ownerAllowed($relative, $stat, $owner) || ($stat['mode'] & 0170000) !== 0100000
            || $stat['nlink'] !== 1 || ($stat['mode'] & 07000) !== 0
            || $stat['size'] < 0 || $stat['size'] > self::FILE_BYTES) {
            throw new RuntimeException('invalid_state');
        }
        $hash = @hash_file('sha256', $path);
        if ($hash === false) throw new RuntimeException('invalid_state');
        return ['mode' => $stat['mode'] & 0777, 'size' => $stat['size'],
            'sha256' => $hash, 'uid' => $stat['uid'], 'gid' => $stat['gid']];
    }

    /** Paths are sorted bytewise across directory and file boundaries. */
    private static function walk(string $opt, string $relative, int $owner, bool $optional = false): Generator
    {
        $path = $opt.'/'.$relative;
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false && $optional) return;
        if ($stat === false || !self::ownerAllowed($relative, $stat, $owner)) {
            throw new RuntimeException('invalid_state');
        }
        if (($stat['mode'] & 0170000) !== 0040000) {
            yield $relative => self::record($path, $relative, $stat, $owner);
            return;
        }
        $names = @scandir($path, SCANDIR_SORT_NONE);
        if ($names === false) throw new RuntimeException('invalid_state');
        $children = [];
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') continue;
            if (!preg_match('/^[a-zA-Z0-9_.-]{1,128}$/D', $name)) throw new RuntimeException('invalid_state');
            $child = $path.'/'.$name;
            clearstatcache(true, $child);
            $childStat = @lstat($child);
            if ($childStat === false) throw new RuntimeException('settings_changed');
            $suffix = ($childStat['mode'] & 0170000) === 0040000 ? '/' : '';
            $children[$name.$suffix] = $name;
        }
        unset($names);
        ksort($children, SORT_STRING);
        foreach ($children as $name) yield from self::walk($opt, $relative.'/'.$name, $owner);
    }

    private static function files(string $opt, int $owner): Generator
    {
        AsusUpdateStore::noLinks($opt);
        foreach (self::WEB_FILES as $name) {
            // Keep the manifest byte-sorted and leave transient job/lock files out.
            if ($name === self::SMARTDNS_LAYOUT) {
                $library = 'etc/nfqws-asus-web/device-profiles-lab/library';
                AsusUpdateStore::noLinks($opt.'/'.$library);
                if (file_exists($opt.'/'.$library)) {
                    if (!is_dir($opt.'/'.$library)) throw new RuntimeException('invalid_state');
                    $entries = @scandir($opt.'/'.$library, SCANDIR_SORT_NONE);
                    if ($entries === false) throw new RuntimeException('invalid_state');
                    sort($entries, SORT_STRING);
                    foreach ($entries as $entry) {
                        if (!preg_match('~^saved-[a-f0-9]{16}\.json$~D', $entry)) continue;
                        $item = $library.'/'.$entry;
                        AsusUpdateStore::noLinks($opt.'/'.$item);
                        $meta = lstat($opt.'/'.$item);
                        if (!$meta) throw new RuntimeException('settings_changed');
                        yield $item => self::record($opt.'/'.$item, $item, $meta, $owner);
                    }
                }
            }
            $path = $opt.'/'.$name;
            AsusUpdateStore::noLinks($path);
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat !== false) yield $name => self::record($path, $name, $stat, $owner);
        }
        yield from self::walk($opt, 'etc/nfqws2', $owner, true);
    }

    private static function packageResources(string $opt, int $owner): array
    {
        $path = $opt.'/share/nfqws2-asus/report-baseline.json';
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) return [];
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['uid'] !== $owner || $stat['nlink'] !== 1
            || ($stat['mode'] & 0022) !== 0 || $stat['size'] > 131072) {
            throw new RuntimeException('invalid_state');
        }
        try {
            $baseline = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            throw new RuntimeException('invalid_state', 0, $error);
        }
        if (($baseline['schema_version'] ?? null) !== 1 || !is_array($baseline['resources'] ?? null)
            || count($baseline['resources']) > 512) {
            throw new RuntimeException('invalid_state');
        }
        $resources = [];
        foreach ($baseline['resources'] as $name => $pin) {
            if (NfqwsResourcePaths::isPackageListPin($name, $pin)) continue;
            if (!preg_match('~^(lua|blob)/[a-zA-Z0-9_.-]+$~D', (string)$name) || !is_array($pin)
                || !is_int($pin['bytes'] ?? null) || $pin['bytes'] < 0
                || !preg_match('/^[a-f0-9]{64}$/D', $pin['sha256'] ?? '')) {
                throw new RuntimeException('invalid_state');
            }
            $lua = str_starts_with($name, 'lua/');
            $relative = 'etc/nfqws2/'.($lua ? $name : 'blobs/'.substr($name, 5));
            foreach ($lua ? [$relative, $relative.'-opkg'] : [$relative] as $file) {
                $candidate = $opt.'/'.$file;
                AsusUpdateStore::noLinks($candidate);
                clearstatcache(true, $candidate);
                $entry = @lstat($candidate);
                if ($entry === false && $file === $relative) throw new RuntimeException('settings_changed');
                if ($entry === false) continue;
                $metadata = self::record($candidate, $file, $entry, $owner);
                if ($metadata['size'] === $pin['bytes'] && hash_equals($pin['sha256'], $metadata['sha256'])
                    && ($file === $relative || $metadata['mode'] === 0644)) {
                    $resources[$file] = $pin;
                }
            }
        }
        ksort($resources, SORT_STRING);
        return $resources;
    }

    private static function addBytes(int $total, int $bytes): int
    {
        if ($bytes < 0 || $total > PHP_INT_MAX - $bytes) throw new RuntimeException('insufficient_space');
        return $total + $bytes;
    }

    private static function measure(string $opt, int $owner): array
    {
        self::packageResources($opt, $owner);
        $total = $disk = 0;
        foreach (self::files($opt, $owner) as $relative => $file) {
            $total = self::addBytes($total, $file['size']);
            // Budget a data block, directory entry and index overhead per file.
            $disk = self::addBytes($disk, $file['size'] + 8192 + strlen($relative));
        }
        return [$total, $disk];
    }

    private static function measured(string $opt, int $owner): array
    {
        require_once __DIR__.'/ip-health-store.php';
        return (new NfqwsIpHealthStore($opt.'/etc/nfqws2/ip-health'))
            ->withStableState(fn() => self::measure($opt, $owner));
    }

    public static function estimate(string $opt, int $owner = 0): int
    {
        return self::measured($opt, $owner)[0];
    }

    public static function requiredSpace(string $opt, int $owner = 0): int
    {
        return self::measured($opt, $owner)[1];
    }

    /** Bind settings before Stop without buffering owner history in memory. */
    public static function stable(string $opt, int $owner = 0): array
    {
        require_once __DIR__.'/ip-health-store.php';
        return (new NfqwsIpHealthStore($opt.'/etc/nfqws2/ip-health'))->withStableState(
            static function (array $health) use ($opt, $owner) {
                $hash = hash_init('sha256');
                foreach (self::files($opt, $owner) as $name => $file) {
                    if (in_array($name, ['etc/nfqws2/lists/auto.list', 'etc/nfqws2/ip-health/bans.json',
                        'etc/nfqws2/ip-health/state.lock'], true)) continue;
                    hash_update($hash, json_encode([$name, $file], JSON_THROW_ON_ERROR)."\n");
                }
                return ['sha256' => hash_final($hash), 'package_resources' => self::packageResources($opt, $owner),
                    'ip_health_enabled' => $health['enabled']];
            }
        );
    }

    private static function legacyManifest(string $opt, int $owner, array $resources): ?array
    {
        $files = [];
        $bytes = strlen(json_encode($resources, JSON_THROW_ON_ERROR));
        $total = 0;
        foreach (self::files($opt, $owner) as $name => $file) {
            $bytes += strlen(json_encode([$name => $file], JSON_THROW_ON_ERROR));
            if ($bytes > self::LEGACY_WRITE_BYTES) return null;
            $files[$name] = $file;
            $total = self::addBytes($total, $file['size']);
        }
        return ['files' => $files, 'total' => $total, 'package_resources' => $resources];
    }

    private static function assertSpace(string $directory, int $bytes): void
    {
        $free = @disk_free_space($directory);
        if ($free === false || $free < self::addBytes($bytes, self::SPACE_RESERVE)) {
            throw new RuntimeException('insufficient_space');
        }
    }

    private static function copy(string $opt, string $destination, string $name, array $file): void
    {
        $source = $opt.'/'.$name;
        $target = $destination.'/'.$name;
        AsusUpdateStore::noLinks($source);
        AsusUpdateStore::noLinks($target);
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0700, true)) throw new RuntimeException('insufficient_space');
        $in = @fopen($source, 'rb');
        if (!$in) throw new RuntimeException('settings_changed');
        try {
            $stat = fstat($in);
            if (!$stat || ($stat['mode'] & 0177777) !== (0100000 | $file['mode']) || $stat['nlink'] !== 1
                || $stat['uid'] !== $file['uid'] || $stat['gid'] !== $file['gid'] || $stat['size'] !== $file['size']) {
                throw new RuntimeException('settings_changed');
            }
            $out = @fopen($target, 'xb');
            if (!$out) throw new RuntimeException('insufficient_space');
            try {
                $copied = @stream_copy_to_stream($in, $out, $file['size'] + 1);
                if ($copied !== $file['size'] || !@fflush($out)) {
                    clearstatcache(true, $source);
                    if (@filesize($source) !== $file['size']) throw new RuntimeException('settings_changed');
                    throw new RuntimeException('insufficient_space');
                }
                if (!@chmod($target, $file['mode'])) throw new RuntimeException('invalid_state');
            } finally {
                fclose($out);
            }
        } finally {
            fclose($in);
        }
    }

    private static function writeLegacy(string $destination, array $manifest): void
    {
        $raw = json_encode($manifest, JSON_THROW_ON_ERROR);
        $out = @fopen($destination.'/staging.json', 'xb');
        if (!$out) throw new RuntimeException('insufficient_space');
        try {
            if (@fwrite($out, $raw) !== strlen($raw) || !@fflush($out) || !@fsync($out)) {
                throw new RuntimeException('insufficient_space');
            }
        } finally {
            fclose($out);
        }
    }

    public static function capture(string $opt, string $destination, int $owner = 0): array
    {
        AsusUpdateStore::noLinks($destination);
        if (file_exists($destination)) throw new RuntimeException('invalid_state');
        [, $required] = self::measure($opt, $owner);
        self::assertSpace(dirname($destination), $required);
        $resources = self::packageResources($opt, $owner);
        $legacy = self::legacyManifest($opt, $owner, $resources);
        $mask = umask(0077);
        try {
            if (!@mkdir($destination, 0700)) throw new RuntimeException('insufficient_space');
            if ($legacy === null) {
                $header = AsusUpdateSettingsIndex::write($destination, self::files($opt, $owner), $resources, $owner);
                $saved = AsusUpdateSettingsIndex::files($destination, $header, $owner);
            } else {
                self::writeLegacy($destination, $legacy);
                $saved = $legacy['files'];
            }
            $required = 0;
            foreach ($saved as $name => $file) {
                $required = self::addBytes($required, $file['size'] + 8192 + strlen($name));
            }
            self::assertSpace($destination, $required);
            $saved = $legacy['files'] ?? AsusUpdateSettingsIndex::files($destination, $header, $owner);
            foreach ($saved as $name => $file) self::copy($opt, $destination, $name, $file);
            $saved = $legacy['files'] ?? AsusUpdateSettingsIndex::files($destination, $header, $owner);
            self::compare($opt, self::checkedCopies($destination, $saved, $owner), $resources, $owner, false);
            if ($legacy === null) {
                AsusUpdateSettingsIndex::commit($destination, $owner);
                return $header;
            }
            if (!rename($destination.'/staging.json', $destination.'/snapshot.json')) {
                throw new RuntimeException('invalid_state');
            }
            return $legacy;
        } finally {
            umask($mask);
        }
    }

    public static function indexPath(string $destination): string
    {
        $legacy = $destination.'/snapshot.json';
        $streamed = $destination.'/'.AsusUpdateSettingsIndex::HEADER;
        clearstatcache(true, $streamed);
        if (!file_exists($streamed) && !is_link($streamed)) return $legacy;
        clearstatcache(true, $legacy);
        if (file_exists($legacy) || is_link($legacy)) throw new RuntimeException('invalid_state');
        return $streamed;
    }

    private static function header(string $destination, int $owner): array
    {
        $path = self::indexPath($destination);
        if (basename($path) === AsusUpdateSettingsIndex::HEADER) {
            return AsusUpdateSettingsIndex::read($destination, $owner);
        }
        $stat = AsusUpdateSettingsIndex::protectedFile($path, $owner);
        if ($stat['size'] > NfqwsUpdateSnapshotLimits::JSON) throw new RuntimeException('invalid_state');
        try {
            $header = json_decode(file_get_contents($path, false, null, 0, NfqwsUpdateSnapshotLimits::JSON + 1),
                true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            throw new RuntimeException('invalid_state', 0, $error);
        }
        if (!is_array($header) || !is_array($header['files'] ?? null) || !is_array($header['package_resources'] ?? null)) {
            throw new RuntimeException('invalid_state');
        }
        ksort($header['files'], SORT_STRING);
        return $header;
    }

    private static function checkedCopies(string $destination, iterable $files, int $owner): Generator
    {
        foreach ($files as $name => $file) {
            if (!is_array($file) || !AsusUpdateSettingsIndex::validFile($name, $file, $owner)) {
                throw new RuntimeException('invalid_state');
            }
            $path = $destination.'/'.$name;
            AsusUpdateStore::noLinks($path);
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if (!$stat || ($stat['mode'] & 0177777) !== (0100000 | $file['mode']) || $stat['uid'] !== $owner
                || $stat['nlink'] !== 1 || $stat['size'] !== $file['size']
                || @hash_file('sha256', $path) !== $file['sha256']) {
                throw new RuntimeException('invalid_state');
            }
            yield $name => $file;
        }
    }

    private static function indexedFiles(string $destination, array $header, int $owner): iterable
    {
        return $header['files'] ?? AsusUpdateSettingsIndex::files($destination, $header, $owner);
    }

    public static function backupFiles(string $destination, int $owner): Generator
    {
        $header = self::header($destination, $owner);
        yield from self::checkedCopies($destination, self::indexedFiles($destination, $header, $owner), $owner);
    }

    public static function backupPackageResources(string $destination, int $owner): array
    {
        return self::header($destination, $owner)['package_resources'];
    }

    /** Keep only the exact post-upgrade owner inventory, without copying private files. */
    public static function writeCurrentIndex(string $opt,string $directory,int $owner):void
    {
        AsusUpdateSettingsIndex::write($directory,self::files($opt,$owner),self::packageResources($opt,$owner),$owner);
        AsusUpdateSettingsIndex::commit($directory,$owner);
        self::verifyIndex($opt,$directory,$owner);
    }

    private static function template(string $name): bool
    {
        return preg_match('~^etc/nfqws2/(?:nfqws2\.conf|lists/[a-zA-Z0-9_.-]+)\.notactive$~D', $name) === 1;
    }

    private static function sameStockMode(string $name, array $saved, array $current, array $manualPayload): bool
    {
        if ($current['mode'] === $saved['mode']) return true;
        // The sealed manual archive restores stock Lua with exact root-only permissions.
        return isset($manualPayload[$name]) && $saved['mode'] === 0644 && $current['mode'] === 0600
            && preg_match('~^etc/nfqws2/lua/[a-zA-Z0-9_.-]{1,124}\.lua$~D', $name) === 1
            && $manualPayload[$name] === array_intersect_key($current, ['mode'=>true, 'size'=>true, 'sha256'=>true]);
    }

    /** Merge two sorted streams without loading either file tree into RAM. */
    private static function compare(
        string $opt, iterable $saved, array $savedResources, int $owner, bool $allowDefaults, array $manualPayload = [],
        ?array $currentLayout = null, bool $keepOwnerLists = false
    ): array {
        $resources = self::packageResources($opt, $owner);
        if (!$allowDefaults && $resources !== $savedResources) throw new RuntimeException('settings_changed');
        $current = self::files($opt, $owner);
        $edits = ['layout'=>false, 'lists'=>false];
        $editable = static function (string $name, ?array $file) use ($currentLayout, $keepOwnerLists, &$edits): bool {
            if ($currentLayout !== null && $name === self::SMARTDNS_LAYOUT && $file === $currentLayout) {
                $edits['layout'] = true;
                return true;
            }
            // Only present, flat owner lists. The inventory already checked their file type, owner, size and digest.
            if ($keepOwnerLists && $file !== null && ($file['mode'] & 0111) === 0
                && preg_match('~^etc/nfqws2/lists/[a-zA-Z0-9][a-zA-Z0-9_.-]{0,122}\.list$~D', $name)) {
                $edits['lists'] = true;
                return true;
            }
            return false;
        };
        $newAllowed = static fn(string $name, array $file): bool => $editable($name, $file)
            || ($allowDefaults && (isset($resources[$name]) || self::template($name)));
        foreach ($saved as $name => $metadata) {
            while ($current->valid() && strcmp($current->key(), $name) < 0) {
                if (!$newAllowed($current->key(), $current->current())) throw new RuntimeException('settings_changed');
                $current->next();
            }
            $now = null;
            if ($current->valid() && $current->key() === $name) {
                $now = $current->current();
                $current->next();
            }
            if ($metadata === $now || $editable($name, $now) || ($allowDefaults && self::template($name))) continue;
            if ($allowDefaults && isset($savedResources[$name])
                && ($now === null || (isset($resources[$name]) && $now['uid'] === $metadata['uid']
                    && $now['gid'] === $metadata['gid'] && self::sameStockMode($name, $metadata, $now, $manualPayload)))) continue;
            throw new RuntimeException('settings_changed');
        }
        while ($current->valid()) {
            if (!$newAllowed($current->key(), $current->current())) throw new RuntimeException('settings_changed');
            $current->next();
        }
        return $edits;
    }

    public static function verify(string $opt, string $destination, int $owner = 0, bool $allowPackageDefaults = false): bool
    {
        return self::verifyFiles($opt, $destination, $owner, $allowPackageDefaults, []);
    }

    /** Caller has already verified the physical payload against the sealed predecessor archive. */
    public static function verifyManualRestore(string $opt, string $destination, int $owner, array $manualPayload): bool
    {
        return self::verifyFiles($opt, $destination, $owner, true, $manualPayload);
    }

    private static function verifyFiles(string $opt, string $destination, int $owner, bool $allowPackageDefaults, array $manualPayload): bool
    {
        $header = self::header($destination, $owner);
        $files = self::checkedCopies($destination, self::indexedFiles($destination, $header, $owner), $owner);
        self::compare($opt, $files, $header['package_resources'], $owner, $allowPackageDefaults, $manualPayload);
        return true;
    }

    /**
     * Compare the historic inventory. A signed restore may request checked current editor and list data.
     * Ordinary checkpoint writes and every fresh settings verification use the strict path.
     */
    public static function verifyIndex(string $opt, string $directory, int $owner, ?array $currentLayout = null,
        bool $keepOwnerLists = false): array
    {
        $header = AsusUpdateSettingsIndex::read($directory, $owner);
        return self::compare($opt, AsusUpdateSettingsIndex::files($directory, $header, $owner),
            $header['package_resources'], $owner, false, currentLayout:$currentLayout, keepOwnerLists:$keepOwnerLists);
    }
}
