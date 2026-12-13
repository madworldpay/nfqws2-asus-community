<?php
require_once __DIR__.'/rollback-application.php';
require_once AsusManualRestoreApplication::path().'/update-checkpoint.php';
require_once AsusManualRestoreApplication::path().'/update-runtime.php';

/** Local prototype. This is absent from the installed updater and has no executable entry. */
final class AsusRollbackRebind
{
    private const LIMIT = 67108864;
    private const CONTROL_LIMIT = 2097152;
    private const CONTROL_TAR_LIMIT = 4194304;
    private const STUB = "#!/bin/sh\nexit 0\n";
    private const CONTROL_MEMBERS = ['control','conffiles','preinst','postinst','prerm','postrm','md5sums','sha256sums',
        'busybox-migration-aarch64-3.10','busybox-migration-armv7-2.6','busybox-migration-armv7-3.2'];

    public function __construct(private AsusUpdateStore $store, private int $owner = 0) {}

    private static function block(): string
    {
        return str_repeat("\0", 512);
    }

    private static function octal(string $field): int
    {
        $value = trim($field, "\0 ");
        if (!preg_match('/^[0-7]{1,11}$/D', $value) || octdec($value) > self::LIMIT) {
            throw new RuntimeException('invalid_package');
        }
        return (int)octdec($value);
    }

