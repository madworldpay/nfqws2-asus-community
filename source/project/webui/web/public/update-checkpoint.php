<?php
require_once __DIR__.'/update-rollback.php';
require_once __DIR__.'/update-smartdns-editor.php';

/**
 * Keep the verified predecessor of the latest successful ASUS update.
 *
 * This is a private archive, not an installer. A saved IPK still contains the
 * source operation's postinst and must be rebound by a future restore worker.
 * The owner index records expected files but never copies their contents.
 */
final class AsusUpdateCheckpoint
{
    private const ROOT = 'last-good';
    private const MAX_PACKAGE = 67108864;
    private const MAX_INDEX = 16777216;
    private const MAX_OPKG_MANIFEST = NfqwsUpdateSnapshotLimits::ASUS_ROLLBACK_JSON;
    private const RECOVERY_COOLDOWN = 30;
    private const FILES = [
        'package.ipk', AsusUpdateSettingsIndex::HEADER, AsusUpdateSettingsIndex::RECORDS,
        AsusUpdateSettingsIndex::STAGING, AsusUpdateSettingsIndex::STAGING_TEMP, 'opkg-snapshot.json', 'pin-receipt.json',
    ];
    private const SIGNED_FILES = ['manifest.json'=>32768,'manifest.sig'=>1024,'package.ipk'=>33554432];
    private const OPKG_FILES = ['control','conffiles','preinst','postinst','prerm','postrm','md5sums','sha256sums',
        'busybox-migration-aarch64-3.10','busybox-migration-armv7-2.6','busybox-migration-armv7-3.2'];
    private const OWNER_RECEIPTS = [
        'ark'=>'etc/nfqws-asus-web/ark-backup.json',
        'smartdns_draft'=>'etc/nfqws-asus-web/smartdns/draft.json',
        'smartdns_resume'=>'etc/nfqws-asus-web/smartdns/resume-intent.json',
    ];

    public function __construct(private AsusUpdateStore $store, private int $owner = 0) {}

    private static function version(mixed $value): int
    {
        if (!is_string($value) ||
            !preg_match('/^(?:[0-9]{1,6}\.){2}[0-9]{1,6}-asus[1-9][0-9]{0,5}\+b([1-9][0-9]{0,9})$/D', $value, $match) ||
            (float)$match[1] > 2147483647) {
            throw new RuntimeException('invalid_state');
        }
        return (int)$match[1];
    }

