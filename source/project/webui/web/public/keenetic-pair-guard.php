<?php
declare(strict_types=1);

/** A lost worker cannot turn an unresolved pair replacement into an ordinary mutation. */
final class NfqwsKeeneticPairGuard
{
    public static function assertRecovered(AsusUpdateStore $store): void
    {
        // Rotation can retain a recovery directory after dropping its journal row.
        foreach (glob($store->path('operations').'/*', GLOB_ONLYDIR) as $directory) {
            $id = basename($directory);
            if (!preg_match('/^[a-f0-9]{32}$/D', $id)) continue;
            $raw = $store->readFile('operations/'.$id.'/quiesce.json');
            if ($raw === null) continue;
            $value = json_decode($raw, true);
            if (!is_array($value) || ($value['schema'] ?? null) !== 'keenetic-pair-v1') throw new RuntimeException('recovery_required');
            if (($value['schema'] ?? null) === 'keenetic-pair-v1' && ($value['phase'] ?? null) !== 'restored') {
                throw new RuntimeException('recovery_required');
            }
        }
    }
}
