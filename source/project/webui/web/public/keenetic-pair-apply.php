<?php
declare(strict_types=1);
require_once __DIR__.'/keenetic-pair-snapshot.php';
require_once __DIR__.'/entware-package.php';

/** Local, signed two-package transaction. Interpreter and dependencies stay outside the pair. */
final class NfqwsKeeneticPairApply
{
    private const MAP = ['package' => 'package.ipk', 'core_package' => 'core-package.ipk',
        'rollback_core' => 'rollback/core.ipk', 'rollback_panel' => 'rollback/panel.ipk'];

    /** Executable profiles cannot inherit the optional Entware /opt/var owner. */
    private static function runtimeStore(bool $create = true): ?AsusUpdateStore
    {
        $root = AsusUpdateStore::installed('lib/nfqws2-asus/keenetic-pair-runtimes');
        AsusUpdateStore::noLinks($root);
        for ($path = dirname($root); $path !== '/'; $path = dirname($path)) {
            $s = @lstat($path);
            if (!$s || ($s['mode'] & 0170000) !== 0040000 || $s['uid'] !== 0
                || (($s['mode'] & 0022) !== 0 && ($s['mode'] & 01000) === 0)) throw new RuntimeException('unsupported_runtime');
        }
        if (!$create && @lstat($root) === false) return null;
        return new AsusUpdateStore($root);
    }

    /** Exact per-operation retention; unresolved journal checkpoints are kept by the caller. */
    public static function pruneRuntime(AsusUpdateStore $journal, string $id): void
    {
        $raw = $journal->readFile('operations/'.$id.'/pair-runtime.json', 1024);
        if ($raw === null) return;
        if (json_decode($raw, true) !== ['schema' => 'keenetic-pair-runtime-v1', 'id' => $id]) throw new RuntimeException('invalid_state');
        $runtime = self::runtimeStore(false);
        if ($runtime !== null) $runtime->pruneRuntime($id);
    }

    public static function stage(AsusUpdateStore $store, string $id, ?array $originalActor = null): string
    {
        if (NfqwsPlatform::current() !== 'keenetic-entware'
            || NfqwsPlatform::readProfile(__DIR__.'/platform-profile.json') !== 'keenetic-entware') throw new RuntimeException('unsupported_runtime');
        $store->writeFile('operations/'.$id.'/pair-runtime.json', json_encode(['schema' => 'keenetic-pair-runtime-v1', 'id' => $id], JSON_THROW_ON_ERROR));
        $store = self::runtimeStore();$store->directory('operations/'.$id);
        $base = 'operations/'.$id.'/runtime';$root = $store->directory($base);$store->directory($base.'/app');
        $sources = [];
        foreach (glob(__DIR__.'/*.php') as $path) $sources['app/'.basename($path)] = [$path, 0600];
        $sources['app/platform-profile.json'] = [__DIR__.'/platform-profile.json', 0600];
        $sources['pair-service.sh'] = [AsusUpdateStore::installed('lib/nfqws2-asus/keenetic-pair-service.sh'), 0700];
        $files = [];$bytes = 0;
        foreach ($sources as $name => [$path, $mode]) {
            AsusUpdateStore::noLinks($path);$s = @lstat($path);
            if (!$s || ($s['mode'] & 0170000) !== 0100000 || $s['uid'] !== 0 || $s['nlink'] !== 1
                || ($s['mode'] & 0022) !== 0 || $s['size'] > 4194304) throw new RuntimeException('unsupported_runtime');
            $bytes += $s['size'];if ($bytes > 33554432) throw new RuntimeException('runtime_limit');
            $digest = hash_file('sha256', $path);
            if ($name === 'pair-service.sh' && $originalActor !== null
                && $originalActor !== ['mode' => $s['mode'] & 0777, 'size' => $s['size'], 'sha256' => $digest]) {
                throw new RuntimeException('settings_changed');
            }
            $files[$name] = ['mode' => $mode, 'size' => $s['size'], 'sha256' => $digest];
        }
        if (disk_free_space($root) < $bytes + 16777216) throw new RuntimeException('insufficient_space');
        $store->writeFile($base.'/staging.json', json_encode(['files' => $files], JSON_THROW_ON_ERROR));
        foreach ($sources as $name => [$path, $mode]) {
            $out = fopen($root.'/'.$name, 'xb');$in = fopen($path, 'rb');
            try {
                if (!$in || !$out || stream_copy_to_stream($in, $out, $files[$name]['size'] + 1) !== $files[$name]['size']
                    || !fflush($out) || !fsync($out) || !chmod($root.'/'.$name, $mode)
                    || hash_file('sha256', $root.'/'.$name) !== $files[$name]['sha256']) throw new RuntimeException('runtime_changed');
            } finally {if (is_resource($out)) fclose($out);if (is_resource($in)) fclose($in);}
        }
        $worker = "<?php\n".
            'if(!in_array(PHP_SAPI,["cli","cgi-fcgi"],true)||isset($_SERVER["REQUEST_METHOD"]))exit(64);'."\nrequire __DIR__.'/app/keenetic-update.php';\n".
            'if(NfqwsPlatform::current()!=="keenetic-entware")exit(64);'."\n".
            '$id=$argv[count($argv)-1]??"";if(!preg_match("/^[a-f0-9]{32}$/D",$id))exit(64);'."\n".
            '(new NfqwsKeeneticUpdate(new AsusUpdateStore()))->install($id);'."\n";
        $run = "#!/bin/sh\n[ \"\$#\" = 1 ] || exit 64\nexec /opt/bin/php-cgi -n -q -d register_argc_argv=1 -d max_execution_time=0 -d max_input_time=-1 -f ".escapeshellarg($root.'/worker.php')." -- \"\$1\"\n";
        $wrappers = ['worker.php' => [$worker, 0600], 'run.sh' => [$run, 0700]];
        foreach ($wrappers as $name => [$raw, $mode]) {
            $files[$name] = ['mode' => $mode, 'size' => strlen($raw), 'sha256' => hash('sha256', $raw)];
        }
        // Index every executable before its first write so interrupted staging is precisely removable.
        $store->writeFile($base.'/staging.json', json_encode(['files' => $files], JSON_THROW_ON_ERROR));
        foreach ($wrappers as $name => [$raw, $mode]) {
            $store->writeFile($base.'/'.$name, $raw);chmod($root.'/'.$name, $mode);
        }
        $store->writeFile($base.'/closure.json', json_encode(['schema' => 'keenetic-pair-v1', 'files' => $files], JSON_THROW_ON_ERROR));
        unlink($root.'/staging.json');NfqwsKeeneticPairFs::tree($root);return hash_file('sha256', $root.'/closure.json');
    }

