<?php
declare(strict_types=1);
require_once __DIR__.'/update-manifest.php';

/** Select one companion IPK from the release's signed Keenetic checksum list. */
final class NfqwsKeeneticUpdateRelease
{
    private const VERSION = '1\.3\.3\+b([1-9][0-9]{0,8})-([1-9][0-9]{0,8})';
    private const ARCHITECTURES = ['aarch64-3.10', 'mips-3.4', 'mipsel-3.4'];

    public static function supportsPairs(string $installed): bool
    {
        return $installed === '1.3.3+b111-3'
            || preg_match('/^1\.4\.2\+b[1-9][0-9]{0,8}-[1-9][0-9]{0,8}$/D', $installed) === 1;
    }

    /** The initial migration can roll back only to its signed Build110 core and bridge panel. */
    public static function rollbackPair(string $pairs, string $pairSignature, string $sums,
        string $sumSignature, string $key, string $arch, string $installed, string $installedCore): array
    {
        if ($installed !== '1.3.3+b111-3' || $installedCore !== '1.3.3+community108-1'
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
        if (!self::supportsPairs($installed)
            || !preg_match('/^(1\.3\.3|1\.4\.2)\+b([1-9][0-9]{0,8})-([1-9][0-9]{0,8})$/D', $installed, $previous)) {
            throw new RuntimeException('unsupported_version');
        }
        if ($installed === '1.3.3+b111-3') {
            if ($installedCore !== '1.3.3+community108-1') throw new RuntimeException('unsupported_version');
            $previousCore = [108, 1];
        } else {
            if (!preg_match('/^1\.4\.2\+community([1-9][0-9]{0,8})-([1-9][0-9]{0,8})$/D', $installedCore, $core)
                || $core[1] !== $previous[2] || (int)$previous[2] < 111) {
                throw new RuntimeException('unsupported_version');
            }
            $previousCore = [(int)$core[1], (int)$core[2]];
        }
        if ($pairs === '' || strlen($pairs) > 4096 || !str_ends_with($pairs, "\n")) {
            throw new RuntimeException('invalid_manifest');
        }
        AsusPackageManifest::verifySignature($pairs, base64_encode($signature), $publicKey);
        $rows = explode("\n", substr($pairs, 0, -1));
        if (count($rows) !== count(self::ARCHITECTURES)) throw new RuntimeException('invalid_manifest');
        $selected = [];
        $versions = null;
        $target = null;
        $coreTarget = null;
        foreach ($rows as $row) {
            $fields = explode("\t", $row);
            if (count($fields) !== 5) throw new RuntimeException('invalid_manifest');
            [$family, $coreVersion, $coreHash, $panelVersion, $panelHash] = $fields;
            if (!in_array($family, self::ARCHITECTURES, true) || isset($selected[$family])
                || !preg_match('/^1\.4\.2\+community([1-9][0-9]{0,8})-([1-9][0-9]{0,8})$/D', $coreVersion, $core)
                || !preg_match('/^1\.4\.2\+b([1-9][0-9]{0,8})-([1-9][0-9]{0,8})$/D', $panelVersion, $panel)
                || $core[1] !== $panel[1]
                || !preg_match('/^[a-f0-9]{64}$/D', $coreHash) || !preg_match('/^[a-f0-9]{64}$/D', $panelHash)
                || $coreHash === $panelHash
                || ($versions !== null && $versions !== [$coreVersion, $panelVersion])) {
                throw new RuntimeException('invalid_manifest');
            }
            $versions = [$coreVersion, $panelVersion];
            $target = [(int)$panel[1], (int)$panel[2]];
            $coreTarget = [(int)$core[1], (int)$core[2]];
            if ($target < [111, 4] || $coreTarget < [111, 1]) throw new RuntimeException('invalid_manifest');
            $selected[$family] = [
                'core_package' => ['family' => $family,
                    'filename' => 'nfqws2-keenetic_'.$coreVersion.'_'.$family.'.ipk', 'sha256' => $coreHash],
                'package' => ['family' => $family,
                    'filename' => 'nfqws2-keenetic-community_'.$panelVersion.'_'.$family.'.ipk', 'sha256' => $panelHash],
            ];
        }
        $previousTarget = [(int)$previous[2], (int)$previous[3]];
        if ($target < $previousTarget || $coreTarget < $previousCore) throw new RuntimeException('invalid_manifest');
        if ($installed === $versions[1]) {
            if ($installedCore !== $versions[0]) throw new RuntimeException('unsupported_version');
            return null;
        }
        if ($target === $previousTarget) throw new RuntimeException('invalid_manifest');
        return $selected[$arch] + [
            'format' => 'keenetic-pair-v2',
            'revision' => hash('sha256', $pairs),
            'package_version' => $versions[1],
            'core_version' => $versions[0],
            'previous_version' => $installed,
            'previous_core_version' => $installedCore,
            'build' => $target[0],
        ];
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
