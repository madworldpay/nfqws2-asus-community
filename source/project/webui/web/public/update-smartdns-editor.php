<?php
require_once __DIR__.'/smartdns-store.php';
require_once __DIR__.'/update-settings-index.php';

final class AsusUpdateSmartDnsEditor
{
    private const ROOT = 'etc/nfqws-asus-web/smartdns';
    // These signed legacy readers use the same persistent draft and layout format.
    private const LEGACY_READERS = [
        'a3cddbced26bfbd87c615fd6df9779c3eaa4a808edc416521bb6abe493efb292' => [
            'bff785fd185810323e561dc49508b61942d69ca47f2276e5fe27e1687db4e7c9',
            'a7482f78624c2199db4c2e38dbf6676f4057e85522677f4adcd80525a22b32e5',
        ],
        '33861fac404cb692197b7bb19865406cda905a0fd588a090b0d6d586b7446af7' => [
            '160b8b93c1556c71952fc9b848fb6d38b28389af9358aa2cf27b5b05aac09235',
        ],
    ];

    public static function compatible(array $payload): bool
    {
        $format = $payload['share/nfqws2-asus/smartdns-editor-format'] ?? null;
        if ($format !== null) {
            return $format === ['mode'=>0644, 'size'=>2, 'sha256'=>hash('sha256', "1\n")];
        }
        $store = $payload['share/nfqws-asus-web/smartdns-store.php']['sha256'] ?? '';
        $profile = $payload['share/nfqws-asus-web/smartdns-profile.php']['sha256'] ?? '';
        return in_array($profile, self::LEGACY_READERS[$store] ?? [], true);
    }

    /** Read the current owner file without changing it or accepting portable-only fields. */
    public static function proof(string $opt, int $owner, bool $layout): ?array
    {
        $directory = (new AsusSmartDnsStore($opt.'/'.self::ROOT, $owner))->directory();
        if ($directory === null) return null;
        $path = $directory.'/'.($layout ? 'layout.json' : 'draft.json');
        clearstatcache(true, $path);
        if (@lstat($path) === false) return null;
        $before = AsusUpdateSettingsIndex::protectedFile($path, $owner);
        $limit = $layout ? AsusSmartDnsStore::LAYOUT_LIMIT : 65536;
        if ($before['size'] > $limit) throw new RuntimeException('settings_changed');
        $file = @fopen($path, 'rb');
        if (!$file) throw new RuntimeException('invalid_state');
        try {
            self::sameFile($before, fstat($file));
            $raw = stream_get_contents($file, $limit + 1);
            self::sameFile($before, fstat($file));
            self::sameFile($before, AsusUpdateSettingsIndex::protectedFile($path, $owner));
        } finally {
            fclose($file);
        }
        if (!is_string($raw) || strlen($raw) !== $before['size']) throw new RuntimeException('settings_changed');
        try {
            $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($value) || (!$layout && array_key_exists('cache_warmup_domains', $value['performance'] ?? []))) {
                throw new RuntimeException('settings_changed');
            }
            $canonical = $layout ? AsusSmartDnsStore::normalizeLayout($value) : AsusSmartDnsProfile::normalize($value);
            $encoded = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (RuntimeException | JsonException | TypeError $error) {
            throw new RuntimeException('settings_changed', 0, $error);
        }
        if ($encoded !== $raw) throw new RuntimeException('settings_changed');
        return ['mode'=>0600, 'size'=>$before['size'], 'sha256'=>hash('sha256', $raw),
            'uid'=>$owner, 'gid'=>$before['gid']];
    }

    private static function sameFile(array $expected, array|false $actual): void
    {
        foreach (['dev','ino','uid','gid','mode','nlink','size','mtime','ctime'] as $key) {
            if (!$actual || $actual[$key] !== $expected[$key]) throw new RuntimeException('settings_changed');
        }
    }
}