    private static function sha(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function proof(mixed $value, int $max, int $min = 1): bool
    {
        return is_array($value) && array_keys($value) === ['size','sha256']
            && is_int($value['size']) && $value['size'] >= $min && $value['size'] <= $max
            && self::sha($value['sha256']);
    }

    private static function validate(array $entry): void
    {
        $schema = $entry['schema'] ?? null;
        $keys = ['schema','slot','source_operation','previous_version','installed_version',
            'architecture','foreign','package','owner_index','owner_receipts'];
        if ($schema === 2) $keys[] = 'opkg_manifest';
        if ($schema === 2 && array_key_exists('pin_receipt',$entry)) $keys[] = 'pin_receipt';
        if (!in_array($schema, [1,2], true) || array_keys($entry) !== $keys ||
            !in_array($entry['slot'], ['a','b'], true) ||
            !is_string($entry['source_operation']) || !preg_match('/^[a-f0-9]{32}$/D', $entry['source_operation']) ||
            self::version($entry['previous_version']) >= self::version($entry['installed_version']) ||
            !in_array($entry['architecture'], ['all','aarch64-3.10','armv7-2.6','armv7-3.2'], true) ||
            !self::sha($entry['foreign']) || !self::proof($entry['package'], self::MAX_PACKAGE) ||
            !self::proof($entry['owner_index'], NfqwsUpdateSnapshotLimits::JSON) ||
            !is_array($entry['owner_receipts']) || array_keys($entry['owner_receipts']) !== array_keys(self::OWNER_RECEIPTS) ||
            ($schema === 2 && !self::proof($entry['opkg_manifest'], self::MAX_OPKG_MANIFEST)) ||
            (array_key_exists('pin_receipt',$entry)&&!self::sha($entry['pin_receipt']))) {
            throw new RuntimeException('invalid_state');
        }
        foreach ($entry['owner_receipts'] as $receipt) {
            if ($receipt !== null && !self::proof($receipt, 131072, 0)) throw new RuntimeException('invalid_state');
        }
    }

    private function directory(string $path): void
    {
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0177777) !== 0040700 || $stat['uid'] !== $this->owner) {
            throw new RuntimeException('invalid_state');
        }
    }

    private function unchanged(string $path, array $original, $file): void
    {
        $open = fstat($file);
        $named = AsusUpdateSettingsIndex::protectedFile($path, $this->owner);
        foreach (['dev','ino','uid','mode','nlink','size','mtime','ctime'] as $field) {
            if (!$open || $open[$field] !== $original[$field] || $named[$field] !== $original[$field]) {
                throw new RuntimeException('invalid_state');
            }
        }
    }

    /** Read or stream a bounded, exact file from a trusted generation. */
    private function digest(string $path, int $limit, $copy = null, int $minimum = 1): array
    {
        $stat = AsusUpdateSettingsIndex::protectedFile($path, $this->owner);
        if ($stat['size'] < $minimum || $stat['size'] > $limit) throw new RuntimeException('invalid_state');
        $file = @fopen($path, 'rb');
        if (!$file) throw new RuntimeException('invalid_state');
        try {
            $this->unchanged($path, $stat, $file);
            $hash = hash_init('sha256');
            $remaining = $stat['size'];
            while ($remaining > 0) {
                $chunk = fread($file, min(65536, $remaining));
                if ($chunk === false || $chunk === '') throw new RuntimeException('invalid_state');
                hash_update($hash, $chunk);
                if ($copy !== null && fwrite($copy, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('insufficient_space');
                }
                $remaining -= strlen($chunk);
            }
            if (fread($file, 1) !== '') throw new RuntimeException('invalid_state');
            $this->unchanged($path, $stat, $file);
            return ['size'=>$stat['size'],'sha256'=>hash_final($hash)];
        } finally {
            fclose($file);
        }
    }

    private static function syncDirectory(string $path): void
    {
        $directory = @fopen($path, 'rb');
        if (!$directory) throw new RuntimeException('insufficient_space');
        try {
            if (!fsync($directory)) throw new RuntimeException('insufficient_space');
        } finally {
            fclose($directory);
        }
    }

    private function removeSlot(string $slot): void
    {
        $directory = $this->store->path(self::ROOT.'/'.$slot);
        if (@lstat($directory) === false) return;
        $this->directory($directory);
        $entries = scandir($directory);
        if ($entries === false) throw new RuntimeException('invalid_state');
        $files = array_diff($entries, ['.','..']);
        if (array_diff($files, self::FILES, ['metadata','signed-source'])) throw new RuntimeException('invalid_state');
        $metadata = $directory.'/metadata';
        $hasMetadata = in_array('metadata', $files, true);
        $opkgFiles = $hasMetadata ? $this->opkgNames($metadata) : [];
        foreach ($opkgFiles as $name) AsusUpdateSettingsIndex::protectedFile($metadata.'/'.$name, $this->owner);
        $signed = $directory.'/signed-source';
        $hasSigned = in_array('signed-source', $files, true);
        $signedFiles = $hasSigned ? $this->signedNames($signed) : [];
        $files = array_diff($files, ['metadata','signed-source']);
        foreach ($files as $name) AsusUpdateSettingsIndex::protectedFile($directory.'/'.$name, $this->owner);
        foreach ($signedFiles as $name) if (!unlink($signed.'/'.$name)) throw new RuntimeException('invalid_state');
        if ($hasSigned && !rmdir($signed)) throw new RuntimeException('invalid_state');
        foreach ($opkgFiles as $name) if (!unlink($metadata.'/'.$name)) throw new RuntimeException('invalid_state');
        if ($hasMetadata && !rmdir($metadata)) throw new RuntimeException('invalid_state');
        foreach ($files as $name) if (!unlink($directory.'/'.$name)) throw new RuntimeException('invalid_state');
        if (!rmdir($directory)) throw new RuntimeException('invalid_state');
    }

    private function signedNames(string $directory): array
    {
        $this->directory($directory);
        $entries = scandir($directory);
        if ($entries === false) throw new RuntimeException('invalid_state');
        $names = array_diff($entries, ['.','..']);
        if (array_diff($names, array_keys(self::SIGNED_FILES))) throw new RuntimeException('invalid_state');
        foreach ($names as $name) AsusUpdateSettingsIndex::protectedFile($directory.'/'.$name, $this->owner);
        return $names;
    }

    private function opkgNames(string $directory): array
    {
        $this->directory($directory);
        $entries = scandir($directory);
        if ($entries === false) throw new RuntimeException('invalid_state');
        $names = array_diff($entries, ['.','..']);
        if (array_diff($names, self::OPKG_FILES)) throw new RuntimeException('invalid_state');
        return $names;
    }

    private static function metadataLimit(string $name): int
    {
        return str_starts_with($name, 'busybox-') ? 1048576 : 131072;
    }

    private function metadataProof(mixed $value): array
    {
        if (!is_array($value) || !isset($value['control']) || array_diff(array_keys($value), self::OPKG_FILES)) {
            throw new RuntimeException('rollback_metadata_unavailable');
        }
        foreach ($value as $name=>$file) {
            if (!is_array($file) || array_keys($file) !== ['mode','size','sha256','uid','gid'] ||
                !self::proof(array_intersect_key($file, ['size'=>true,'sha256'=>true]), self::metadataLimit($name), $name === 'control' ? 1 : 0) ||
                !is_int($file['mode']) || $file['mode'] < 0 || $file['mode'] > 0777 || ($file['mode'] & 0022) !== 0 ||
                $file['uid'] !== $this->owner || !is_int($file['gid']) || $file['gid'] < 0) {
                throw new RuntimeException('rollback_metadata_unavailable');
            }
        }
        return $value;
    }

    private function readOpkgManifest(string $relative): array
    {
        $raw = $this->store->readFile($relative, self::MAX_OPKG_MANIFEST);
        $manifest = $raw === null ? null : json_decode($raw, true, 32);
        if (!is_array($manifest) || ($manifest['schema'] ?? null) !== 1) {
            throw new RuntimeException('rollback_metadata_unavailable');
        }
        return [$manifest, ['size'=>strlen($raw),'sha256'=>hash('sha256', $raw)]];
    }

    /** A schema-2 pin owns its metadata independently of operation history. */
    public function pinnedMetadata(array $entry): array
    {
        self::validate($entry);
        if ($entry['schema'] !== 2) throw new RuntimeException('rollback_metadata_unavailable');
        $slot = self::ROOT.'/'.$entry['slot'];
        try {
            [$manifest, $seal] = $this->readOpkgManifest($slot.'/opkg-snapshot.json');
            $package = $manifest['package'] ?? null;
            if ($seal !== $entry['opkg_manifest'] || ($manifest['version'] ?? null) !== $entry['previous_version'] ||
                ($manifest['architecture'] ?? null) !== $entry['architecture'] || ($manifest['foreign'] ?? null) !== $entry['foreign'] ||
                !is_array($package) || array_intersect_key($package, ['size'=>true,'sha256'=>true]) !== $entry['package']) {
                throw new RuntimeException('invalid_state');
            }
            $metadata = $this->metadataProof($manifest['metadata'] ?? null);
            $relative = $slot.'/metadata';
            $directory = $this->store->path($relative);
            if (array_diff($this->opkgNames($directory), array_keys($metadata))) throw new RuntimeException('invalid_state');
            foreach ($metadata as $name=>$file) {
                if ($this->digest($directory.'/'.$name, self::metadataLimit($name), null, 0) !==
                    array_intersect_key($file, ['size'=>true,'sha256'=>true])) throw new RuntimeException('invalid_state');
            }
            return ['relative'=>$relative, 'manifest_sha256'=>$seal['sha256'], 'metadata'=>$metadata];
        } catch (RuntimeException $error) {
            throw new RuntimeException('rollback_metadata_unavailable', 0, $error);
        }
    }

    private function entry(): ?array
    {
        $root = $this->store->path(self::ROOT);
        if (@lstat($root) === false) return null;
        $this->directory($root);
        $raw = $this->store->readFile(self::ROOT.'/current.json', 4096);
        if ($raw === null) return null;
        try {
            $entry = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('invalid_state', 0, $error);
        }
        if (!is_array($entry)) throw new RuntimeException('invalid_state');
        $this->verifyEntry($entry);
        return $entry;
    }

    private function verifyEntry(array $entry): void
    {
        self::validate($entry);
        $slot = $this->store->path(self::ROOT.'/'.$entry['slot']);
        $this->directory($slot);
        if ($this->digest($slot.'/package.ipk', self::MAX_PACKAGE) !== $entry['package'] ||
            $this->digest($slot.'/'.AsusUpdateSettingsIndex::HEADER, NfqwsUpdateSnapshotLimits::JSON) !== $entry['owner_index']) {
            throw new RuntimeException('invalid_state');
        }
        $header = AsusUpdateSettingsIndex::read($slot, $this->owner);
        if ($header['bytes'] > self::MAX_INDEX) throw new RuntimeException('invalid_state');
        foreach (AsusUpdateSettingsIndex::files($slot, $header, $this->owner) as $_) {}
        if ($entry['schema'] === 2) $this->pinnedMetadata($entry);
    }

    private function requireAsus(): void
    {
        if (NfqwsPlatform::current() !== 'asus-entware') throw new RuntimeException('unsupported_runtime');
    }

    public function current(): ?array
    {
        $this->requireAsus();
        $lease = $this->store->lease('apply.lock', true);
        try {
            return $this->entry();
        } finally {
            fclose($lease);
        }
    }

    private function assertInstalled(AsusUpdatePrepare $prepare, string $version, string $architecture): array
    {
        $environment = $prepare->environment();
        AsusUpdateStore::noLinks($environment['opt'].'/lib/opkg/status');
        if ($environment['pending']) throw new RuntimeException('pending_packages');
        if ($environment['installed'] !== $version) throw new RuntimeException('version_mismatch');
        $db = AsusUpdatePackage::database($environment['status']);
        $own = $db['nfqws2-asus'];
        if (!preg_match('/^install (?:ok|user) installed$/D', $own['Status'] ?? '')) {
            throw new RuntimeException('pending_packages');
        }
        $supports = $architecture === 'all' ? $environment['family'] === 'armv7' : $environment['abi'] === $architecture;
        if (!$supports || ($own['Architecture'] ?? null) !== $architecture) {
            throw new RuntimeException('unsupported_abi');
        }
        $environment['candidate_version'] = $version;
        return $environment;
    }

    /** Validate the source and compare live owner state without running the saved installer. */
    public function preflight(AsusUpdatePrepare $prepare): array
    {
        return $this->withPreflight($prepare, static fn(array $entry): array => $entry);
    }

    /** A local preparer can keep the same exclusive apply lease until its checks and seal are complete. */
    public function withPreflight(AsusUpdatePrepare $prepare, callable $work): array
    {
        $this->requireAsus();
        $lease = $this->store->lease('apply.lock');
        try {
            $editorTarget = [];
            $verify = function () use ($prepare, &$editorTarget): array {
                return $this->preflightLocked($prepare, $editorTarget);
            };
            return $work($verify(), $lease, $verify);
        } finally {
            fclose($lease);
        }
    }

    private function preflightLocked(AsusUpdatePrepare $prepare, array &$editorTarget): array
    {
        if ($this->store->status()['active'] !== null) throw new RuntimeException('busy');
        $entry = $this->entry() ?? throw new RuntimeException('rollback_unavailable');
        $environment = $this->assertInstalled($prepare, $entry['installed_version'], $entry['architecture']);
        try {
            AsusUpdateRollback::assertForeign($environment, ['version'=>$entry['previous_version'],
                'architecture'=>$entry['architecture'],'foreign'=>$entry['foreign']]);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'rollback_failed') throw $error;
            throw new RuntimeException('dependency_change', 0, $error);
        }
        $slot = $this->store->path(self::ROOT.'/'.$entry['slot']);
        try {
            $edits = AsusUpdateSnapshot::verifyIndex($environment['opt'], $slot, $this->owner);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== 'settings_changed') throw $error;
            $layout = AsusUpdateSmartDnsEditor::proof($environment['opt'], $this->owner, layout:true);
            $edits = AsusUpdateSnapshot::verifyIndex($environment['opt'], $slot, $this->owner, $layout,
                keepOwnerLists:true);
        }
        $editorChanged = $edits['layout'];
        foreach (self::OWNER_RECEIPTS as $name=>$relative) {
            $path = $environment['opt'].'/'.$relative;
            AsusUpdateStore::noLinks($path);
            clearstatcache(true, $path);
            $actual = @lstat($path) === false ? null : $this->digest($path, 131072, null, 0);
            // A successful SmartDNS resume creates a new request ID for the same profile.
            // Preserve the live intent and compare only persistent owner settings here.
            if ($name === 'smartdns_resume' || $actual === $entry['owner_receipts'][$name]) continue;
            if ($name !== 'smartdns_draft' || $actual === null) throw new RuntimeException('settings_changed');
            $draft = AsusUpdateSmartDnsEditor::proof($environment['opt'], $this->owner, layout:false);
            if ($draft === null || $actual !== array_intersect_key($draft, ['size'=>true, 'sha256'=>true])) {
                throw new RuntimeException('settings_changed');
            }
            $editorChanged = true;
        }
        if ($editorChanged || $edits['lists']) {
            if ($this->sealedSignedSource($entry) !== true) throw new RuntimeException('settings_changed');
            $pin = $entry['pin_receipt'];
            // Rechecks reread the live files and verify custody. Reuse only the verified archive format.
            if (!isset($editorTarget[$pin])) {
                $target = AsusUpdatePackage::manualRestorePayload($slot.'/signed-source/package.ipk', $environment['opt'], $this->owner);
                $editorTarget[$pin] = ['editor'=>AsusUpdateSmartDnsEditor::compatible($target),
                    'engine'=>$target['usr/bin/nfqws2']??null];
            }
            $target = $editorTarget[$pin];
            if (($editorChanged && !$target['editor']) || ($edits['lists'] && !$this->matchingListReader($environment['opt'], $target['engine']))) {
                throw new RuntimeException('settings_changed');
            }
        }
        if ($this->store->status()['active'] !== null) throw new RuntimeException('busy');
        return $entry;
    }

    private function matchingListReader(string $opt, ?array $expected): bool
    {
        if ($expected === null) return false;
        $path = $opt.'/usr/bin/nfqws2';
        AsusUpdateStore::noLinks($path);
        clearstatcache(true, $path);
        $stat = @lstat($path);
        return $stat && $stat['uid'] === $this->owner && $stat['nlink'] === 1
            && ($stat['mode'] & 0177777) === (0100000 | $expected['mode']) && $stat['size'] === $expected['size']
            && @hash_file('sha256', $path) === $expected['sha256'];
    }

    private function copyExact(string $source, string $target, array $expected, int $limit, int $minimum = 1): void
    {
        $output = @fopen($target, 'xb');
        if (!$output) throw new RuntimeException('insufficient_space');
        try {
            if ($this->digest($source, $limit, $output, $minimum) !== $expected) {
                throw new RuntimeException('rollback_failed');
            }
            if (!fflush($output) || !fsync($output)) throw new RuntimeException('insufficient_space');
        } finally {
            fclose($output);
        }
    }

    private function settingsIndex(string $source, string $target, array $expected): array
    {
        $this->directory($source);
        $path = AsusUpdateSnapshot::indexPath($source);
        $limit = NfqwsUpdateSnapshotLimits::JSON;
        if ($this->digest($path, $limit) !== $expected) throw new RuntimeException('rollback_failed');
        if (basename($path) === AsusUpdateSettingsIndex::HEADER) {
            $header = AsusUpdateSettingsIndex::read($source, $this->owner);
        } else {
            $raw = $this->store->readFile(substr($path, strlen($this->store->path()) + 1), $limit);
            try {
                $header = json_decode($raw ?? '', true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new RuntimeException('rollback_failed', 0, $error);
            }
        }
        if (!is_array($header['package_resources'] ?? null)) throw new RuntimeException('rollback_failed');
        $written = AsusUpdateSettingsIndex::write($target, AsusUpdateSnapshot::backupFiles($source, $this->owner),
            $header['package_resources'], $this->owner);
        if ($written['bytes'] > self::MAX_INDEX) throw new RuntimeException('invalid_state');
        AsusUpdateSettingsIndex::commit($target, $this->owner);
        if ($this->digest($path, $limit) !== $expected) throw new RuntimeException('rollback_failed');
        return $this->digest($target.'/'.AsusUpdateSettingsIndex::HEADER, $limit);
    }

    private function publish(string $root, array $entry, bool &$published): void
    {
        $temporary = $this->store->path(self::ROOT.'/current.next');
        if (@lstat($temporary) !== false) {
            AsusUpdateSettingsIndex::protectedFile($temporary, $this->owner);
            if (!unlink($temporary)) throw new RuntimeException('invalid_state');
        }
        $raw = json_encode($entry, JSON_THROW_ON_ERROR);
        $mask=umask(0077);
        try {$output = @fopen($temporary, 'xb');} finally {umask($mask);}
        if (!$output) throw new RuntimeException('insufficient_space');
        try {
            if (fwrite($output, $raw) !== strlen($raw) || !fflush($output) || !fsync($output)) {
                throw new RuntimeException('insufficient_space');
            }
        } finally {
            fclose($output);
        }
        if (!rename($temporary, $root.'/current.json')) throw new RuntimeException('invalid_state');
        $published = true;
        self::syncDirectory($root);
    }

    private static function operationProof(array $job): string
    {
        return hash('sha256',json_encode(array_intersect_key($job,array_fill_keys([
            'id','boot_id','revision','runtime_digest','apply_request_id','package_version','installed_version',
        ],true)),JSON_THROW_ON_ERROR));
    }

    private static function healthy(array $job,string $state,string $phase):bool
    {
        return ($job['state']??null)===$state&&($job['phase']??null)===$phase&&
            ($job['settings_verified']??null)===true&&is_string($job['installed_version']??null)&&
            $job['installed_version']===($job['package_version']??null);
    }

    private function leaseHeld($lease):void
    {
        $path=$this->store->path('apply.lock');
        $named=AsusUpdateSettingsIndex::protectedFile($path,$this->owner);
        $held=is_resource($lease)?fstat($lease):false;
        if(!$held||$held['dev']!==$named['dev']||$held['ino']!==$named['ino']||
            !flock($lease,LOCK_EX|LOCK_NB))throw new RuntimeException('busy');
    }

    /** Stage a private inactive generation while the older signed operation still exists. */
    public function prepareForSuccess(AsusUpdatePrepare $prepare,string $id,$lease,string $key):array
    {
        $this->requireAsus();$this->leaseHeld($lease);
        $job=$this->store->readOperation($id);
        if(!self::healthy($job,'applying','verifying')||($job['boot_id']??null)!==AsusUpdateStore::boot())
            throw new RuntimeException('stale_revision');
        $staged=$this->stagePin($prepare,$job,$key);
        if($staged['receipt']===null)throw new RuntimeException('stale_revision');
        return $staged['receipt'];
    }

    private function verifySignedFiles(string $directory,?array $proof):void
    {
        $desc=$directory.'/signed-source';
        if($proof===null){
            if(@lstat($desc)!==false)throw new RuntimeException('stale_revision');
            return;
        }
        if(array_keys($proof)!==['manifest_revision','operation','files']||
            !self::sha($proof['manifest_revision'])||!is_string($proof['operation'])||
            !preg_match('/^[a-f0-9]{32}$/D',$proof['operation'])||
            !is_array($proof['files'])||array_keys($proof['files'])!==array_keys(self::SIGNED_FILES))
            throw new RuntimeException('stale_revision');
        if(count($this->signedNames($desc))!==count(self::SIGNED_FILES))throw new RuntimeException('stale_revision');
        foreach(self::SIGNED_FILES as $name=>$limit){
            if(!self::proof($proof['files'][$name],$limit)||
                $this->digest($desc.'/'.$name,$limit)!==$proof['files'][$name])throw new RuntimeException('stale_revision');
        }
    }

    /** Null denotes an explicit legacy pin, false denotes a sealed unsigned pin. */
    public function sealedSignedSource(array $entry):?bool
    {
        self::validate($entry);
        if(!isset($entry['pin_receipt']))return null;
        $relative=self::ROOT.'/'.$entry['slot'];
        try {
            $raw=$this->store->readFile($relative.'/pin-receipt.json',8192);
            if($raw===null||!hash_equals($entry['pin_receipt'],hash('sha256',$raw)))
                throw new RuntimeException('invalid_state');
            $receipt=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            unset($entry['pin_receipt']);
            if(!is_array($receipt)||($receipt['entry']??null)!==$entry||!array_key_exists('signed',$receipt))
                throw new RuntimeException('invalid_state');
            $this->verifySignedFiles($this->store->path($relative),$receipt['signed']);
        }catch(Throwable $error){throw new RuntimeException('rollback_unavailable',0,$error);}
        return $receipt['signed']!==null;
    }

    /** Publish only after the same successful operation is durable. A retry is idempotent. */
    public function publishAfterSuccess(string $id,$lease,array $prepared):array
    {
        $this->requireAsus();$this->leaseHeld($lease);
        $job=$this->store->status()['history'][0]??null;
        if(!is_array($job)||($job['id']??null)!==$id||!self::healthy($job,'succeeded','finished')||
            !AsusUpdateStore::checkpointPin($prepared))
            throw new RuntimeException('stale_revision');
        $slot=self::ROOT.'/'.$prepared['slot'];
        $raw=$this->store->readFile($slot.'/pin-receipt.json',8192);
        if($raw===null||!hash_equals($prepared['receipt_sha256'],hash('sha256',$raw)))throw new RuntimeException('stale_revision');
        $receipt=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($receipt)||array_keys($receipt)!==['schema','operation','before','entry','signed']||
            $receipt['schema']!==1||$receipt['operation']!==self::operationProof($job)||
            !is_array($receipt['entry'])||$receipt['entry']['slot']!==$prepared['slot']||
            $receipt['entry']['source_operation']!==$id)throw new RuntimeException('stale_revision');
        $entry=$receipt['entry'];$this->verifyEntry($entry);
        $this->verifySignedFiles($this->store->path($slot),$receipt['signed']);
        $entry['pin_receipt']=$prepared['receipt_sha256'];
        $current=$this->entry();
        $same=$current===$entry;
        if(!$same){
            $before=$this->store->readFile(self::ROOT.'/current.json',4096);
            if(($before===null?null:hash('sha256',$before))!==$receipt['before'])throw new RuntimeException('stale_revision');
        }

        $this->store->withRetryLock(function()use($job,$entry,$same){
            // A new prepare can reserve a journal row without apply.lock.
            // Keep the journal's durable inode stable until the pointer sync.
            if(($this->store->status()['history'][0]??null)!==$job)throw new RuntimeException('stale_revision');
            $this->publishCommitted($entry,$same);
        });
        if(!$same&&$current!==null)$this->removeSlot($current['slot']);
        return $entry;
    }

    private function publishCommitted(array $entry,bool $same=false):void
    {
        self::syncDirectory($this->store->path('operations.json'));
        self::syncDirectory($this->store->path());
        $root=$this->store->path(self::ROOT);
        if($same){
            // A previous attempt may have renamed the pointer before its sync.
            self::syncDirectory($root);
        }else{
            $published=false;
            $this->publish($root,$entry,$published);
        }
    }

    /** Bounded public-status admission. Package and settings I/O stay in the local worker. */
    private function pendingRecovery():?array
    {
        if($this->store->readFile('operations.json')===null)return null;
        $status=$this->store->status();$job=$status['history'][0]??null;
        if($status['active']!==null||!is_array($job)||!self::healthy($job,'succeeded','finished')||
            !self::sha($job['revision']??null)||!AsusUpdateStore::checkpointPin($job['checkpoint_pin']??null))return null;
        $prepared=$job['checkpoint_pin'];
        $current=$this->store->readFile(self::ROOT.'/current.json',4096);
        $old=$current===null?null:json_decode($current,true,8,JSON_THROW_ON_ERROR);
        if($current!==null){
            if(!is_array($old))return null;
            self::validate($old);
            if($old['slot']===$prepared['slot']){
                $diagnostic=$this->store->readFile('operations/'.$job['id'].'/checkpoint-pin.json',1024);
                if($diagnostic!==null&&json_decode($diagnostic,true)===['phase'=>'published','code'=>null]&&
                    ($old['pin_receipt']??null)===$prepared['receipt_sha256'])return null;
            }
        }
        $slot=self::ROOT.'/'.$prepared['slot'];
        $raw=$this->store->readFile($slot.'/pin-receipt.json',8192);
        if($raw===null||!hash_equals($prepared['receipt_sha256'],hash('sha256',$raw)))return null;
        $receipt=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($receipt)||array_keys($receipt)!==['schema','operation','before','entry','signed']||
            $receipt['schema']!==1||$receipt['operation']!==self::operationProof($job)||
            !is_array($receipt['entry'])||!is_array($receipt['signed']))return null;
        $entry=$receipt['entry'];self::validate($entry);
        if($entry['schema']!==2||isset($entry['pin_receipt'])||$entry['slot']!==$prepared['slot']||
            $entry['source_operation']!==$job['id']||$entry['installed_version']!==$job['installed_version'])return null;
        $same=$old===($entry+['pin_receipt'=>$prepared['receipt_sha256']]);
        if(!$same&&(($old['slot']??null)===$prepared['slot']||
            $receipt['before']!==($current===null?null:hash('sha256',$current))))return null;
        return ['id'=>$job['id'],'prepared'=>$prepared,'entry'=>$entry,'signed'=>$receipt['signed'],'same'=>$same];
    }

    public function queuePreparedReconciliation(callable $launch):bool
    {
        $this->requireAsus();
        if($this->store->readFile('operations.json')===null)return false;
        $dispatch=$this->store->withLock(function(){
            $pending=$this->pendingRecovery();
            if($pending===null)return null;
            $base='operations/'.$pending['id'].'/';
            try{$work=$this->store->lease($base.'work.lock');}
            catch(RuntimeException $error){if($error->getMessage()==='busy')return ['launch'=>false];throw $error;}
            try {
                $attempt=$this->recoveryAttempt($pending['id']);
                $digest=$pending['prepared']['receipt_sha256'];$boot=AsusUpdateStore::boot();$now=AsusUpdateStore::uptime();
                if(($attempt['receipt_sha256']??null)===$digest&&($attempt['done']??false)===true)return null;
                $sameBoot=($attempt['receipt_sha256']??null)===$digest&&($attempt['boot']??null)===$boot;
                $tries=$sameBoot?(int)($attempt['tries']??0):0;
                if($sameBoot&&$now<($attempt['uptime']??0)+self::RECOVERY_COOLDOWN)return ['launch'=>false];
                if($tries>=2)return null;
                $this->store->writeFile($base.'checkpoint-reconcile.json',json_encode(['receipt_sha256'=>$digest,'boot'=>$boot,'uptime'=>$now,
                    'tries'=>$tries+1,'done'=>false],JSON_THROW_ON_ERROR));
                return ['launch'=>true,'id'=>$pending['id']];
            }finally{fclose($work);}
        });
        if($dispatch===null)return false;
        if($dispatch['launch'])$launch($dispatch['id']);
        return true;
    }

    private function recoveryAttempt(string $id):?array
    {
        $raw=$this->store->readFile('operations/'.$id.'/checkpoint-reconcile.json',1024);
        if($raw===null)return null;
        $attempt=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        if(!is_array($attempt)||array_keys($attempt)!==['receipt_sha256','boot','uptime','tries','done']||
            !self::sha($attempt['receipt_sha256'])||!is_string($attempt['boot'])||
            !(is_float($attempt['uptime'])||is_int($attempt['uptime']))||!is_finite((float)$attempt['uptime'])||
            $attempt['uptime']<0||!is_int($attempt['tries'])||
            $attempt['tries']<1||$attempt['tries']>2||!is_bool($attempt['done']))throw new RuntimeException('invalid_state');
        return $attempt;
    }

    /** The detached root maintenance process can only finish a sealed pin. */
    public function reconcilePrepared(AsusUpdatePrepare $prepare,string $id):bool
    {
        $this->requireAsus();
        $pending=$this->pendingRecovery();
        if($pending===null||$pending['id']!==$id)return false;
        try{$work=$this->store->lease('operations/'.$id.'/work.lock');}
        catch(RuntimeException $error){if($error->getMessage()==='busy')return false;throw $error;}
        try {
            if($this->pendingRecovery()!==$pending)return false;
            $entry=$pending['entry'];
            try {
                $environment=$this->assertInstalled($prepare,$entry['installed_version'],$entry['architecture']);
                $directory=$this->store->path(self::ROOT.'/'.$entry['slot']);
                $stamps=$this->recoveryStamps($directory);
                $this->verifyEntry($entry);
                $this->verifySignedFiles($directory,$pending['signed']);
                AsusUpdateSnapshot::verifyIndex($environment['opt'],$directory,$this->owner);
                return $this->store->withRetryLock(function()use($prepare,$pending,$entry,$directory,$stamps){
                    // Reserve and claim of a normal update also use this
                    // journal lock. Never wait here for the apply lock.
                    if($this->pendingRecovery()!==$pending)return false;
                    $lease=$this->store->lease('apply.lock');
                    try {
                        if($this->store->readFile('manual-active.json',1024)!==null){
                            require_once __DIR__.'/update-manual-restore-guard.php';
                            (new AsusUpdateManualRestoreGuard($this->store,$this->owner))->assertIdle();
                        }
                        $this->assertInstalled($prepare,$entry['installed_version'],$entry['architecture']);
                        if($this->recoveryStamps($directory)!==$stamps)throw new RuntimeException('stale_revision');
                        $this->publishCommitted($entry+['pin_receipt'=>$pending['prepared']['receipt_sha256']],$pending['same']);
                        try{$this->store->writeFile('operations/'.$pending['id'].'/checkpoint-pin.json','{"phase":"published","code":null}');}
                        catch(Throwable $ignored){}
                        return true;
                    }finally{fclose($lease);}
                });
            }catch(RuntimeException $error){
                if(!in_array($error->getMessage(),['busy','insufficient_space','output_limit','recovery_required'],true)){
                    $this->stopRecoveryRetries($id,$pending['prepared']['receipt_sha256']);
                }
                return false;
            }
        }finally{fclose($work);}
    }

    private function recoveryStamps(string $directory):array
    {
        $names=['package.ipk','opkg-snapshot.json','pin-receipt.json',AsusUpdateSettingsIndex::HEADER,AsusUpdateSettingsIndex::RECORDS];
        foreach($this->opkgNames($directory.'/metadata') as $name)$names[]='metadata/'.$name;
        foreach($this->signedNames($directory.'/signed-source') as $name)$names[]='signed-source/'.$name;
        $keys=array_fill_keys(['dev','ino','mode','uid','gid','nlink','size','mtime','ctime'],true);
        $stamps=[];
        foreach($names as $name)$stamps[$name]=array_intersect_key(
            AsusUpdateSettingsIndex::protectedFile($directory.'/'.$name,$this->owner),$keys);
        return $stamps;
    }

    private function stopRecoveryRetries(string $id,string $digest):void
    {
        $this->store->withRetryLock(function()use($id,$digest){
            $path='operations/'.$id.'/checkpoint-reconcile.json';
            $attempt=$this->recoveryAttempt($id);
            if(($attempt['receipt_sha256']??null)!==$digest)return;
            $attempt['done']=true;
            $this->store->writeFile($path,json_encode($attempt,JSON_THROW_ON_ERROR));
        });
    }

    public function pinLatestSuccessful(AsusUpdatePrepare $prepare): array
    {
        $this->requireAsus();
        $lease = $this->store->lease('apply.lock');
        try {
            $history = $this->store->status();
            if ($history['active'] !== null) throw new RuntimeException('busy');
            $source = $history['history'][0] ?? null;
            if(!is_array($source)||!self::healthy($source,'succeeded','finished'))throw new RuntimeException('rollback_unavailable');
            $current=$this->entry();
            $inactive=($current['slot']??null)==='a'?'b':'a';
            $raw=$this->store->readFile(self::ROOT.'/'.$inactive.'/pin-receipt.json',8192);
            if($raw!==null){
                $pending=json_decode($raw,true,16);
                if(($pending['operation']??null)===self::operationProof($source)){
                    $entry=$pending['entry'];
                    $env=$this->assertInstalled($prepare,$entry['installed_version'],$entry['architecture']);
                    AsusUpdateSnapshot::verifyIndex($env['opt'],$this->store->path(self::ROOT.'/'.$inactive),$this->owner);
                    return $this->publishAfterSuccess($source['id'],$lease,['slot'=>$inactive,'receipt_sha256'=>hash('sha256',$raw)]);
                }
            }
            $staged=$this->stagePin($prepare,$source,null);
            if(!$staged['fresh'])return $staged['entry'];
            $published=false;
            try {
                $this->publish($this->store->path(self::ROOT),$staged['entry'],$published);
            } finally {
                if(!$published)$this->removeSlot($staged['entry']['slot']);
            }
            if($current!==null)$this->removeSlot($current['slot']);
            return $staged['entry'];
        } finally {
            fclose($lease);
        }
    }

    private function stagePin(AsusUpdatePrepare $prepare,array $source,?string $trustedKey):array
    {
        $automatic=$trustedKey!==null;
        $previous=$this->entry();
        $previousRaw=$this->store->readFile(self::ROOT.'/current.json',4096);
        $sourceArchive='operations/'.$source['id'].'/rollback';
        $sameSource=($previous['source_operation']??null)===$source['id'];
        if($sameSource){
            $this->assertInstalled($prepare,$previous['installed_version'],$previous['architecture']);
            if($previous['schema']===2||@lstat($this->store->path($sourceArchive.'/snapshot.json'))===false)
                return ['entry'=>$previous,'fresh'=>false,'receipt'=>null];
        }
        $operation=$this->store->path('operations/'.$source['id']);
        $this->directory($operation);
        $archive=$this->store->path($sourceArchive);
        $snapshot=AsusUpdateRollback::load($archive,$this->owner);
        [$manifest,$seal]=$this->readOpkgManifest($sourceArchive.'/snapshot.json');
        if($manifest!==$snapshot)throw new RuntimeException('rollback_metadata_unavailable');
        $metadata=$this->metadataProof($snapshot['metadata']);
        $package=array_intersect_key($snapshot['package'],['size'=>true,'sha256'=>true]);
        if($sameSource&&($previous['package']!==$package||$previous['previous_version']!==$snapshot['version']||
            $previous['architecture']!==$snapshot['architecture']||$previous['foreign']!==$snapshot['foreign']))
            throw new RuntimeException('rollback_failed');
        if(self::version($snapshot['version'])>=self::version($source['installed_version']))
            throw new RuntimeException('rollback_unavailable');
        $environment=$this->assertInstalled($prepare,$source['installed_version'],$snapshot['architecture']);
        if($snapshot['package']['size']>self::MAX_PACKAGE)throw new RuntimeException('invalid_state');
        $settings=$operation.'/quiesced-backup';
        $indexPath=AsusUpdateSnapshot::indexPath($settings);
        $indexBytes=basename($indexPath)===AsusUpdateSettingsIndex::HEADER
            ?AsusUpdateSettingsIndex::read($settings,$this->owner)['bytes']:2*$snapshot['settings']['size'];
        if($indexBytes>self::MAX_INDEX)throw new RuntimeException('invalid_state');
        if($environment['free']===false)throw new RuntimeException('insufficient_space');
        $custody=null;
        if($automatic){
            require_once __DIR__.'/update-manual-rollback-source.php';
            try {
                $custody=(new AsusManualRollbackSource($this->store,$prepare,$this->owner,$trustedKey))
                    ->retainedCustody($sourceArchive,$snapshot,$environment);
            }catch(RuntimeException $error){
                // Old or incompatible previous versions may have no eligible signed source.
                $custody=null;
            }
        }
        $metadataBytes=array_sum(array_column($metadata,'size'))+$seal['size'];
        $signedBytes=$custody===null?0:array_sum(array_column($custody['files'],'size'));
        AsusUpdatePackage::space($environment['free'],$package['size'],$indexBytes+$metadataBytes+$signedBytes+262144,0);
        $root=$this->store->directory(self::ROOT);
        self::syncDirectory($this->store->path());
        $slot=($previous['slot']??null)==='a'?'b':'a';
        $this->removeSlot($slot);
        $directory=$this->store->directory(self::ROOT.'/'.$slot);
        $mask=umask(0077);$complete=false;
        try {
            $this->copyExact($archive.'/package.ipk',$directory.'/package.ipk',$package,self::MAX_PACKAGE);
            $this->copyExact($archive.'/snapshot.json',$directory.'/opkg-snapshot.json',$seal,self::MAX_OPKG_MANIFEST);
            $opkg=$this->store->directory(self::ROOT.'/'.$slot.'/metadata');
            foreach($metadata as $name=>$file)
                $this->copyExact($archive.'/metadata/'.$name,$opkg.'/'.$name,
                    array_intersect_key($file,['size'=>true,'sha256'=>true]),self::metadataLimit($name),0);
            if($automatic){
                AsusUpdateSnapshot::writeCurrentIndex($environment['opt'],$directory,$this->owner);
                $index=$this->digest($directory.'/'.AsusUpdateSettingsIndex::HEADER,NfqwsUpdateSnapshotLimits::JSON);
            }else{
                $index=$this->settingsIndex($settings,$directory,array_intersect_key($snapshot['settings'],['size'=>true,'sha256'=>true]));
            }
            $ownerReceipts=[];
            foreach(self::OWNER_RECEIPTS as $name=>$path){
                if($automatic){
                    $live=$environment['opt'].'/'.$path;AsusUpdateStore::noLinks($live);clearstatcache(true,$live);
                    $ownerReceipts[$name]=@lstat($live)===false?null:$this->digest($live,131072,null,0);
                }else{
                    $meta=$snapshot['aux']['owners'][$path];
                    $ownerReceipts[$name]=$meta===null?null:array_intersect_key($meta,['size'=>true,'sha256'=>true]);
                }
            }
            $entry=['schema'=>2,'slot'=>$slot,'source_operation'=>$source['id'],
                'previous_version'=>$snapshot['version'],'installed_version'=>$source['installed_version'],
                'architecture'=>$snapshot['architecture'],'foreign'=>$snapshot['foreign'],
                'package'=>$package,'owner_index'=>$index,'owner_receipts'=>$ownerReceipts,'opkg_manifest'=>$seal];
            $this->pinnedMetadata($entry);
            if($custody!==null){
                $signed=$this->store->directory(self::ROOT.'/'.$slot.'/signed-source');
                $signedOrigin=$this->store->path($custody['relative']);
                foreach(self::SIGNED_FILES as $name=>$limit)
                    $this->copyExact($signedOrigin.'/'.$name,$signed.'/'.$name,$custody['files'][$name],$limit);
                self::syncDirectory($signed);
            }
            $receipt=null;
            if($automatic){
                $signedProof=$custody===null?null:['manifest_revision'=>$custody['manifest_revision'],
                    'operation'=>basename($custody['relative']),'files'=>$custody['files']];
                $record=['schema'=>1,'operation'=>self::operationProof($source),
                    'before'=>$previousRaw===null?null:hash('sha256',$previousRaw),'entry'=>$entry,'signed'=>$signedProof];
                $raw=json_encode($record,JSON_THROW_ON_ERROR);
                // This slot is private and unreachable until the pointer moves.
                // A fixed file leaves any partial write safely prunable.
                $file=@fopen($directory.'/pin-receipt.json','xb');
                if(!$file)throw new RuntimeException('insufficient_space');
                try{
                    if(fwrite($file,$raw)!==strlen($raw)||!fflush($file)||!fsync($file))
                        throw new RuntimeException('insufficient_space');
                }finally{fclose($file);}
                $receipt=['slot'=>$slot,'receipt_sha256'=>hash('sha256',$raw)];
            }
            self::syncDirectory($opkg);
            self::syncDirectory($directory);
            self::syncDirectory($root);
            $complete=true;
            return ['entry'=>$entry,'fresh'=>true,'receipt'=>$receipt];
        } finally {
            umask($mask);
            if(!$complete)$this->removeSlot($slot);
        }
    }
}
