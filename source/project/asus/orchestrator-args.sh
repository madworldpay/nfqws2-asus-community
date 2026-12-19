# Add an observation before the original Lua instances of each reference
# profile. Restore the engine's per-profile defaults immediately afterward.
asus_orchestrator_reference_args() (
    set -f
    local profiles="$1" tail="$2" result= profile= instrument=0 automatic=0 template=0 token
    local observer='--in-range=a --out-range=a --payload=all --lua-desync=community_orchestrator_reference --in-range=x --out-range=a --payload=all'
    for token in $profiles; do
        case "$token" in
            --new|--new=*)
                if [ "$instrument" = 1 ] && [ "$automatic" = 0 ] && [ "$template" = 0 ]; then result="$result $observer"; fi
                result="$result $profile $token";profile=;instrument=0;automatic=0;template=0
                ;;
            *)
                profile="$profile $token"
                case "$token" in
                    --lua-desync=community_orchestrator:*) automatic=1 ;;
                    --template|--template=*) template=1 ;;
                    --filter-*|--hostlist*|--ipset*|--lua-desync=*|--import=*) instrument=1 ;;
                esac
                ;;
        esac
    done
    if [ "$instrument" = 1 ] && [ "$automatic" = 0 ] && [ "$template" = 0 ]; then result="$result $observer"; fi
    result="$result $profile"
    # Keep unmatched selected domains observable without changing the saved
    # profiles, including configurations that explicitly pass traffic.
    if [ -n "$profile" ]; then result="$result --new"; fi
    printf '%s %s\n' "$result" "$tail"
)
