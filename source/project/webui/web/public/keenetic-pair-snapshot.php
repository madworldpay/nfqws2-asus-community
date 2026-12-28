<?php
declare(strict_types=1);
require_once __DIR__.'/keenetic-pair-package.php';
require_once __DIR__.'/keenetic-pair-fs.php';

/** Preserve the manual worker's complete settings tree, including link targets. */
final class NfqwsKeeneticPairSnapshot
{
    private static function collect(string $root): array
    {
        AsusUpdateStore::noLinks($root);$entries = [];$bytes = 0;
        $walk = function(string $relative) use (&$walk, &$entries, &$bytes, $root): void {
            $path = $root.($relative === '' ? '' : '/'.$relative);clearstatcache(true, $path);$s = @lstat($path);
            if (!$s || count($entries) >= 8192 || ($s['mode'] & 07000) !== 0) throw new RuntimeException('invalid_state');
            $meta = ['mode' => $s['mode'] & 0777, 'uid' => $s['uid'], 'gid' => $s['gid']];
            $type = $s['mode'] & 0170000;
            if ($type === 0040000) {
                $entries[$relative] = $meta + ['type' => 'directory'];$names = scandir($path);
                if ($names === false) throw new RuntimeException('invalid_state');
                foreach ($names as $name) {
                    if ($name === '.' || $name === '..') continue;
                    if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $name)) throw new RuntimeException('invalid_state');
                    $walk($relative === '' ? $name : $relative.'/'.$name);
                }
            } elseif ($type === 0120000 && $relative !== '') {
                $target = readlink($path);if (!is_string($target) || strlen($target) > 4096) throw new RuntimeException('invalid_state');
                $entries[$relative] = $meta + ['type' => 'link', 'target' => $target];
            } elseif ($type === 0100000 && $s['nlink'] === 1 && $s['size'] <= 16777216) {
                $bytes += $s['size'];if ($bytes > 67108864) throw new RuntimeException('insufficient_space');
                $entries[$relative] = $meta + ['type' => 'file', 'size' => $s['size'], 'sha256' => hash_file('sha256', $path)];
            } else throw new RuntimeException('invalid_state');
        };
        $walk('');ksort($entries);return ['entries' => $entries, 'bytes' => $bytes];
    }

    // The pair only owns core settings under etc/nfqws2. Keep the durable
    // panel files separately, without publishing or moving the web/auth tree.
    private const PROFILES = 'etc/nfqws-asus-web/device-profiles-lab';
    private const STATE = ['active.json', 'draft.json', 'last-good.json'];

    private static function profileDirectory(string $path): bool
    {
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat) return false;
        if (($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0) {
            throw new RuntimeException('invalid_state');
        }
        return true;
    }

    private static function profiles(): array
    {
        $root = AsusUpdateStore::installed(self::PROFILES);
        $files = [];
        if (!self::profileDirectory($root)) return [];
        self::profileDirectory(dirname($root));
        $names = self::STATE;
        if (self::profileDirectory($root.'/library')) {
            $entries = scandir($root.'/library');
            if (!$entries || count($entries) > 512) throw new RuntimeException('invalid_state');
            foreach ($entries as $leaf) {
                if (preg_match('/^saved-[a-f0-9]{16}\.json$/D', $leaf)) $names[] = 'library/'.$leaf;
            }
        }
        $bytes = 0;
        foreach ($names as $name) {
            $path = $root.'/'.$name;
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if (!$stat) {
                if (str_starts_with($name, 'library/')) throw new RuntimeException('settings_changed');
                continue;
            }
            if (($stat['mode'] & 0170000) !== 0100000 || $stat['uid'] !== 0
                || $stat['nlink'] !== 1 || ($stat['mode'] & 07022) !== 0
                || $stat['size'] > 1048576) throw new RuntimeException('invalid_state');
            $bytes += $stat['size'];
            if ($bytes > 16777216) throw new RuntimeException('insufficient_space');
            $digest = hash_file('sha256', $path);
            if (!is_string($digest)) throw new RuntimeException('settings_changed');
            $files[$name] = ['mode' => $stat['mode'] & 0777, 'gid' => $stat['gid'],
                'size' => $stat['size'], 'sha256' => $digest];
        }
        ksort($files);
        return $files;
    }

    private static function restoreProfiles(AsusUpdateStore $store, array $reference, array $saved): void
    {
        // Old receipts attest only to the core directory. Never infer that
        // a missing section means the library should be emptied.
        if (!array_key_exists('profiles', $saved)) return;
        $expected = $saved['profiles'];
        $current = self::profiles();
        if ($current === $expected) return;
        // A newly created document may be a concurrent edit. Never delete it.
        if (array_diff_key($current, $expected)) throw new RuntimeException('recovery_required');
        $root = AsusUpdateStore::installed(self::PROFILES);
        if (!self::profileDirectory(dirname($root))) throw new RuntimeException('recovery_required');
        foreach ($expected as $name => $meta) {
            if (($current[$name] ?? null) === $meta) continue;
            if (!in_array($name, self::STATE, true) && !preg_match('~^library/saved-[a-f0-9]{16}\.json$~D', $name)) {
                throw new RuntimeException('recovery_required');
            }
            $file = $root.'/'.$name;
            $dirs = str_contains($name, '/') ? [$root, dirname($file)] : [$root];
            foreach ($dirs as $dir) {
                if (!self::profileDirectory($dir) && (!mkdir($dir, 0700) || !self::profileDirectory($dir))) {
                    throw new RuntimeException('recovery_required');
                }
            }
            $source = $store->path($reference['directory'].'/profiles/'.$name);
            $tmp = dirname($file).'/.restore-'.bin2hex(random_bytes(12));
            $out = fopen($tmp, 'xb');
            if (!$out) throw new RuntimeException('recovery_required');
            try {
                $raw = file_get_contents($source, false, null, 0, $meta['size'] + 1);
                if (!is_string($raw) || strlen($raw) !== $meta['size'] || !chmod($tmp, 0600) || !chgrp($tmp, $meta['gid'])
                    || fwrite($out, $raw) !== $meta['size']
                    || !fflush($out) || !fsync($out) || hash_file('sha256', $tmp) !== $meta['sha256']
                    || !chmod($tmp, $meta['mode'])) throw new RuntimeException('recovery_required');
                fclose($out);
                // Recheck this entry immediately before the atomic replacement.
                AsusUpdateStore::noLinks($file);
                clearstatcache(true, $file);
                $was = $current[$name] ?? null;
                $now = @lstat($file);
                if (($was === null && $now) || ($was && (!$now || ($now['mode'] & 0170000) !== 0100000
                    || $now['nlink'] !== 1 || $now['uid'] !== 0 || $now['gid'] !== $was['gid']
                    || ($now['mode'] & 07777) !== $was['mode'] || $now['size'] !== $was['size']
                    || hash_file('sha256', $file) !== $was['sha256']))) throw new RuntimeException('recovery_required');
                if (!rename($tmp, $file)) throw new RuntimeException('recovery_required');
                NfqwsKeeneticPairFs::sync(dirname($file));
            } finally {
                if (is_resource($out)) fclose($out);
                if (file_exists($tmp)) @unlink($tmp);
            }
        }
        if (self::profiles() !== $expected) throw new RuntimeException('recovery_required');
    }

    private static function copyToBackup(string $source, string $directory, string $relative, array $meta): array
    {
        $destination = $directory.'/'.$relative;
        if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0700, true)) throw new RuntimeException('insufficient_space');
        AsusUpdateStore::noLinks($source);
        $in = fopen($source, 'rb');
        $out = fopen($destination, 'xb');
        try {
            if (!$in || !$out || !chmod($destination, 0600)
                || stream_copy_to_stream($in, $out, $meta['size'] + 1) !== $meta['size']
                || !fflush($out) || !fsync($out) || hash_file('sha256', $destination) !== $meta['sha256']) {
                throw new RuntimeException('settings_changed');
            }
        } finally {
            if (is_resource($in)) fclose($in);
            if (is_resource($out)) fclose($out);
        }
        return ['mode' => 0600, 'size' => $meta['size'], 'sha256' => $meta['sha256']];
    }

    public static function capture(AsusUpdateStore $store, string $id, int $packageReserve = 0): array
    {
        $root = AsusUpdateStore::installed('etc/nfqws2');$saved = self::collect($root);
        $base = 'operations/'.$id.'/backup';$directory = $store->directory($base);
        $profiles = self::profiles();
        $profileBytes = array_sum(array_column($profiles, 'size'));
        if (disk_free_space($directory) < 2 * ($saved['bytes'] + $profileBytes) + $packageReserve + 16777216) throw new RuntimeException('insufficient_space');
        $files = [];
        foreach ($saved['entries'] as $name => $meta) {
            if ($meta['type'] !== 'file') continue;
            $relative = 'settings/'.$name;
            $files[$relative] = self::copyToBackup($root.'/'.$name, $directory, $relative, $meta);
        }
        foreach ($profiles as $name => $meta) {
            $relative = 'profiles/'.$name;
            $files[$relative] = self::copyToBackup(AsusUpdateStore::installed(self::PROFILES).'/'.$name, $directory, $relative, $meta);
        }
        if (self::profiles() !== $profiles || self::collect($root) !== $saved) throw new RuntimeException('settings_changed');
        $value = ['schema' => 1, 'profiles' => $profiles, 'entries' => $saved['entries'], 'bytes' => $saved['bytes'], 'files' => $files];
        $store->writeFile($base.'/snapshot.json', json_encode($value, JSON_THROW_ON_ERROR));
        return ['directory' => $base, 'sha256' => hash_file('sha256', $directory.'/snapshot.json')];
    }

    private static function load(AsusUpdateStore $store, array $reference): array
    {
        $raw = $store->readFile($reference['directory'].'/snapshot.json');
        if ($raw === null || hash('sha256', $raw) !== $reference['sha256']) throw new RuntimeException('recovery_required');
        $saved = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        foreach ($saved['files'] as $name => $meta) {
            $path = $store->path($reference['directory'].'/'.$name);$s = @lstat($path);
            if (!$s || ($s['mode'] & 0177777) !== 0100600 || $s['uid'] !== 0 || $s['nlink'] !== 1
                || $s['size'] !== $meta['size'] || hash_file('sha256', $path) !== $meta['sha256']) throw new RuntimeException('recovery_required');
        }
        return $saved;
    }

    public static function verifyBackup(AsusUpdateStore $store, array $reference): void
    {
        self::load($store, $reference);
    }

    public static function verify(AsusUpdateStore $store, array $reference, bool $new = false): void
    {
        $saved = self::load($store, $reference);$current = self::collect(AsusUpdateStore::installed('etc/nfqws2'));
        if (isset($saved['profiles']) && self::profiles() !== $saved['profiles']) throw new RuntimeException('settings_changed');
        if (!$new && $saved['entries'] !== $current['entries']) throw new RuntimeException('settings_changed');
        foreach ($saved['entries'] as $name => $meta) {
            if ($new && NfqwsKeeneticPairPackage::factory('etc/nfqws2/'.$name)) continue;
            if (($current['entries'][$name] ?? null) !== $meta) throw new RuntimeException('settings_changed');
        }
    }

    /** Preserve signed old defaults that opkg replaced, including pre-existing -opkg sidecars. */
    public static function preserveFactoryLists(AsusUpdateStore $store, string $id, array $reference, array $oldFiles, array $newFiles, bool $sidecarsOnly = false): void
    {
        $saved = self::load($store, $reference);$preserved = [];
        $targets = [];
        foreach (['user.list', 'auto.list', 'exclude.list', 'ipset.list', 'ipset_exclude.list'] as $leaf) {
            $targets['lists/'.$leaf] = 'lists/'.$leaf;
            $targets['lists/'.$leaf.'-opkg'] = 'lists/'.$leaf;
        }
        $targets['nfqws2.conf'] = 'nfqws2.conf';
        $targets['nfqws2.conf-opkg'] = 'nfqws2.conf';
        foreach ($targets as $relative => $factory) {
            if ($sidecarsOnly && !str_ends_with($relative, '-opkg')) continue;
            $name = 'etc/nfqws2/'.$relative;$signed = 'etc/nfqws2/'.$factory;
            $old = $oldFiles[$signed] ?? null;$new = $newFiles[$signed] ?? null;$baseline = $saved['entries'][$relative] ?? null;
            if ($old === null || $new === null || ($baseline['type'] ?? null) !== 'file') continue;
            // opkg can overwrite its previous sidecar with the incoming default,
            // regardless of the previous sidecar's provenance. Active settings
            // still require an exact match to the signed predecessor's default.
            if (!str_ends_with($relative, '-opkg') && ($old['sha256'] === $new['sha256']
                || $baseline['sha256'] !== $old['sha256'] || $baseline['size'] !== $old['size'])) continue;
            try {NfqwsKeeneticPairPackage::verifyFile($name, $new);} catch (RuntimeException $error) {continue;}
            $path = AsusUpdateStore::installed($name);$stat = lstat($path);
            if ($baseline['sha256'] === $new['sha256'] && $baseline['size'] === $new['size']
                && $baseline['mode'] === $new['mode'] && $baseline['uid'] === ($stat['uid'] ?? null)
                && $baseline['gid'] === ($stat['gid'] ?? null)) continue;
            $temporary = dirname($path).'/.pair-preserve-'.$id.'-'.basename($relative);
            $source = $store->path($reference['directory'].'/settings/'.$relative);
            $in = fopen($source, 'rb');$out = @fopen($temporary, 'xb');
            if (!$in || !$out) {if (is_resource($in)) fclose($in);throw new RuntimeException('settings_changed');}
            try {
                if (stream_copy_to_stream($in, $out, $baseline['size'] + 1) !== $baseline['size']
                    || !chmod($temporary, $baseline['mode']) || !chown($temporary, $baseline['uid']) || !chgrp($temporary, $baseline['gid'])
                    || !fflush($out) || !fsync($out) || hash_file('sha256', $temporary) !== $baseline['sha256']) throw new RuntimeException('settings_changed');
            } finally {fclose($in);fclose($out);}
            NfqwsKeeneticPairPackage::verifyFile($name, $new);
            if (!rename($temporary, $path)) throw new RuntimeException('settings_changed');
            NfqwsKeeneticPairFs::sync(dirname($path));
            $preserved[$relative] = ['before_sha256' => $baseline['sha256'], 'packaged_sha256' => $new['sha256']];
        }
        if ($preserved !== []) $store->writeFile('operations/'.$id.'/preserved-factory-lists.json',
            json_encode(['backup' => $reference, 'files' => $preserved], JSON_THROW_ON_ERROR));
    }

    public static function checkNewCollisions(AsusUpdateStore $store, array $reference, array $oldFiles, array $newFiles): void
    {
        $saved = self::load($store, $reference);
        foreach (array_diff_key($newFiles, $oldFiles) as $name => $meta) {
            if (!str_starts_with($name, 'etc/nfqws2/')) continue;
            $relative = substr($name, strlen('etc/nfqws2/'));
            if (isset($saved['entries'][$relative])) NfqwsKeeneticPairPackage::verifyFile($name, $meta);
        }
    }

    /** New signed files have no owner baseline to justify skipping their payload proof. */
    public static function verifyIntroduced(AsusUpdateStore $store, array $reference, array $files): void
    {
        $saved = self::load($store, $reference);
        foreach ($files as $name => $meta) {
            if (!str_starts_with($name, 'etc/nfqws2/')) continue;
            $relative = substr($name, strlen('etc/nfqws2/'));
            if (isset($saved['entries'][$relative])) continue;
            NfqwsKeeneticPairPackage::verifyFile($name, $meta);
        }
    }

    public static function restore(AsusUpdateStore $store, string $id, array $reference): void
    {
        $saved = self::load($store, $reference);$root = AsusUpdateStore::installed('etc/nfqws2');
        AsusUpdateStore::noLinks($root);$quarantine = dirname($root).'/nfqws2.pair-recovery-'.$id;
        $staging = dirname($root).'/nfqws2.pair-restoring-'.$id;
        if (file_exists($quarantine) || is_link($quarantine) || file_exists($staging) || is_link($staging)
            || disk_free_space(dirname($root)) < $saved['bytes'] + 16777216 || !mkdir($staging, 0700)) {
            throw new RuntimeException('recovery_required');
        }
        $store->writeFile('operations/'.$id.'/rollback-quarantine.json', json_encode(['path' => $quarantine, 'staging' => $staging], JSON_THROW_ON_ERROR));
        NfqwsKeeneticPairFs::sync($store->path('operations/'.$id.'/rollback-quarantine.json'));
        NfqwsKeeneticPairFs::sync($store->path('operations/'.$id));
        // Construct and verify the whole replacement before moving the live tree.
        foreach ($saved['entries'] as $name => $meta) {
            $target = $staging.($name === '' ? '' : '/'.$name);
            if ($meta['type'] === 'directory') {
                if ($name !== '' && !mkdir($target, 0700)) throw new RuntimeException('recovery_required');
            } elseif ($meta['type'] === 'link') {
                if (!symlink($meta['target'], $target) || !lchown($target, $meta['uid']) || !lchgrp($target, $meta['gid'])) {
                    throw new RuntimeException('recovery_required');
                }
                continue;
            } else {
                $source = $store->path($reference['directory'].'/settings/'.$name);
                if (!copy($source, $target) || hash_file('sha256', $target) !== $meta['sha256']) throw new RuntimeException('recovery_required');
            }
            if (!chmod($target, $meta['mode']) || !chown($target, $meta['uid']) || !chgrp($target, $meta['gid'])) {
                throw new RuntimeException('recovery_required');
            }
        }
        NfqwsKeeneticPairFs::tree($staging);
        if (self::collect($staging)['entries'] !== $saved['entries'] || !rename($root, $quarantine)) throw new RuntimeException('recovery_required');
        if (!rename($staging, $root)) {
            rename($quarantine, $root);throw new RuntimeException('recovery_required');
        }
        NfqwsKeeneticPairFs::sync(dirname($root));
        try {
            self::restoreProfiles($store, $reference, $saved);
            self::verify($store, $reference);
        }
        catch (Throwable $failure) {
            // Preserve both trees while returning the previously intact live tree when possible.
            if (rename($root, $staging)) rename($quarantine, $root);
            throw $failure;
        }
    }
}
