<?php
declare(strict_types=1);
require_once __DIR__.'/update-dispatch.php';
require_once __DIR__.'/entware-package.php';
require_once __DIR__.'/keenetic-update-release.php';

/** The operator stages a signed release outside the document root. */
final class NfqwsKeeneticUpdate
{
    private const PACKAGE = 'nfqws2-keenetic-community';
    private const MAX_PACKAGE = 33554432;
    private const INBOX = 'keenetic-release/';
    private const ENTWARE_PATH = '/opt/bin:/opt/sbin:/usr/sbin:/usr/bin:/sbin:/bin';

    public function __construct(private AsusUpdateStore $store, private bool $localBootstrap = false) {}

    private function installed(): array
    {
        $installed = NfqwsEntwarePackage::installed(self::PACKAGE);
        if ($installed === null) throw new RuntimeException('unsupported_version');
        return $installed;
    }

    private function archive(string $name, string $digest, ?int $length = null, bool $verify = true): string
    {
        $path = $this->store->path($name);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0170777) !== 0100600 || $stat['uid'] !== 0
            || $stat['nlink'] !== 1 || $stat['size'] < 1 || $stat['size'] > self::MAX_PACKAGE
            || ($length !== null && $stat['size'] !== $length)) {
            throw new RuntimeException('invalid_package');
        }
        if (!$verify) return $path;
        $actual = hash_file('sha256', $path);
        if (!is_string($actual) || !hash_equals($digest, $actual)) {
            throw new RuntimeException('download_hash');
        }
        return $path;
    }

    public function check(): array
    { return $this->candidate(true); }

    public function manualBootstrapCandidate(string $revision): array
    {
        $check = $this->check();
        $candidate = $check['candidate'];
        if ($check['installed_version'] !== '1.4.2+b111-4'
            || ($candidate['format'] ?? null) !== 'keenetic-pair-v2'
            || $candidate['previous_core_version'] !== '1.4.2+community111-1'
            || $candidate['core_version'] !== '1.5.2+community112-1'
            || !str_starts_with($candidate['package_version'], '1.5.2+b112-')) {
            throw new RuntimeException('unsupported_version');
        }
        if (!hash_equals($candidate['revision'], $revision)) throw new RuntimeException('stale_revision');
        return $candidate;
    }

    /** Match a live job to the signed offer and, when supplied, the verified bootstrap directory. */
    public function manualBootstrapOperation(array $candidate, ?string $requestId = null): ?array
    {
        $job = $this->store->status()['active'];
        if ($job === null) return null;
        if (($job['boot_id'] ?? null) !== AsusUpdateStore::boot()
            || ($job['revision'] ?? null) !== $candidate['revision']
            || ($job['package_version'] ?? null) !== $candidate['package_version']
            || !is_string($job['request_id'] ?? null)
            || !preg_match('/^[a-f0-9]{32}$/D', $job['request_id'])
            || ($requestId !== null && $job['request_id'] !== $requestId)) {
            throw new RuntimeException('busy');
        }
        $raw = $this->store->readFile('operations/'.$job['id'].'/candidate.json');
        $saved = $raw === null ? null : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (is_array($saved)) unset($saved['runtime_sha256']);
        if ($saved !== $candidate) throw new RuntimeException('stale_revision');
        return $job;
    }

    private function candidate(bool $verify): array
    {
        $installed = $this->installed();
        $result = [
            'state' => 'unconfigured', 'candidate' => null, 'code' => null,
            'installed_version' => $installed['version'],
        ];
        $pairs = NfqwsKeeneticUpdateRelease::supportsPairs($installed['version'])
            ? $this->store->readFile(self::INBOX.'keenetic-pairs.tsv', 4096) : null;
        // A final v2 panel cannot interpret a legacy bridge manifest as its next update.
        if ($pairs === null && NfqwsKeeneticUpdateRelease::isModern($installed['version'])) return $result;
        $manifest = $pairs === null ? 'SHA256SUMS-keenetic.txt' : 'keenetic-pairs.tsv';
        $sums = $pairs ?? $this->store->readFile(self::INBOX.$manifest, 1024);
        if ($sums === null) return $result;
        $signature = $this->store->readFile(self::INBOX.$manifest.'.sig', 384);
        $key = AsusUpdateStore::installed('share/nfqws2-asus/update-release-key.pem');
        AsusUpdateStore::noLinks($key);
        $publicKey = @file_get_contents($key, false, null, 0, 8193);
        if ($signature === null || !is_string($publicKey) || strlen($publicKey) > 8192) {
            throw new RuntimeException('signature_unavailable');
        }
        if ($pairs !== null) {
            $core = NfqwsEntwarePackage::installed('nfqws2-keenetic');
            if ($core === null || $core['architecture'] !== $installed['architecture']) {
                throw new RuntimeException('unsupported_version');
            }
            $candidate = NfqwsKeeneticUpdateRelease::pairCandidate(
                $sums, $signature, $publicKey, $installed['architecture'], $installed['version'], $core['version']
            );
        } else {
            $candidate = NfqwsKeeneticUpdateRelease::candidate(
                $sums, $signature, $publicKey, $installed['architecture'], $installed['version']
            );
        }
        if ($candidate === null) return array_replace($result, ['state' => 'current']);
        $package = $candidate['package'];
        $path = $this->archive(self::INBOX.$package['sha256'].'.ipk', $package['sha256'], null, $verify);
        $candidate['package']['size'] = filesize($path);
        if (isset($candidate['core_package'])) {
            $oldPairs = $this->store->readFile(self::INBOX.'rollback-keenetic-pairs.tsv', 4096);
            $oldSignature = $this->store->readFile(self::INBOX.'rollback-keenetic-pairs.tsv.sig', 384);
            if ($oldPairs === null || $oldSignature === null) {
                throw new RuntimeException('rollback_unavailable');
            }
            $bridgeSums = '';
            $bridgeSignature = '';
            if (str_starts_with($installed['version'], '1.3.3+')) {
                $bridgeSums = $this->store->readFile(self::INBOX.'SHA256SUMS-keenetic.txt', 1024);
                $bridgeSignature = $this->store->readFile(self::INBOX.'SHA256SUMS-keenetic.txt.sig', 384);
                if ($bridgeSums === null || $bridgeSignature === null) throw new RuntimeException('rollback_unavailable');
            }
            $candidate += NfqwsKeeneticUpdateRelease::rollbackPair($oldPairs, $oldSignature, $bridgeSums, $bridgeSignature,
                $publicKey, $installed['architecture'], $installed['version'], $core['version']);
            $corePackage = $candidate['core_package'];
            if ($candidate['core_version'] === $candidate['previous_core_version']
                && !hash_equals($candidate['rollback_core']['sha256'], $corePackage['sha256'])) {
                throw new RuntimeException('invalid_manifest');
            }
            $corePath = $this->archive(self::INBOX.$corePackage['sha256'].'.ipk', $corePackage['sha256'], null, $verify);
            $candidate['core_package']['size'] = filesize($corePath);
            foreach (['rollback_core', 'rollback_panel'] as $name) {
                $rollback = $candidate[$name];
                $path = $this->archive(self::INBOX.$rollback['sha256'].'.ipk', $rollback['sha256'], null, $verify);
                $candidate[$name]['size'] = filesize($path);
            }
        }
        $candidate += ['core_version' => '1.3.3', 'web_version' => '0.1.4', 'notes' => ''];
        return array_replace($result, ['state' => 'available', 'candidate' => $candidate]);
    }

    private function guard(): AsusUpdateGuard
    {
        return new AsusUpdateGuard($this->store);
    }

    /** Only signed metadata and archive sizes are read in the HTTP request. */
    public function prepare(string $revision, string $requestId): array
    {
        $lease = $this->guard()->mutationLease();
        try {
            $check = $this->candidate(false);
            $candidate = $check['candidate'];
            if ($candidate === null || !hash_equals($candidate['revision'], $revision)) throw new RuntimeException('stale_revision');
            $job = $this->store->reserve($revision, $requestId, $candidate + ['previous_version' => $check['installed_version']]);
            $launch = $this->store->claimPrepare($job['id']);
        } finally { flock($lease, LOCK_UN); fclose($lease); }
        if (!$launch) return $this->store->readOperation($job['id']);
        try {
            $argv = $this->prepareArgv('guard-prepare', $job['id']);
            $lookup = $this->store->path('operations/'.$job['id'].'/unused-prepare.pid');
            if (@lstat($lookup) !== false) throw new RuntimeException('launch_failed');
            $process = @proc_open(['/opt/bin/busybox', 'start-stop-daemon', '-S', '-b', '-p', $lookup,
                '-x', $argv[0], '--', ...array_slice($argv, 1)],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
                $pipes, '/', ['PATH' => self::ENTWARE_PATH, 'LANG' => 'C', 'HOME' => '/']);
            if (!is_resource($process) || proc_close($process) !== 0) throw new RuntimeException('launch_failed');
        } catch (Throwable $e) {
            $current = $this->store->readOperation($job['id']);
            if ($current['state'] === 'preparing') return $this->store->update($job['id'], ['state' => 'failed', 'code' => AsusUpdatePrepare::code($e)]);
        }
        return $this->store->readOperation($job['id']);
    }

    private function prepareArgv(string $mode, string $id): array
    {
        $worker = $this->localBootstrap ? __DIR__.'/pair-bootstrap.php'
            : AsusUpdateStore::installed('lib/nfqws2-asus/keenetic-update-worker.php');
        AsusUpdateStore::noLinks($worker);$s = @lstat($worker);
        if (!$s || ($s['mode'] & 0170000) !== 0100000 || $s['uid'] !== 0 || $s['nlink'] !== 1
            || ($s['mode'] & 0022) !== 0 || $s['size'] > 16384) throw new RuntimeException('unsupported_runtime');
        $php = ['/opt/bin/php-cgi'];
        if ($this->localBootstrap) {
            $php[] = '-n';
            $openssl = '/opt/lib/php8/openssl.so';
            if (is_file($openssl) && !is_link($openssl)) array_push($php, '-d', 'extension='.$openssl);
        }
        return [...$php, '-q', '-d', 'register_argc_argv=1', '-d', 'max_execution_time=0',
            '-d', 'max_input_time=-1', '-f', $worker, '--', $mode, $id];
    }

    public function guardPrepare(string $id): void
    {
        require_once __DIR__.'/update-watchdog.php';
        $work = $this->store->lease('operations/'.$id.'/prepare.lock');
        try {
            $job = $this->store->readOperation($id);$identity = AsusUpdateLifecycle::identity(getmypid());
            if ($job['state'] !== 'preparing' || $job['boot_id'] !== AsusUpdateStore::boot()
                || $identity === null || $identity['uid'] !== 0) throw new RuntimeException('invalid_state');
            $this->store->update($id, ['identity' => $identity]);
            (new AsusUpdateWatchdog($this->store))->run($id, $this->prepareArgv('complete-prepare', $id), AsusUpdateStore::uptime() + 300);
        } finally { flock($work, LOCK_UN); fclose($work); }
    }

    /** Detached, bounded preparation: no service or package-manager mutation. */
    public function completePrepare(string $id): array
    {
        $lease = $this->store->lease('apply.lock');
        try {
            $job = $this->store->readOperation($id);
            if ($job['state'] !== 'preparing' || $job['boot_id'] !== AsusUpdateStore::boot()
                || $this->store->readFile('operations/'.$id.'/cancel.json', 1024) !== null) throw new RuntimeException('invalid_state');
            try {
                $check = $this->check();$candidate = $check['candidate'];
                $saved = json_decode($this->store->readFile('operations/'.$id.'/candidate.json') ?? '', true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($candidate) || $candidate + ['previous_version' => $check['installed_version']] !== $saved
                    || $candidate['revision'] !== $job['revision']) throw new RuntimeException('stale_revision');
                if (isset($candidate['core_package'])) $this->store->directory('operations/'.$id.'/rollback');
                $this->store->update($id, ['phase' => 'downloading']);
                foreach (['package' => 'package.ipk', 'core_package' => 'core-package.ipk',
                    'rollback_core' => 'rollback/core.ipk', 'rollback_panel' => 'rollback/panel.ipk'] as $key => $filename) {
                    if (!isset($candidate[$key])) continue;
                    $package = $candidate[$key];
                    $source = $this->archive(self::INBOX.$package['sha256'].'.ipk', $package['sha256'], $package['size']);
                    $path = 'operations/'.$id.'/'.$filename;
                    $destination = $this->store->path($path);
                    $input = fopen($source, 'rb');
                    if (!$input) throw new RuntimeException('download_failed');
                    $mask = umask(0077);
                    try {
                        $output = fopen($destination, 'xb');
                    } finally {
                        umask($mask);
                    }
                    try {
                        if (!$output || stream_copy_to_stream($input, $output, self::MAX_PACKAGE + 1) !== $package['size']
                            || !fflush($output)) throw new RuntimeException('download_failed');
                    } finally {
                        fclose($input);
                        if (is_resource($output)) fclose($output);
                    }
                    $this->store->update($id, ['phase' => 'checking_package']);
                    $this->archive($path, $package['sha256'], $package['size']);
                    $this->store->update($id, ['phase' => 'downloading']);
                }
                if (isset($candidate['core_package'])) {
                    require_once __DIR__.'/keenetic-pair-apply.php';
                    $this->store->update($id, ['phase' => 'validating']);
                    $actor = null;
                    if ($this->localBootstrap) {
                        $rollback = NfqwsKeeneticPairPackage::inventory($this->store->path('operations/'.$id.'/rollback/panel.ipk'),
                            self::PACKAGE, $candidate['previous_version'], $candidate['package']['family'],
                            $candidate['previous_core_version']);
                        $actor = $rollback['lib/nfqws2-asus/keenetic-pair-service.sh'] ?? null;
                        if ($actor === null) throw new RuntimeException('rollback_unavailable');
                    }
                    $candidate['runtime_sha256'] = NfqwsKeeneticPairApply::stage($this->store, $id, $actor);
                    $this->store->writeFile('operations/'.$id.'/candidate.json', json_encode($candidate, JSON_THROW_ON_ERROR));
                    $files = [];
                    foreach (['rollback_core' => 'core.ipk', 'rollback_panel' => 'panel.ipk'] as $key => $name) {
                        $files[$name] = ['mode' => 0600, 'size' => $candidate[$key]['size'], 'sha256' => $candidate[$key]['sha256']];
                    }
                    $this->store->writeFile('operations/'.$id.'/rollback/cleanup-index.json', json_encode(['files' => $files], JSON_THROW_ON_ERROR));
                }
                return $this->store->withRetryLock(function() use ($id, $candidate) {
                    if ($this->store->readFile('operations/'.$id.'/cancel.json', 1024) !== null) throw new RuntimeException('timed_out');
                    if ($this->store->readOperation($id)['state'] !== 'preparing') throw new RuntimeException('interrupted');
                    return $this->store->update($id, [
                        'state' => 'prepared', 'phase' => 'validating',
                        'prepared_uptime' => AsusUpdateStore::uptime(),
                        'runtime_digest' => $this->preparedDigest($candidate),
                    ]);
                });
            } catch (Throwable $e) {
                $job = $this->store->readOperation($id);
                if ($job['state'] !== 'preparing') return $job;
                return $this->store->update($id, ['state' => 'failed', 'code' => AsusUpdatePrepare::code($e)]);
            }
        } finally { flock($lease, LOCK_UN); fclose($lease); }
    }

    private function preparedDigest(array $candidate): string
    {
        if (($candidate['format'] ?? null) === 'keenetic-pair-v2') {
            return hash('sha256', json_encode([
                'keenetic-pair-v2', $candidate['revision'], $candidate['package_version'],
                $candidate['core_version'], $candidate['previous_version'], $candidate['previous_core_version'],
                $candidate['package'], $candidate['core_package'], $candidate['rollback_core'], $candidate['rollback_panel'],
                $candidate['rollback_revision'], $candidate['runtime_sha256'],
            ], JSON_THROW_ON_ERROR));
        }
        return hash('sha256', $candidate['revision'].$candidate['package']['sha256']);
    }

    public function apply(string $id, string $revision, string $requestId): array
    {
        $lease = $this->guard()->mutationLease();
        try {
            $raw = $this->store->readFile('operations/'.$id.'/candidate.json');
            $candidate = $raw === null ? null : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (($candidate['format'] ?? null) === 'keenetic-pair-v2') {
                require_once __DIR__.'/keenetic-pair-apply.php';
                $runtime = NfqwsKeeneticPairApply::runtime($this->store, $id, $candidate);
                $job = $this->store->readOperation($id);
                if (!hash_equals($job['runtime_digest'] ?? '', $this->preparedDigest($candidate))) throw new RuntimeException('stale_revision');
            }
            $claim = $this->store->claimApply($id, $revision, $requestId);
        } finally {
            flock($lease, LOCK_UN);
            fclose($lease);
        }
        if (!$claim['launch']) return $claim['operation'];

        $worker = AsusUpdateStore::installed('lib/nfqws2-asus/keenetic-update-worker.php');
        // Scope the lookup to this operation so the panel's PHP process cannot match.
        $lookup = $this->store->path('operations/'.$id.'/unused-guard.pid');
        if (@lstat($lookup) !== false) {
            return $this->store->update($id, ['state' => 'failed', 'code' => 'launch_failed']);
        }
        $command = isset($runtime)
            ? ['/opt/bin/busybox', 'start-stop-daemon', '-S', '-b', '-p', $lookup, '-x', '/bin/sh', '--', $runtime.'/run.sh', $id]
            : ['/opt/bin/busybox', 'start-stop-daemon', '-S', '-b', '-p', $lookup, '-x', '/opt/bin/php-cgi',
                '--', '-q', '-d', 'register_argc_argv=1', '-f', $worker, '--', $id];
        $process = @proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
            $pipes, '/', ['PATH' => self::ENTWARE_PATH, 'LANG' => 'C', 'HOME' => '/']
        );
        if (!is_resource($process) || proc_close($process) !== 0) {
            return $this->store->update($id, ['state' => 'failed', 'code' => 'launch_failed']);
        }
        return $this->store->readOperation($id);
    }

    /** Runs in the detached, root-owned PHP worker after HTTP authentication and consent. */
    public function install(string $id): void
    {
        $lock = $this->store->lease('apply.lock');
        try {
            $job = $this->store->readOperation($id);
            if ($job['state'] !== 'applying' || $job['boot_id'] !== AsusUpdateStore::boot()) {
                throw new RuntimeException('invalid_state');
            }
            $identity = AsusUpdateLifecycle::identity(getmypid());
            if ($identity === null || $identity['uid'] !== 0) throw new RuntimeException('invalid_state');
            $this->store->update($id, ['identity' => $identity, 'phase' => 'validating']);
            $raw = $this->store->readFile('operations/'.$id.'/candidate.json');
            $candidate = $raw === null ? null : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($candidate) || $candidate['package_version'] !== $job['package_version']
                || !hash_equals($job['runtime_digest'], $this->preparedDigest($candidate))) {
                throw new RuntimeException('stale_revision');
            }
            if (($candidate['format'] ?? null) === 'keenetic-pair-v2') {
                require_once __DIR__.'/keenetic-pair-apply.php';
                NfqwsKeeneticPairApply::install($this->store, $id, $candidate, $lock);
                return;
            }
            $installed = $this->installed();
            $package = $candidate['package'];
            if ($installed['version'] !== $candidate['previous_version']
                || $installed['architecture'] !== $package['family']) throw new RuntimeException('stale_revision');
            $archive = $this->archive('operations/'.$id.'/package.ipk', $package['sha256'], $package['size']);
            $config = AsusUpdateStore::installed('etc/nfqws2/nfqws2.conf');
            AsusUpdateStore::noLinks($config);
            $before = hash_file('sha256', $config);
            $service = NfqwsPlatform::serviceStatus('keenetic-entware');
            if (!is_string($before) || $service['status'] !== 0) throw new RuntimeException('invalid_state');

            // Entware opkg needs its package tools on PATH even during a dry run.
            $preflight = NfqwsPlatform::run([
                '/opt/bin/busybox', 'env', 'PATH='.self::ENTWARE_PATH, 'LANG=C', 'HOME=/',
                '/opt/bin/opkg', '--noaction', 'install', $archive,
            ], 90);
            self::verifyPlan($preflight, $installed['version'], $job['package_version']);
            $this->archive('operations/'.$id.'/package.ipk', $package['sha256'], $package['size']);
            $this->store->update($id, ['phase' => 'installing']);
            $logPath = 'operations/'.$id.'/opkg.log';
            $mask = umask(0077);
            try {
                $log = fopen($this->store->path($logPath), 'xb');
            } finally {
                umask($mask);
            }
            if (!$log) throw new RuntimeException('install_failed');
            try {
                $opkg = proc_open(
                    ['/opt/bin/opkg', 'install', $archive],
                    [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log],
                    $pipes, '/', ['PATH' => self::ENTWARE_PATH, 'LANG' => 'C', 'HOME' => '/']
                );
                if (!is_resource($opkg) || proc_close($opkg) !== 0) throw new RuntimeException('install_failed');
            } finally {
                fclose($log);
            }
            $output = $this->store->readFile($logPath);
            $upgrade = 'Upgrading '.self::PACKAGE.' on root from '.$installed['version'].' to '.$job['package_version'].'...';
            $lines = $output === null ? [] : preg_split('/\R/', trim($output));
            $reported = array_values(array_filter($lines, static fn(string $line): bool =>
                !preg_match('~^Removing obsolete file /[^\x00-\x1F]+\.$~D', $line)
            ));
            if ($reported !== [$upgrade, 'Configuring '.self::PACKAGE.'.']) throw new RuntimeException('install_failed');
            $this->store->update($id, ['phase' => 'verifying']);
            $after = $this->installed();
            if ($after['version'] !== $job['package_version'] || $after['architecture'] !== $package['family']) {
                throw new RuntimeException('version_mismatch');
            }
            if (hash_file('sha256', $config) !== $before || NfqwsPlatform::serviceStatus('keenetic-entware') !== $service) {
                throw new RuntimeException('settings_changed');
            }
            $this->store->update($id, [
                'state' => 'succeeded', 'phase' => 'finished', 'installed_version' => $after['version'],
                'core_state' => $service['service'] ? 'running' : 'stopped', 'settings_verified' => true,
            ]);
        } catch (Throwable $e) {
            if ($this->store->readOperation($id)['state'] === 'applying') {
                $this->store->update($id, ['state' => 'failed', 'code' => AsusUpdatePrepare::code($e)]);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function verifyPlan(array $result, string $from, string $to): void
    {
        $upgrade = 'Upgrading '.self::PACKAGE.' on root from '.$from.' to '.$to.'...';
        $lines = array_values(array_diff($result['output'], ['']));
        if ($result['status'] !== 0 || !in_array($lines, [[$upgrade], [$upgrade, 'Configuring '.self::PACKAGE.'.']], true)) {
            throw new RuntimeException('dependency_change');
        }
    }
}
