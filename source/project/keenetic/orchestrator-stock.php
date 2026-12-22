<?php
declare(strict_types=1);

/** A router upgraded from zapret2 1.0.8 may still have the original unpacked
 * Lua. Use the current packaged Lua only for an active orchestrator launch. */
final class NfqwsKeeneticOrchestratorStock
{
    private const LEGACY = [
        'zapret-antidpi.lua'=>'ff6165a12d37915a98caef6462fe5bdd0138e567e447d1f65e33b5bb4e398424',
        'zapret-auto.lua'=>'030eb5e592438f47bc22d8f425f000f193649f80078aaebeb4e2f91622e9f4c6',
        'zapret-lib.lua'=>'79046853613128d8fcba19921a90ec91187f877ead6b893b155c1d7f7804e74e',
    ];

    private const LEGACY_ORCHESTRATOR = 'b5ce3832fac588ac58f7f041e924d0ba485d743b48a3efede627667e21ca7cf7';

    /** The unpacked helper from the previous release is retained on upgrade.
     * An orchestrator run must use the exact current packaged implementation. */
    public static function orchestratorLua(string $active, string $factory, string $expected, callable $digest): string
    {
        if($digest($factory)!==$expected)throw new RuntimeException('incompatible_lua');
        $current=$digest($active);
        if($current===$expected)return $active;
        if($current===self::LEGACY_ORCHESTRATOR)return $factory;
        throw new RuntimeException('incompatible_lua');
    }

    public static function needsFactory(array $stock, callable $digest): bool
    {
        if(array_keys($stock)!==array_keys(self::LEGACY))throw new RuntimeException('incompatible_lua');
        $fallback=false;
        foreach($stock as $name=>$expected){
            $actual=$digest('/opt/etc/nfqws2/lua/'.$name);
            if($actual===$expected)continue;
            if($actual!==self::LEGACY[$name])throw new RuntimeException('incompatible_lua');
            $fallback=true;
        }
        if($fallback){
            foreach($stock as $name=>$expected){
                if($digest('/opt/share/nfqws2-asus/factory/lua/'.$name)!==$expected)
                    throw new RuntimeException('incompatible_lua');
            }
        }
        return $fallback;
    }
}
