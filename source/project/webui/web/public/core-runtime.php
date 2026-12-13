<?php
declare(strict_types=1);

require_once __DIR__.'/platform.php';

/** One read-only binary resolver for the ASUS service and its observers. */
final class AsusCoreRuntime
{
    private const FACTORY = '/opt/usr/bin/nfqws2';
    private const MARKER = '/opt/share/nfqws2-asus/core-compatibility.json';

    public static function binary(): string
    {
        $profile = NfqwsPlatform::current();
        if ($profile === 'openwrt') return '/usr/bin/nfqws2';
        $selection = self::selection();
        if ($selection === null) return self::FACTORY;
        $path = $selection->executable();
        return $path === realpath(self::FACTORY) ? self::FACTORY : $path;
    }

    public static function selection(?Closure $serviceLease=null): ?AsusCoreSelection
    {
        if (NfqwsPlatform::current() !== 'asus-entware' || PHP_INT_SIZE !== 8 || php_uname('m') !== 'aarch64') return null;
        clearstatcache(true, self::MARKER);
        if (@lstat(self::MARKER) === false) return null;

        require_once __DIR__.'/share-read.php';
        require_once __DIR__.'/update-manifest.php';
        $physical = realpath('/opt');
        if ($physical === false) throw new RuntimeException('invalid_core_environment');
        $reader = new AsusShareRead(0, $physical, '/opt');
        $share = $physical.'/share/nfqws2-asus';
        $raw = self::protectedBytes($reader, $share.'/core-compatibility.json', 1024);
        $pin = AsusSupportSchema::decode($raw, 1024, 'invalid_core_compatibility');
        if (!$pin instanceof stdClass ||
            array_diff(array_keys((array)$pin), ['schema','family','compatibility','factory_sha256']) ||
            count((array)$pin) !== 4 || ($pin->schema ?? null) !== 1 || ($pin->family ?? null) !== 'aarch64-3.10' ||
            !self::validHash($pin->compatibility ?? null) || !self::validHash($pin->factory_sha256 ?? null)) {
            throw new RuntimeException('invalid_core_compatibility');
        }
        $library = $physical.'/lib/nfqws2-asus/core-selection.php';
        self::protectedBytes($reader, $library, 32768);
        require_once $library;
        $key = self::protectedBytes($reader, $share.'/update-release-key.pem', 4096);
        return new AsusCoreSelection(null, '/opt', $key, $pin->compatibility, $pin->factory_sha256, $serviceLease);
    }

    public static function transitionJournal(): ?AsusCoreTransitionJournal
    {
        if (NfqwsPlatform::current() !== 'asus-entware' || PHP_INT_SIZE !== 8 || php_uname('m') !== 'aarch64') return null;
        $physical = realpath('/opt');
        if ($physical === false || $physical === '/') throw new RuntimeException('invalid_core_environment');
        $root = $physical.'/var/lib/nfqws2-asus/core';
        clearstatcache(true, $root);
        if (@lstat($root) === false) return null;
        require_once __DIR__.'/share-read.php';
        $library = $physical.'/lib/nfqws2-asus/core-transition-journal.php';
        self::protectedBytes(new AsusShareRead(0, $physical, '/opt'), $library, 32768);
        require_once $library;
        return new AsusCoreTransitionJournal($root);
    }

    public static function hasPendingTransition(): bool
    {
        return self::transitionJournal()?->read() !== null;
    }

    public static function isComponentPath(string $path): bool
    {
        $physical = realpath('/opt');
        if ($physical === false || $physical === '/') return false;
        $prefix = preg_quote($physical.'/var/lib/nfqws2-asus/core/objects/', '~');
        return preg_match('~\A'.$prefix.'[a-f0-9]{64}/nfqws2\z~', $path) === 1;
    }

    private static function protectedBytes(AsusShareRead $reader, string $path, int $max): string
    {
        $stat = $reader->stat($path);
        if (!$stat || $stat['uid'] !== 0 || $stat['gid'] !== 0 || ($stat['mode'] & 07777) !== 0644) {
            throw new RuntimeException('unsafe_core_path');
        }
        return $reader->bytes($path, $max);
    }

    private static function validHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }
}
