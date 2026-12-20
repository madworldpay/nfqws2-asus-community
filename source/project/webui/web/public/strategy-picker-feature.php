<?php

/** Only a signed package that includes the platform strategy tools may enable them. */
function nfqwsStrategyPickerAvailable(): bool
{
    NfqwsPlatform::settings();
    $directory = @lstat(__DIR__);
    if (!$directory || $directory['uid'] !== 0 || ($directory['mode'] & 0022) !== 0) return false;

    $path = __DIR__.'/strategy-picker-build';
    $marker = @lstat($path);
    if (!$marker || ($marker['mode'] & 0170000) !== 0100000 || ($marker['mode'] & 0022) !== 0 ||
        $marker['uid'] !== 0 || $marker['nlink'] !== 1 || $marker['size'] !== 6) return false;

    return @file_get_contents($path, false, null, 0, 7) === "local\n";
}
