<?php
/** Byte budgets for owner settings, history and the protected backup index. */
final class NfqwsUpdateSnapshotLimits
{
    public const BYTES=67108864;
    public const JSON=2097152;

    // The complete installed ASUS package can exceed 512 owned files.
    public const ASUS_ROLLBACK_PAYLOAD_FILES=768;

    // Combined payload, migration, quarantine, metadata and private files.
    // The cleanup index also has its own byte limit.
    public const ASUS_ROLLBACK_INDEX_FILES=4*512+32;

    // Applies only to the closed ASUS rollback inventories. Up to 768
    // package files, 512 migration files and 1000 history seals can
    // exceed 128 KiB even when all individual paths and counts are valid.
    public const ASUS_ROLLBACK_JSON = 2097152;
}
