<?php
declare(strict_types=1);

require_once __DIR__.'/panel-static.php';

/**
 * Admit a static closure only when its receipt is signed and compatible
 * with the installed backend. The caller supplies the pinned release key.
 */
final class AsusStaticPanelAdmission
{
    public static function verify(
        string $manifest,
        string $signature,
        string $trustedKey,
        string $backendPin,
        array $payloadNames,
        callable $openPayload,
    ): string {
        $files = AsusStaticPanel::manifestFiles($manifest, $backendPin);
        if ($files === null) {
            throw new RuntimeException('invalid_panel_manifest');
        }
        AsusPackageManifest::verifySignature($manifest, $signature, $trustedKey);

        $expectedNames = array_keys($files);
        sort($expectedNames, SORT_STRING);
        sort($payloadNames, SORT_STRING);
        if ($expectedNames !== $payloadNames) {
            throw new RuntimeException('invalid_panel_payload');
        }
        foreach ($files as $name => $pin) {
            $file = $openPayload($name);
            if (!is_resource($file)) {
                throw new RuntimeException('invalid_panel_payload');
            }
            try {
                $hash = hash_init('sha256');
                $size = hash_update_stream($hash, $file, $pin->size + 1);
                if ($size !== $pin->size || !hash_equals($pin->sha256, hash_final($hash))) {
                    throw new RuntimeException('invalid_panel_payload');
                }
            } finally {
                fclose($file);
            }
        }
        return hash('sha256', $manifest);
    }
}
