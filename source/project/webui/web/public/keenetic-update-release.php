<?php
declare(strict_types=1);
require_once __DIR__.'/update-manifest.php';

/** Select the signed Keenetic update and its exact predecessor. */
final class NfqwsKeeneticUpdateRelease
{
    private const VERSION = '1\.3\.3\+b([1-9][0-9]{0,8})-([1-9][0-9]{0,8})';
    private const BRIDGE = '1.3.3+b111-3';
    private const STOCK_PART = '(?:0|[1-9][0-9]{0,5})';
    private const STOCK = '('.self::STOCK_PART.'(?:\.'.self::STOCK_PART.'){2})';
    private const GENERATION = '([1-9][0-9]{0,8})-([1-9][0-9]{0,8})';
    private const ARCHITECTURES = ['aarch64-3.10', 'mips-3.4', 'mipsel-3.4'];

    public static function supportsPairs(string $installed): bool
    {
        return $installed === self::BRIDGE || self::isModern($installed);
    }

    public static function isModern(string $installed): bool
    {
        return self::modernVersion($installed, 'b') !== null;
    }

    private static function modernVersion(string $version, string $suffix): ?array
    {
        if (strlen($version) > 40 || !preg_match('/^'.self::STOCK.'\+'.$suffix.self::GENERATION.'$/D', $version, $parts)) {
            return null;
        }
        $stock = $parts[1];
        if ($stock !== '1.4.2' && version_compare($stock, '1.5.2', '<')) return null;
        return ['stock' => $stock, 'order' => [(int)$parts[2], (int)$parts[3]]];
    }

    private static function modernOrder(string $version, string $binary): ?array
    {
        $panel = self::modernVersion($version, 'b');
        $core = self::modernVersion($binary, 'community');
        if ($panel === null || $core === null || $panel['stock'] !== $core['stock']) return null;
        $stock = $panel['stock'];
        $first = $stock === '1.4.2' ? 111 : 112;
        $panelOrder = $panel['order'];
        $coreOrder = $core['order'];
        if ($panelOrder < [$first, 4] || $coreOrder < [$first, 1] || $coreOrder[0] > $panelOrder[0]
            || ($stock === '1.4.2' && $coreOrder[0] !== $panelOrder[0])) return null;
        return ['stock' => $stock, 'panel_order' => $panelOrder, 'core_order' => $coreOrder];
    }

    /** The bridge requires two signed sources; a modern release signs both archives together. */
    public static function rollbackPair(string $pairs, string $pairSignature, string $sums,
        string $sumSignature, string $key, string $arch, string $installed, string $installedCore): array
    {
        if (self::isModern($installed)) {
            if (!in_array($arch, self::ARCHITECTURES, true)) throw new RuntimeException('rollback_unavailable');
            $release = self::signedModernPairs($pairs, $pairSignature, $key);
            if ($release['versions'] !== [$installedCore, $installed]) throw new RuntimeException('rollback_unavailable');
            $previous = $release['selected'][$arch];
            return ['rollback_core' => $previous['core_package'], 'rollback_panel' => $previous['package'],
                'rollback_revision' => hash('sha256', $pairs)];
        }
        if ($installed !== self::BRIDGE || $installedCore !== '1.3.3+community108-1'
            || !in_array($arch, self::ARCHITECTURES, true) || strlen($pairs) > 4096
            || !str_ends_with($pairs, "\n")) throw new RuntimeException('rollback_unavailable');
        AsusPackageManifest::verifySignature($pairs, base64_encode($pairSignature), $key);
        $rows = explode("\n", substr($pairs, 0, -1));$cores = [];
        if (count($rows) !== 3) throw new RuntimeException('rollback_unavailable');
        foreach ($rows as $row) {
            $fields = explode("\t", $row);
            if (count($fields) !== 5) throw new RuntimeException('rollback_unavailable');
            [$family, $core, $hash, $panel, $panelHash] = $fields;
            if (!in_array($family, self::ARCHITECTURES, true) || isset($cores[$family])
                || $core !== $installedCore || $panel !== '1.3.3+b110-3'
                || !preg_match('/^[a-f0-9]{64}$/D', $hash) || !preg_match('/^[a-f0-9]{64}$/D', $panelHash)) {
                throw new RuntimeException('rollback_unavailable');
            }
            $cores[$family] = ['family' => $family,
                'filename' => 'nfqws2-keenetic_'.$core.'_'.$family.'.ipk', 'sha256' => $hash];
        }
        $bridge = self::candidate($sums, $sumSignature, $key, $arch, '1.3.3+b110-3');
        if ($bridge === null || $bridge['package_version'] !== $installed) throw new RuntimeException('rollback_unavailable');
        return ['rollback_core' => $cores[$arch], 'rollback_panel' => $bridge['package'],
            'rollback_revision' => hash('sha256', $pairs."\0".$sums)];
    }

