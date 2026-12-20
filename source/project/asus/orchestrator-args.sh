nfqws_orchestrator_clear() {
    ASUS_ORCHESTRATOR_BASE_ARGS=
    ASUS_ORCHESTRATOR_PROFILE_ARGS=
    ASUS_ORCHESTRATOR_REFERENCE_ARGS=
}

# The fixed, package-owned planner emits exactly three argument lines.
nfqws_orchestrator_load() {
    local php=$1 planner=$2 config=$3 result remaining newline='
'
    nfqws_orchestrator_clear
    [ -f "$planner" ] && [ ! -L "$planner" ] || return 0
    result=$(unset REQUEST_METHOD QUERY_STRING CONTENT_TYPE CONTENT_LENGTH SCRIPT_FILENAME
        "$php" -n -d register_argc_argv=1 -q -f "$planner" -- plan "$config" 7>&- 8>&- 9>&-) || return 1
    [ -n "$result" ] || return 0
    case "$result" in
        *"$newline"*"$newline"*)
            ASUS_ORCHESTRATOR_BASE_ARGS=${result%%"$newline"*}
            remaining=${result#*"$newline"}
            ASUS_ORCHESTRATOR_PROFILE_ARGS=${remaining%%"$newline"*}
            ASUS_ORCHESTRATOR_REFERENCE_ARGS=${remaining#*"$newline"}
            ;;
        *) return 1;;
    esac
    if [ -z "$ASUS_ORCHESTRATOR_BASE_ARGS" ] || [ -z "$ASUS_ORCHESTRATOR_PROFILE_ARGS" ] || [ -z "$ASUS_ORCHESTRATOR_REFERENCE_ARGS" ]; then
        nfqws_orchestrator_clear
        return 1
    fi
    case "$ASUS_ORCHESTRATOR_REFERENCE_ARGS" in *"$newline"*) nfqws_orchestrator_clear; return 1;; esac
}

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
