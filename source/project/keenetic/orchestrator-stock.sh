# Preserve ordering and the existing shell argument semantics. Rewrite only
# the three verified stock paths for this daemon invocation.
nfqws_keenetic_factory_lua_args() (
    set -f
    local token result=
    for token in $1; do
        case "$token" in
            --lua-init=@/opt/etc/nfqws2/lua/zapret-lib.lua|--lua-init=@/opt/etc/nfqws2/lua/zapret-antidpi.lua|--lua-init=@/opt/etc/nfqws2/lua/zapret-auto.lua)
                token="--lua-init=@/opt/share/nfqws2-asus/factory/lua/${token##*/}";;
        esac
        result="${result:+$result }$token"
    done
    printf '%s\n' "$result"
)