    public static function runtime(AsusUpdateStore $store, string $id, array $candidate): string
    {
        $reference = $store->readFile('operations/'.$id.'/pair-runtime.json', 1024);
        if ($reference === null || json_decode($reference, true) !== ['schema' => 'keenetic-pair-runtime-v1', 'id' => $id]) throw new RuntimeException('runtime_changed');
        $store = self::runtimeStore(false);if ($store === null) throw new RuntimeException('runtime_changed');
        $base = 'operations/'.$id.'/runtime';$raw = $store->readFile($base.'/closure.json');
        if ($raw === null || hash('sha256', $raw) !== ($candidate['runtime_sha256'] ?? null)) throw new RuntimeException('runtime_changed');
        $closure = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (($closure['schema'] ?? null) !== 'keenetic-pair-v1') throw new RuntimeException('runtime_changed');
        foreach ($closure['files'] as $name => $meta) {
            $path = $store->path($base.'/'.$name);$s = @lstat($path);
            if (!$s || ($s['mode'] & 0170000) !== 0100000 || $s['uid'] !== 0 || $s['nlink'] !== 1
                || ($s['mode'] & 0777) !== $meta['mode'] || $s['size'] !== $meta['size']
                || hash_file('sha256', $path) !== $meta['sha256']) throw new RuntimeException('runtime_changed');
        }
        return $store->path($base);
    }

    private static function archives(AsusUpdateStore $store, string $id, array $candidate): array
    {
        $paths = [];
        foreach (self::MAP as $key => $name) {
            $meta = $candidate[$key] ?? null;$path = $store->path('operations/'.$id.'/'.$name);$s = @lstat($path);
            if (!is_array($meta) || !$s || ($s['mode'] & 0177777) !== 0100600 || $s['uid'] !== 0 || $s['nlink'] !== 1
                || $s['size'] !== $meta['size'] || $s['size'] > 33554432
                || hash_file('sha256', $path) !== $meta['sha256']) throw new RuntimeException('rollback_unavailable');
            $paths[$key] = $path;
        }
        return $paths;
    }

    private static function installed(): array
    {
        $out = [];
        foreach (['nfqws2-keenetic', 'nfqws2-keenetic-community'] as $name) {
            $value = NfqwsEntwarePackage::installed($name);
            if ($value === null) throw new RuntimeException('version_mismatch');$out[$name] = $value;
        }
        return $out;
    }