    private static function member(string $header): array
    {
        if (strlen($header) !== 512 || substr($header, 257, 8) !== "ustar\0".'00' ||
            $header[156] !== '0' || trim(substr($header, 157, 100), "\0") !== '' ||
            trim(substr($header, 345), "\0") !== '') throw new RuntimeException('invalid_package');
        $sum = array_sum(unpack('C*', substr_replace($header, '        ', 148, 8)));
        if ($sum !== self::octal(substr($header, 148, 8))) throw new RuntimeException('invalid_package');
        $name = rtrim(substr($header, 0, 100), "\0");
        if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $name)) throw new RuntimeException('invalid_package');
        return ['name'=>$name, 'size'=>self::octal(substr($header, 124, 12)),
            'mode'=>self::octal(substr($header, 100, 8))];
    }

    private static function resize(string $header, int $size): string
    {
        $header = substr_replace($header, sprintf('%011o', $size)."\0", 124, 12);
        $header = substr_replace($header, '        ', 148, 8);
        return substr_replace($header, sprintf('%06o', array_sum(unpack('C*', $header)))."\0 ", 148, 8);
    }

    private static function padding(int $size): string
    {
        return str_repeat("\0", (512 - $size % 512) % 512);
    }

    private static function read($gzip, int $size): string
    {
        $raw = '';
        while (strlen($raw) < $size) {
            $chunk = @gzread($gzip, min(65536, $size - strlen($raw)));
            if ($chunk === false || $chunk === '') throw new RuntimeException('invalid_package');
            $raw .= $chunk;
        }
        return $raw;
    }

    private static function control(string $compressed, array $checkpoint, string $postinst): string
    {
        $raw = @gzdecode($compressed, self::CONTROL_TAR_LIMIT);
        if (!is_string($raw)) throw new RuntimeException('invalid_package');
        $seen = [];
        $result = '';
        $offset = 0;
        while ($offset + 512 <= strlen($raw)) {
            $header = substr($raw, $offset, 512);
            if ($header === self::block()) break;
            $member = self::member($header);
            $name = $member['name'];
            $size = $member['size'];
            $cap = str_starts_with($name, 'busybox-') ? 1048576 : 131072;
            $padding = self::padding($size);
            $body = $offset + 512;
            $end = $body + $size + strlen($padding);
            if (!in_array($name, self::CONTROL_MEMBERS, true) || isset($seen[$name]) || $size > $cap ||
                $end > strlen($raw) || substr($raw, $body + $size, strlen($padding)) !== $padding) {
                throw new RuntimeException('invalid_package');
            }
            $seen[$name] = true;
            $value = substr($raw, $body, $size);
            if ($name === 'control') {
                $fields = AsusUpdatePackage::fields($value);
                if (($fields['Package'] ?? null) !== 'nfqws2-asus' ||
                    ($fields['Version'] ?? null) !== $checkpoint['previous_version'] ||
                    ($fields['Architecture'] ?? null) !== $checkpoint['architecture']) {
                    throw new RuntimeException('invalid_package');
                }
            }
            if (in_array($name, ['preinst','prerm','postrm'], true) && ($member['mode'] !== 0755 || $value !== self::STUB)) {
                throw new RuntimeException('invalid_package');
            }
            if ($name === 'postinst') {
                $suffix = " '--' 'rollback-finalize' '".$checkpoint['source_operation']."'\n";
                if ($member['mode'] !== 0755 || !str_starts_with($value, "#!/bin/sh\nexec ") ||
                    !str_ends_with($value, $suffix)) throw new RuntimeException('invalid_package');
                $result .= self::resize($header, strlen($postinst)).$postinst.self::padding(strlen($postinst));
            } else {
                $result .= substr($raw, $offset, $end - $offset);
            }
            $offset = $end;
        }
        foreach (['control','preinst','postinst','prerm','postrm'] as $required) {
            if (!isset($seen[$required])) throw new RuntimeException('invalid_package');
        }
        $end = self::block().self::block();
        if (substr($raw, $offset) !== $end) throw new RuntimeException('invalid_package');
        $encoded = gzencode($result.$end, 1);
        if ($encoded === false || strlen($encoded) > self::CONTROL_LIMIT) throw new RuntimeException('invalid_package');
        return $encoded;
    }

    private function source(string $path, array $proof): void
    {
        $stat = AsusUpdateSettingsIndex::protectedFile($path, $this->owner);
        if ($stat['size'] < 1 || $stat['size'] > self::LIMIT || $stat['size'] !== $proof['size'] ||
            @file_get_contents($path, false, null, 0, 2) !== "\x1f\x8b" ||
            !hash_equals($proof['sha256'], (string)@hash_file('sha256', $path))) {
            throw new RuntimeException('invalid_package');
        }
    }

    private function rewrite(string $source, $output, array $checkpoint, string $postinst): string
    {
        $input = @gzopen($source, 'rb');
        if (!$input) throw new RuntimeException('invalid_package');
        try {
            $compressor = deflate_init(ZLIB_ENCODING_GZIP, ['level'=>1]);
            if ($compressor === false) throw new RuntimeException('insufficient_space');
            $total = 0;
            $write = static function(string $raw, int $flush = ZLIB_NO_FLUSH) use ($compressor, $output, &$total): void {
                $encoded = deflate_add($compressor, $raw, $flush);
                if ($encoded === false || $total + strlen($encoded) > self::LIMIT ||
                    fwrite($output, $encoded) !== strlen($encoded)) throw new RuntimeException('insufficient_space');
                $total += strlen($encoded);
            };
            $dataHash = hash_init('sha256');
            foreach (['debian-binary','control.tar.gz','data.tar.gz'] as $expected) {
                $header = self::read($input, 512);
                $member = self::member($header);
                $size = $member['size'];
                if ($member['name'] !== $expected || $size < 1) throw new RuntimeException('invalid_package');
                if ($expected === 'data.tar.gz') {
                    $write($header);
                    for ($left = $size; $left > 0; $left -= strlen($chunk)) {
                        $chunk = self::read($input, min(65536, $left));
                        hash_update($dataHash, $chunk);
                        $write($chunk);
                    }
                    $write(self::padding($size));
                } elseif ($expected === 'control.tar.gz') {
                    if ($size > self::CONTROL_LIMIT) throw new RuntimeException('invalid_package');
                    $updated = self::control(self::read($input, $size), $checkpoint, $postinst);
                    $write(self::resize($header, strlen($updated)).$updated.self::padding(strlen($updated)));
                } else {
                    if ($size !== 4 || self::read($input, 4) !== "2.0\n") throw new RuntimeException('invalid_package');
                    $write($header."2.0\n".self::padding(4));
                }
                $padding = self::padding($size);
                if (self::read($input, strlen($padding)) !== $padding) throw new RuntimeException('invalid_package');
            }
            $end = self::block().self::block();
            if (self::read($input, strlen($end)) !== $end || @gzread($input, 1) !== '' || !gzeof($input)) {
                throw new RuntimeException('invalid_package');
            }
            $write($end, ZLIB_FINISH);
            if (!fflush($output) || !fsync($output)) throw new RuntimeException('insufficient_space');
            return hash_final($dataHash);
        } finally {
            gzclose($input);
        }
    }

    public function stage(string $operation): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $operation)) throw new RuntimeException('invalid_request');
        $checkpoint = (new AsusUpdateCheckpoint($this->store, $this->owner))->current();
        if ($checkpoint === null) throw new RuntimeException('rollback_unavailable');
        if ($operation === $checkpoint['source_operation']) throw new RuntimeException('invalid_state');
        $lease = $this->store->lease('apply.lock');
        try {
            return $this->stageHeld($operation, $checkpoint, $lease);
        } finally {
            fclose($lease);
        }
    }

    /** Caller owns a single transaction lease through creation and publication. */
    public function stageHeld(string $operation, array $checkpoint, $lease): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $operation) || $operation === ($checkpoint['source_operation'] ?? null)) {
            throw new RuntimeException('invalid_state');
        }
        $apply = AsusUpdateSettingsIndex::protectedFile($this->store->path('apply.lock'), $this->owner);
        $held = is_resource($lease) ? fstat($lease) : false;
        if ($held === false || $held['dev'] !== $apply['dev'] || $held['ino'] !== $apply['ino']) {
            throw new RuntimeException('invalid_state');
        }
        if (!flock($lease, LOCK_EX | LOCK_NB)) throw new RuntimeException('busy');
        if ($this->store->status()['active'] !== null) throw new RuntimeException('busy');
        $raw = $this->store->readFile('last-good/current.json', 4096);
        if ($raw === null || json_decode($raw, true) !== $checkpoint) throw new RuntimeException('invalid_state');
        $relative = 'manual-restore/'.$operation;
        $directory = $this->store->path($relative);
        $parent = @lstat(dirname($directory));
        $stat = @lstat($directory);
        foreach ([$parent, $stat] as $entry) {
            if (!$entry || ($entry['mode'] & 0177777) !== 0040700 || $entry['uid'] !== $this->owner) {
                throw new RuntimeException('invalid_state');
            }
        }
        $runtime = AsusUpdateRuntime::load($directory.'/runtime', $this->owner);
        $argv = [...$runtime['argv'], '--', 'restore-finalize', $operation];
        $postinst = "#!/bin/sh\nexec ".implode(' ', array_map('escapeshellarg', $argv))."\n";
        if (strlen($postinst) > 32768) throw new RuntimeException('runtime_limit');
        $source = $this->store->path('last-good/'.$checkpoint['slot'].'/package.ipk');
        $this->source($source, $checkpoint['package']);
        $target = $this->store->path($relative.'/restore-candidate.ipk');
        if (@lstat($target) !== false) throw new RuntimeException('invalid_state');
        $tmp = $directory.'/.rebind-'.bin2hex(random_bytes(12));
        $mask = umask(0077);
        try { $output = @fopen($tmp, 'xb'); } finally { umask($mask); }
        if (!$output) throw new RuntimeException('insufficient_space');
        try {
            $data = $this->rewrite($source, $output, $checkpoint, $postinst);
            fclose($output);
            $output = null;
            $this->source($source, $checkpoint['package']);
            if (AsusUpdateRuntime::load($directory.'/runtime', $this->owner)['digest'] !== $runtime['digest']) {
                throw new RuntimeException('runtime_changed');
            }
            if ($this->store->status()['active'] !== null) throw new RuntimeException('busy');
            AsusUpdateSettingsIndex::protectedFile($tmp, $this->owner);
            $hash = hash_file('sha256', $tmp);
            if (!is_string($hash) || @lstat($target) !== false || !@rename($tmp, $target)) {
                throw new RuntimeException('insufficient_space');
            }
            return ['schema'=>1, 'source_sha256'=>$checkpoint['package']['sha256'], 'data_sha256'=>$data,
                'runtime_sha256'=>$runtime['digest'], 'artifact_sha256'=>$hash, 'installation_supported'=>false];
        } finally {
            if (is_resource($output)) fclose($output);
            if (@lstat($tmp) !== false) @unlink($tmp);
        }
    }
}
