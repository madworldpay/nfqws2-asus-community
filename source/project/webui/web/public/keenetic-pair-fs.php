<?php
declare(strict_types=1);

/** Flush the private checkpoint and its directory entries before external effects. */
final class NfqwsKeeneticPairFs
{
    public static function sync(string $path): void
    {
        $stream = @fopen($path, 'r');
        if (!is_resource($stream)) throw new RuntimeException('checkpoint_unavailable');
        try {if (!fsync($stream)) throw new RuntimeException('checkpoint_unavailable');}
        finally {fclose($stream);}
    }

    public static function tree(string $root): void
    {
        $count = 0;
        $walk = function(string $path) use (&$walk, &$count): void {
            if (++$count > 20000) throw new RuntimeException('checkpoint_unavailable');
            $s = @lstat($path);if (!$s) throw new RuntimeException('checkpoint_unavailable');
            $type = $s['mode'] & 0170000;
            if ($type === 0040000) {
                $names = scandir($path);if ($names === false) throw new RuntimeException('checkpoint_unavailable');
                foreach ($names as $name) if ($name !== '.' && $name !== '..') $walk($path.'/'.$name);
                self::sync($path);
            } elseif ($type === 0100000) self::sync($path);
            elseif ($type !== 0120000) throw new RuntimeException('checkpoint_unavailable');
            // A link's own entry is flushed with its parent; never follow its target.
        };
        $walk($root);
        for ($parent = dirname($root); $parent !== '/'; $parent = dirname($parent)) self::sync($parent);
    }
}