    private static function foreign(): array
    {
        $result = NfqwsPlatform::run(['/opt/bin/opkg', 'status'], 15, [], 1048576);
        if ($result['status'] !== 0) throw new RuntimeException('pending_packages');
        $database = AsusUpdatePackage::database(implode("\n", $result['output']));
        unset($database['nfqws2-keenetic'], $database['nfqws2-keenetic-community']);ksort($database);
        foreach ($database as &$entry) ksort($entry);unset($entry);return $database;
    }

    private static function versions(array $candidate, bool $old): void
    {
        $current = self::installed();$arch = $candidate['package']['family'];
        foreach (['nfqws2-keenetic' => $candidate[$old ? 'previous_core_version' : 'core_version'],
            'nfqws2-keenetic-community' => $candidate[$old ? 'previous_version' : 'package_version']] as $name => $version) {
            if ($current[$name] !== ['version' => $version, 'architecture' => $arch]) throw new RuntimeException('version_mismatch');
        }
    }

    public static function verifyPlan(array $result, array $candidate, bool $rollback): void
    {
        if ($result['status'] !== 0) throw new RuntimeException('dependency_change');
        $versions = ['nfqws2-keenetic' => [$candidate['previous_core_version'], $candidate['core_version']],
            'nfqws2-keenetic-community' => [$candidate['previous_version'], $candidate['package_version']]];
        $seen = [];$configured = [];$order = [];$notices = 0;
        foreach ($result['output'] as $line) {
            if ($line === '') continue;
            if (self::ownSolverNotice($line) && ++$notices <= 16) continue;
            $matched = false;
            foreach ($versions as $name => [$old, $new]) {
                $target = $rollback ? $old : $new;
                $actions = ['Upgrading '.$name.' on root from '.$old.' to '.$target.'...'];
                if ($rollback || $old === $new) $actions[] = 'Package '.$name.' ('.$old.') installed in root is up to date.';
                if ($rollback) foreach ([$old, $new] as $from) {
                    $actions[] = 'Downgrading '.$name.' on root from '.$from.' to '.$target.'...';
                    $actions[] = 'Upgrading '.$name.' on root from '.$from.' to '.$target.'...';
                    $actions[] = 'Installing '.$name.' ('.$target.') to root...';
                }
                if (in_array($line, $actions, true)) {
                    if (!isset($seen[$name])) {$seen[$name] = $line;$order[] = $name;$matched = true;break;}
                    // Entware 80503d94 dry-run resolves the panel's exact core dependency twice.
                    // Permit only the observed identical CORE, PANEL, CORE sequence.
                    if ($name === 'nfqws2-keenetic' && $seen[$name] === $line
                        && $order === ['nfqws2-keenetic', 'nfqws2-keenetic-community']) {
                        $order[] = $name;$matched = true;break;
                    }
                }
                if ($line === 'Configuring '.$name.'.' && !isset($configured[$name])) {$configured[$name] = true;$matched = true;break;}
            }
            if (!$matched) throw new RuntimeException('dependency_change');
        }
        if (count($seen) !== 2) throw new RuntimeException('dependency_change');
    }

    private static function ownSolverNotice(string $line): bool
    {
        foreach (['nfqws2-keenetic', 'nfqws2-keenetic-community'] as $name) {
            if ($line === 'Multiple packages ('.$name.' and '.$name.') providing same name marked HOLD or PREFER. Using latest.') return true;
        }
        return false;
    }