    /** A separate signed TSV never changes the legacy three-panel contract. */
    public static function pairCandidate(
        string $pairs,
        string $signature,
        string $publicKey,
        string $arch,
        string $installed,
        string $installedCore
    ): ?array {
        if (!in_array($arch, self::ARCHITECTURES, true)) throw new RuntimeException('unsupported_abi');
        if ($installed === self::BRIDGE) {
            if ($installedCore !== '1.3.3+community108-1') throw new RuntimeException('unsupported_version');
            $previous = ['stock' => '1.3.3', 'panel_order' => [111, 3], 'core_order' => [108, 1]];
        } else {
            $previous = self::modernOrder($installed, $installedCore);
            if ($previous === null) throw new RuntimeException('unsupported_version');
        }
        $release = self::signedModernPairs($pairs, $signature, $publicKey);
        $target = $release['panel_order'];
        if ($arch === 'mips-3.4' && $target[0] > 128) return null;
        $versions = $release['versions'];
        if ($target < $previous['panel_order'] || $release['core_order'] < $previous['core_order']
            || version_compare($release['stock'], $previous['stock'], '<')) throw new RuntimeException('invalid_manifest');
        if ($installed === $versions[1]) {
            if ($installedCore !== $versions[0]) throw new RuntimeException('unsupported_version');
            return null;
        }
        if ($target === $previous['panel_order']) throw new RuntimeException('invalid_manifest');
        return $release['selected'][$arch] + [
            'format' => 'keenetic-pair-v2',
            'revision' => hash('sha256', $pairs),
            'package_version' => $versions[1],
            'core_version' => $versions[0],
            'previous_version' => $installed,
            'previous_core_version' => $installedCore,
            'build' => $target[0],
        ];
    }

    private static function signedModernPairs(string $pairs, string $signature, string $publicKey): array
    {
        if ($pairs === '' || strlen($pairs) > 4096 || !str_ends_with($pairs, "\n")) {
            throw new RuntimeException('invalid_manifest');
        }
        AsusPackageManifest::verifySignature($pairs, base64_encode($signature), $publicKey);
        $rows = explode("\n", substr($pairs, 0, -1));
        if (count($rows) !== count(self::ARCHITECTURES)) throw new RuntimeException('invalid_manifest');
        $selected = [];
        $versions = null;
        $order = null;
        foreach ($rows as $row) {
            $fields = explode("\t", $row);
            if (count($fields) !== 5) throw new RuntimeException('invalid_manifest');
            [$family, $coreVersion, $coreHash, $panelVersion, $panelHash] = $fields;
            if (!in_array($family, self::ARCHITECTURES, true) || isset($selected[$family])
                || !preg_match('/^[a-f0-9]{64}$/D', $coreHash) || !preg_match('/^[a-f0-9]{64}$/D', $panelHash)
                || $coreHash === $panelHash
                || ($versions !== null && $versions !== [$coreVersion, $panelVersion])) {
                throw new RuntimeException('invalid_manifest');
            }
            $versions = [$coreVersion, $panelVersion];
            $order ??= self::modernOrder($panelVersion, $coreVersion);
            if ($order === null) throw new RuntimeException('invalid_manifest');
            $selected[$family] = [
                'core_package' => ['family' => $family,
                    'filename' => 'nfqws2-keenetic_'.$coreVersion.'_'.$family.'.ipk', 'sha256' => $coreHash],
                'package' => ['family' => $family,
                    'filename' => 'nfqws2-keenetic-community_'.$panelVersion.'_'.$family.'.ipk', 'sha256' => $panelHash],
            ];
        }
        return ['selected' => $selected, 'versions' => $versions] + $order;
    }

    public static function candidate(
        string $sums,
        string $signature,
        string $publicKey,
        string $arch,
        string $installed
    ): ?array {
        if (!in_array($arch, self::ARCHITECTURES, true)) {
            throw new RuntimeException('unsupported_abi');
        }
        if (!preg_match('/^'.self::VERSION.'$/D', $installed, $previous)) {
            throw new RuntimeException('unsupported_version');
        }
        if ($sums === '' || strlen($sums) > 1024) {
            throw new RuntimeException('invalid_manifest');
        }
        AsusPackageManifest::verifySignature($sums, base64_encode($signature), $publicKey);

        $packages = [];
        $version = null;
        $target = null;
        foreach (explode("\n", rtrim($sums, "\n")) as $line) {
            $pattern = '~^([a-f0-9]{64})  (nfqws2-keenetic-community_('.self::VERSION.')_([a-z0-9.-]+)\.ipk)$~D';
            if (!preg_match($pattern, $line, $match)
                || !in_array($match[6], self::ARCHITECTURES, true)
                || isset($packages[$match[6]])
                || ($version !== null && $version !== $match[3])) {
                throw new RuntimeException('invalid_manifest');
            }
            $version = $match[3];
            $target = [(int)$match[4], (int)$match[5]];
            $packages[$match[6]] = [
                'family' => $match[6],
                'filename' => $match[2],
                'sha256' => $match[1],
            ];
        }
        if (count($packages) !== count(self::ARCHITECTURES)) {
            throw new RuntimeException('invalid_manifest');
        }
        if ($target <= [(int)$previous[1], (int)$previous[2]]) return null;
        return [
            'revision' => hash('sha256', $sums),
            'package_version' => $version,
            'build' => $target[0],
            'package' => $packages[$arch],
        ];
    }
}