    /** Standard dependency-checked repair for opkg's failed-preinst deinstall residue. */
    private static function normalizeOldIntent(AsusUpdateStore $store, string $id, array $candidate, array $paths,
        array $oldFiles, $lease, bool &$changed): void
    {
        $status = NfqwsPlatform::run(['/opt/bin/opkg', 'status'], 15, [], 1048576);
        if ($status['status'] !== 0) throw new RuntimeException('recovery_required');
        $database = AsusUpdatePackage::database(implode("\n", $status['output']));$repair = [];
        foreach (['nfqws2-keenetic' => 'previous_core_version', 'nfqws2-keenetic-community' => 'previous_version'] as $name => $version) {
            $entry = $database[$name] ?? [];
            if (($entry['Version'] ?? null) !== $candidate[$version] || ($entry['Architecture'] ?? null) !== $candidate['package']['family']
                || !preg_match('/^(install|deinstall) (ok|user) installed$/D', $entry['Status'] ?? '', $m)) throw new RuntimeException('recovery_required');
            if ($m[1] === 'deinstall') $repair[] = $name;
        }
        if ($repair === []) return;
        NfqwsKeeneticPairPackage::verify($oldFiles);self::archives($store, $id, $candidate);
        $both = in_array('nfqws2-keenetic', $repair, true);
        $names = $both ? ['nfqws2-keenetic-community', 'nfqws2-keenetic'] : ['nfqws2-keenetic-community'];
        $prefix = ['/opt/bin/busybox', 'env', 'PATH=/opt/bin:/opt/sbin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG=C', '/opt/bin/opkg'];
        $plan = NfqwsPlatform::run([...$prefix, '--noaction', 'remove', ...$names], 120, [3 => $lease]);
        if ($plan['status'] !== 0) throw new RuntimeException('recovery_required');
        $expected = array_map(fn($name) => 'Removing package '.$name.' from root...', $names);$seen = [];$warnings = [];
        foreach ($plan['output'] as $line) {
            if ($line === '') continue;
            if (in_array($line, $expected, true) && !isset($seen[$line])) {$seen[$line] = true;continue;}
            $known = false;
            if ($both) foreach ($oldFiles as $name => $_) {
                if (str_starts_with($name, 'etc/nfqws2/') && $line === 'Not deleting modified conffile /opt/'.$name.'.' && !isset($warnings[$name])) {
                    $warnings[$name] = true;$known = true;break;
                }
            }
            if (!$known) throw new RuntimeException('dependency_change');
        }
        if (array_keys($seen) !== $expected) throw new RuntimeException('dependency_change');
        $result = self::runManager($store, $id, [...$prefix, 'remove', ...$names], $lease, $changed);
        $store->writeFile('operations/'.$id.'/rollback-normalize-remove.log', implode("\n", $result['output']));
        if ($result['status'] !== 0) throw new RuntimeException('recovery_required');
        $archives = $both ? [$paths['rollback_core'], $paths['rollback_panel']] : [$paths['rollback_panel']];
        self::archives($store, $id, $candidate);
        $plan = NfqwsPlatform::run([...$prefix, '--noaction', 'install', ...$archives], 120, [3 => $lease]);
        if ($both) self::verifyPlan($plan, $candidate, true);
        else {
            if ($plan['status'] !== 0) throw new RuntimeException('dependency_change');
            $seen = false;$configured = false;$notices = 0;
            foreach ($plan['output'] as $line) {
                if ($line === '') continue;
                if (self::ownSolverNotice($line) && ++$notices <= 16) continue;
                if ($line === 'Installing nfqws2-keenetic-community ('.$candidate['previous_version'].') to root...' && !$seen) {$seen = true;continue;}
                if ($line === 'Configuring nfqws2-keenetic-community.' && !$configured) {$configured = true;continue;}
                throw new RuntimeException('dependency_change');
            }
            if (!$seen) throw new RuntimeException('dependency_change');
        }
        $result = self::runManager($store, $id, [...$prefix, 'install', ...$archives], $lease, $changed);
        $store->writeFile('operations/'.$id.'/rollback-normalize-install.log', implode("\n", $result['output']));
        if ($result['status'] !== 0) throw new RuntimeException('recovery_required');
    }

    private static function service(string $runtime, string $action, ?array $actor = null, $lease = null): array
    {
        $argv = ['/bin/sh', $runtime.'/pair-service.sh', $action];
        if ($actor !== null) $argv = [...$argv, $actor['pid'], $actor['ticks']];
        // A newly started daemon must not inherit the update lease for its lifetime.
        $result = NfqwsPlatform::run($argv, 30);
        $line = $result['output'][count($result['output']) - 1] ?? '';
        if ($result['status'] !== 0) throw new RuntimeException('service_state_unverified');
        if ($line === 'stopped') return ['state' => 'stopped'];
        if (preg_match('/^running ([1-9][0-9]*) ([1-9][0-9]*)$/D', $line, $m)) return ['state' => 'running', 'pid' => $m[1], 'ticks' => $m[2]];
        throw new RuntimeException('service_state_unverified');
    }

    /** The inherited lease proves that no cooperating package script still owns this invocation. */
    private static function runManager(AsusUpdateStore $store, string $id, array $argv, $lease, bool &$changed): array
    {
        $name = 'operations/'.$id.'/manager.lock';$owner = $store->lease($name);
        $store->writeFile('operations/'.$id.'/manager-result.json', json_encode(['closed' => false, 'boot_id' => AsusUpdateStore::boot()], JSON_THROW_ON_ERROR));
        $pipes = [];$process = null;$bounded = true;$raw = '';$status = 1;
        try {
            $process = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'],
                2 => ['pipe', 'w'], 3 => $lease, 4 => $owner], $pipes, '/', ['PATH' => '/opt/bin:/opt/sbin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C']);
            if (!is_resource($process)) throw new RuntimeException('install_failed');
            $changed = true;
            // Do not unlock the shared file description inherited by opkg and its scripts.
            fclose($owner);$owner = null;
            foreach ($pipes as $pipe) stream_set_blocking($pipe, false);
            $deadline = hrtime(true) + 300000000000;
            do {
                foreach ($pipes as $pipe) $raw .= stream_get_contents($pipe, max(1, 65537 - strlen($raw)));
                $state = proc_get_status($process);
                if (strlen($raw) > 65536 || hrtime(true) > $deadline) {
                    $bounded = false;proc_terminate($process, 9);break;
                }
                if (!$state['running']) {
                    $status = $state['exitcode'];
                    foreach ($pipes as $pipe) $raw .= stream_get_contents($pipe, max(1, 65537 - strlen($raw)));
                    if (strlen($raw) > 65536) $bounded = false;
                    break;
                }
                usleep(20000);
            } while (true);
        } finally {
            foreach ($pipes as $pipe) fclose($pipe);
            if (is_resource($process)) proc_close($process);
            if (is_resource($owner)) {flock($owner, LOCK_UN);fclose($owner);}
        }
        $probe = fopen($store->path($name), 'r+');
        $closed = is_resource($probe) && flock($probe, LOCK_EX | LOCK_NB);
        if (is_resource($probe)) {if ($closed) flock($probe, LOCK_UN);fclose($probe);}
        $store->writeFile('operations/'.$id.'/manager-result.json', json_encode(['closed' => $closed, 'bounded' => $bounded, 'status' => $status, 'boot_id' => AsusUpdateStore::boot()], JSON_THROW_ON_ERROR));
        if (!$bounded || !$closed) throw new RuntimeException('manager_unsettled');
        return ['status' => $status, 'output' => explode("\n", rtrim($raw))];
    }

    private static function opkgMetadata(string $name, int $limit): string
    {
        $path = AsusUpdateStore::installed('lib/opkg/'.$name);
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);$stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0170022) !== 0100000 || $stat['uid'] !== 0
            || $stat['nlink'] !== 1 || $stat['size'] < 1 || $stat['size'] > $limit) {
            throw new RuntimeException('recovery_required');
        }
        $raw = @file_get_contents($path, false, null, 0, $limit + 1);
        clearstatcache(true, $path);
        $fields = array_fill_keys(['dev', 'ino', 'uid', 'mode', 'nlink', 'size', 'mtime', 'ctime'], true);
        $after = @lstat($path);
        if (!is_string($raw) || strlen($raw) !== $stat['size'] || !$after
            || array_intersect_key($after, $fields) !== array_intersect_key($stat, $fields)) {
            throw new RuntimeException('recovery_required');
        }
        return $raw;
    }

    /** Include Auto-Installed flags omitted by Entware's opkg status output. */
    private static function foreignIntent(): array
    {
        $sections = [];
        foreach (preg_split('/\n[ \t]*\n/', trim(self::opkgMetadata('status', 1048576))) as $section) {
            $fields = AsusUpdatePackage::fields($section);
            if (!in_array($fields['Package'] ?? null, ['nfqws2-keenetic', 'nfqws2-keenetic-community'], true)) $sections[] = $section;
        }
        $database = AsusUpdatePackage::database(implode("\n\n", $sections));ksort($database);
        foreach ($database as &$entry) ksort($entry);unset($entry);
        return $database;
    }

    private static function verifyOrphanedRollback(array $plan, array $candidate, array $paths, array $foreign): void
    {
        $dependencies = static function (string $path): array {
            $control = AsusUpdatePackage::nativeControl($path);
            return array_map('trim', explode(',', $control['Depends'] ?? ''));
        };
        $shared = array_intersect($dependencies($paths['package']), $dependencies($paths['rollback_panel']));
        $filtered = [];$seen = [];$orphan = null;
        foreach ($plan['output'] as $line) {
            if ($orphan !== null) {
                if ($line !== 'Removing package '.$orphan.' from root...') throw new RuntimeException('dependency_change');
                $orphan = null;continue;
            }
            if (preg_match('/^([a-z0-9][a-z0-9+._-]{0,80}) was autoinstalled and is now orphaned, removing\.$/D', $line, $match)) {
                $orphan = $match[1];
                if (isset($seen[$orphan]) || !in_array($orphan, $shared, true)
                    || ($foreign[$orphan]['Auto-Installed'] ?? null) !== 'yes') throw new RuntimeException('dependency_change');
                $seen[$orphan] = true;continue;
            }
            $filtered[] = $line;
        }
        if ($seen === [] || $orphan !== null) throw new RuntimeException('dependency_change');
        self::verifyPlan(['status' => $plan['status'], 'output' => $filtered], $candidate, true);
    }

    /** Remove only the unpacked panel whose failed postinst makes opkg miscount shared dependencies. */
    private static function removeUnpackedPanel(AsusUpdateStore $store, string $id, array $candidate, array $files,
        array $foreign, array $prefix, $lease, bool &$changed): void
    {
        $panel = 'nfqws2-keenetic-community';$arch = $candidate['package']['family'];
        $status = NfqwsPlatform::run([...$prefix, 'status', $panel], 15, [], 65536);
        if ($status['status'] !== 0) throw new RuntimeException('recovery_required');
        $entry = AsusUpdatePackage::fields(implode("\n", $status['output']));
        if (($entry['Package'] ?? null) !== $panel || ($entry['Version'] ?? null) !== $candidate['package_version']
            || ($entry['Architecture'] ?? null) !== $arch
            || !preg_match('/^install (?:ok|user) unpacked$/D', $entry['Status'] ?? '')
            || NfqwsEntwarePackage::installed('nfqws2-keenetic') !== ['version' => $candidate['core_version'], 'architecture' => $arch]
            || self::foreignIntent() !== $foreign) throw new RuntimeException('recovery_required');

        $expected = [];
        foreach ($files as $name => $_) {
            if (preg_match('~^(?:etc/(?:nfqws2|nfqws-asus-web|smartdns)(?:/|$)|var/|lib/nfqws2-asus/(?:keenetic-pair-runtimes|manual-pair-))~', $name)) {
                throw new RuntimeException('recovery_required');
            }
            $expected[] = '/opt/'.$name;
        }
        sort($expected, SORT_STRING);
        $listed = explode("\n", rtrim(self::opkgMetadata('info/'.$panel.'.list', strlen(implode("\n", $expected)) + 1), "\n"));
        sort($listed, SORT_STRING);
        if ($listed !== $expected) throw new RuntimeException('recovery_required');
        foreach (['prerm', 'postrm', 'conffiles'] as $hook) {
            $path = AsusUpdateStore::installed('lib/opkg/info/'.$panel.'.'.$hook);
            clearstatcache(true, $path);
            if (@lstat($path) !== false) throw new RuntimeException('recovery_required');
        }
        NfqwsKeeneticPairPackage::verify($files);
        $plan = NfqwsPlatform::run([...$prefix, '--noaction', 'remove', $panel], 120, [3 => $lease]);
        if ($plan['status'] !== 0 || array_values(array_filter($plan['output'], static fn(string $line): bool => $line !== ''))
            !== ['Removing package '.$panel.' from root...']) throw new RuntimeException('dependency_change');
        self::archives($store, $id, $candidate);
        $result = self::runManager($store, $id, [...$prefix, 'remove', $panel], $lease, $changed);
        $store->writeFile('operations/'.$id.'/rollback-normalize-remove.log', implode("\n", $result['output']));
        $status = NfqwsPlatform::run([...$prefix, 'status', $panel], 15, [], 65536);
        if ($result['status'] !== 0 || $status['status'] !== 0 || trim(implode("\n", $status['output'])) !== ''
            || self::foreignIntent() !== $foreign) throw new RuntimeException('recovery_required');
    }

    private static function manager(AsusUpdateStore $store, string $id, array $candidate, array $paths, bool $rollback, $lease, bool &$changed, ?callable $repair = null): void
    {
        $flags = $rollback ? ['--force-downgrade'] : [];
        $archives = $rollback ? [$paths['rollback_core'], $paths['rollback_panel']] : [$paths['core_package'], $paths['package']];
        $prefix = ['/opt/bin/busybox', 'env', 'PATH=/opt/bin:/opt/sbin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG=C', '/opt/bin/opkg'];
        $plan = NfqwsPlatform::run([...$prefix, ...$flags, '--noaction', 'install', ...$archives], 120, [3 => $lease]);
        try {
            self::verifyPlan($plan, $candidate, $rollback);
        } catch (RuntimeException $error) {
            if ($repair === null) throw $error;
            $repair($plan, $prefix);
            self::verifyPlan(NfqwsPlatform::run([...$prefix, ...$flags, '--noaction', 'install', ...$archives], 120, [3 => $lease]), $candidate, $rollback);
        }
        self::archives($store, $id, $candidate);
        $result = self::runManager($store, $id, [...$prefix, ...$flags, 'install', ...$archives], $lease, $changed);
        $store->writeFile('operations/'.$id.'/'.($rollback ? 'rollback-opkg.log' : 'opkg.log'), implode("\n", $result['output']));
        if ($result['status'] !== 0) throw new RuntimeException('install_failed');
    }

    public static function install(AsusUpdateStore $store, string $id, array $candidate, $lease): void
    {
        $work = $store->lease('operations/'.$id.'/work.lock');$critical = $store->lease('operations/'.$id.'/critical.lock');
        $runtime = self::runtime($store, $id, $candidate);$base = 'operations/'.$id;
        $snapshot = null;$original = null;$changed = false;$started = null;$quiesce = null;$foreignIntent = null;$normalizedPanel = false;
        try {
            $paths = self::archives($store, $id, $candidate);self::versions($candidate, true);$foreign = self::foreign();
            // The exceptional removal requires a verified native intent baseline.
            try {$foreignIntent = self::foreignIntent();} catch (RuntimeException $unavailable) {}
            $arch = $candidate['package']['family'];$inventories = [];
            foreach ([['core_package', 'nfqws2-keenetic', 'core_version', null],
                ['package', 'nfqws2-keenetic-community', 'package_version', 'core_version'],
                ['rollback_core', 'nfqws2-keenetic', 'previous_core_version', null],
                ['rollback_panel', 'nfqws2-keenetic-community', 'previous_version', 'previous_core_version']] as [$key, $name, $version, $dependency]) {
                $inventories[$key] = NfqwsKeeneticPairPackage::inventory($paths[$key], $name, $candidate[$version], $arch,
                    $dependency === null ? null : $candidate[$dependency]);
            }
            $oldFiles = $inventories['rollback_core'] + $inventories['rollback_panel'];
            $newFiles = $inventories['core_package'] + $inventories['package'];
            NfqwsKeeneticPairPackage::verify($oldFiles);
            $original = self::service($runtime, 'status', null, $lease);
            $configHash = hash_file('sha256', AsusUpdateStore::installed('etc/nfqws2/nfqws2.conf'));
            $plan = NfqwsPlatform::run(['/opt/bin/busybox', 'env', 'PATH=/opt/bin:/usr/bin:/bin', 'LANG=C',
                '/opt/bin/opkg', '--noaction', 'install', $paths['core_package'], $paths['package']], 120, [3 => $lease]);
            self::verifyPlan($plan, $candidate, false);
            $quiesce = ['schema' => 'keenetic-pair-v1', 'boot_id' => AsusUpdateStore::boot(), 'phase' => 'stop-requested',
                'original' => $original, 'config_sha256' => $configHash, 'rollback_revision' => $candidate['rollback_revision'],
                'rollback_archives' => ['rollback/core.ipk', 'rollback/panel.ipk'], 'backup' => null];
            $store->writeFile($base.'/quiesce.json', json_encode($quiesce, JSON_THROW_ON_ERROR));
            NfqwsKeeneticPairFs::tree($store->path($base));
            $store->update($id, ['phase' => 'stopping']);
            if ($original['state'] === 'running') self::service($runtime, 'stop', $original, $lease);
            if (self::service($runtime, 'status', null, $lease)['state'] !== 'stopped') throw new RuntimeException('service_state_unverified');
            $store->update($id, ['phase' => 'backing_up']);$reserve = array_sum(array_column($oldFiles, 'size')) + array_sum(array_column($newFiles, 'size'));
            $snapshot = NfqwsKeeneticPairSnapshot::capture($store, $id, $reserve);
            $quiesce['backup'] = $snapshot;$quiesce['phase'] = 'captured';
            $store->writeFile($base.'/quiesce.json', json_encode($quiesce, JSON_THROW_ON_ERROR));
            NfqwsKeeneticPairFs::tree($store->path($base));
            self::versions($candidate, true);NfqwsKeeneticPairPackage::verify($oldFiles);self::runtime($store, $id, $candidate);
            NfqwsKeeneticPairSnapshot::checkNewCollisions($store, $snapshot, $oldFiles, $newFiles);
            $store->update($id, ['phase' => 'installing']);
            self::manager($store, $id, $candidate, $paths, false, $lease, $changed);
            $store->update($id, ['phase' => 'verifying']);self::versions($candidate, false);
            if (self::foreign() !== $foreign) throw new RuntimeException('dependency_change');
            NfqwsKeeneticPairPackage::verify($newFiles);
            NfqwsKeeneticPairSnapshot::preserveFactoryLists($store, $id, $snapshot, $oldFiles, $newFiles);
            NfqwsKeeneticPairSnapshot::verify($store, $snapshot, true);
            NfqwsKeeneticPairSnapshot::verifyIntroduced($store, $snapshot, $newFiles);
            if (self::service($runtime, 'status', null, $lease)['state'] !== 'stopped') throw new RuntimeException('service_state_unverified');
            if ($original['state'] === 'running') $started = self::service($runtime, 'start', null, $lease);
            if (self::service($runtime, 'status', null, $lease)['state'] !== $original['state']) throw new RuntimeException('service_state_unverified');
            $quiesce['phase'] = 'restored';$store->writeFile($base.'/quiesce.json', json_encode($quiesce, JSON_THROW_ON_ERROR));
            $store->writeFile($base.'/boundary.json', json_encode(['kind' => 'keenetic-pair', 'verified' => true], JSON_THROW_ON_ERROR));
            $store->update($id, ['state' => 'succeeded', 'phase' => 'finished', 'installed_version' => $candidate['package_version'],
                'core_state' => $original['state'], 'settings_verified' => true]);
        } catch (Throwable $failure) {
            $code = AsusUpdatePrepare::code($failure);$store->failure($id, $code);
            try {
                if ($failure->getMessage() === 'manager_unsettled') throw new RuntimeException('recovery_required');
                if ($original !== null && $quiesce !== null) {
                    $now = self::service($runtime, 'status', null, $lease);
                    if ($now['state'] === 'running') {
                        if ($started !== null && $now === $started) self::service($runtime, 'stop', $started, $lease);
                        elseif ($now !== $original || $changed) throw new RuntimeException('recovery_required');
                    }
                    if ($changed) {
                        if ($snapshot === null || self::service($runtime, 'status', null, $lease)['state'] !== 'stopped') throw new RuntimeException('recovery_required');
                        $quiesce['phase'] = 'restoring';$store->writeFile($base.'/quiesce.json', json_encode($quiesce, JSON_THROW_ON_ERROR));
                        $repair = null;
                        if ($code === 'install_failed' && $foreignIntent !== null) {
                            $repair = static function (array $plan, array $prefix) use ($store, $id, $candidate, $paths, $inventories,
                                $snapshot, $foreignIntent, $lease, &$changed, &$normalizedPanel): void {
                                self::verifyOrphanedRollback($plan, $candidate, $paths, $foreignIntent);
                                NfqwsKeeneticPairSnapshot::verifyBackup($store, $snapshot);
                                self::removeUnpackedPanel($store, $id, $candidate, $inventories['package'], $foreignIntent, $prefix, $lease, $changed);
                                $normalizedPanel = true;
                            };
                        }
                        self::manager($store, $id, $candidate, $paths, true, $lease, $changed, $repair);
                        self::normalizeOldIntent($store, $id, $candidate, $paths, $oldFiles, $lease, $changed);self::versions($candidate, true);
                        NfqwsKeeneticPairSnapshot::restore($store, $id, $snapshot);NfqwsKeeneticPairPackage::verify($oldFiles);
                        foreach (array_diff_key($newFiles, $oldFiles) as $name => $_) {
                            if (!NfqwsKeeneticPairPackage::mutable($name) && @lstat(AsusUpdateStore::installed($name)) !== false) throw new RuntimeException('recovery_required');
                        }
                        if (self::foreign() !== $foreign || $normalizedPanel && self::foreignIntent() !== $foreignIntent) {
                            throw new RuntimeException('recovery_required');
                        }
                    }
                    NfqwsKeeneticPairPackage::verify($oldFiles);
                    if (hash_file('sha256', AsusUpdateStore::installed('etc/nfqws2/nfqws2.conf')) !== $configHash) throw new RuntimeException('recovery_required');
                    if ($snapshot !== null) NfqwsKeeneticPairSnapshot::verify($store, $snapshot);
                    $now = self::service($runtime, 'status', null, $lease);
                    if ($original['state'] === 'running' && $now['state'] === 'stopped') self::service($runtime, 'start', null, $lease);
                    if (self::service($runtime, 'status', null, $lease)['state'] !== $original['state']) throw new RuntimeException('recovery_required');
                    $quiesce['phase'] = 'restored';$store->writeFile($base.'/quiesce.json', json_encode($quiesce, JSON_THROW_ON_ERROR));
                    $store->writeFile($base.'/rollback-result.json', json_encode(['restored' => true, 'backup' => $snapshot,
                        'core_version' => $candidate['previous_core_version'], 'panel_version' => $candidate['previous_version'],
                        'core_state' => $original['state'], 'settings_verified' => true], JSON_THROW_ON_ERROR));
                }
                $store->update($id, ['state' => 'failed', 'code' => $code]);
            } catch (Throwable $restore) {
                $store->writeFile($base.'/rollback-failure.json', json_encode(['code' => AsusUpdatePrepare::code($restore), 'backup' => $snapshot], JSON_THROW_ON_ERROR));
                $store->update($id, ['state' => 'failed', 'code' => 'recovery_required']);
            }
        } finally {flock($critical, LOCK_UN);fclose($critical);flock($work, LOCK_UN);fclose($work);}
    }
}
