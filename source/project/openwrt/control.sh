#!/bin/sh
# Root-only fixed operations used by procd and the native web platform adapter.
PATH=/usr/sbin:/usr/bin:/sbin:/bin
export PATH
NFQWS_LIB=/usr/lib/nfqws2
NFQWS_RUN=/var/run/nfqws2-native
NFQWS_BIN=/usr/bin/nfqws2
case "$1" in preflight|firewall|remove-firewall|prepare-link|retire-link)
    . /usr/lib/nfqws2/update/service-lease.sh || exit 1
    nfqws_native_update_enter core "$1" || exit 1;;
esac
. "$NFQWS_LIB/platform.sh" || exit 1
. "$NFQWS_LIB/firewall.sh" || exit 1
[ ! -f "$NFQWS_LIB/ip-health/runtime.sh" ] || . "$NFQWS_LIB/ip-health/runtime.sh" || exit 1

nfqws_write_launch() {
    local file observed=0
    case " $1 " in *' --lua-desync=community_orchestrator_reference '*) observed=1;; esac
    file=$(mktemp "$NFQWS_RUN/launch.XXXXXX") || return 1
    if ! {
        printf "NFQWS_LAUNCH_ARGS='" &&
        printf '%s' "$1" | sed "s/'/'\\\\''/g" &&
        printf "'\nNFQWS_LAUNCH_CONFIG_HASH='%s'\nNFQWS_LINK_TOKEN='%s'\nNFQWS_OBSERVE_REPLIES='%s'\n" "$2" "$3" "$observed"
    } > "$file"; then
        rm -f "$file";return 1
    fi
    mv "$file" "$NFQWS_RUN/launch.env"
}

nfqws_native_orchestrator_prepare() {
    ASUS_ORCHESTRATOR_BASE_ARGS=;ASUS_ORCHESTRATOR_PROFILE_ARGS=;ASUS_ORCHESTRATOR_REFERENCE_ARGS=
    command -v nfqws_orchestrator_load >/dev/null 2>&1 || return 0
    nfqws_orchestrator_load /usr/bin/php-cgi "$NFQWS_LIB/orchestrator-cli.php" /etc/nfqws2/nfqws2.conf || nfqws_orchestrator_clear
    if [ -n "$ASUS_ORCHESTRATOR_REFERENCE_ARGS" ] && ! nfqws_orchestrator_local4 >/dev/null; then
        nfqws_orchestrator_clear
    fi
}

nfqws_link_cli() (
    local cli="$NFQWS_LIB/smartdns/link-cli.php"
    [ -f "$cli" ] && [ ! -L "$cli" ] || exit 1
    unset REQUEST_METHOD QUERY_STRING CONTENT_TYPE CONTENT_LENGTH SCRIPT_FILENAME
    exec /usr/bin/php-cgi -n -d register_argc_argv=1 -q -f "$cli" -- "$@" 7>&- 8>&- 9>&-
)

nfqws_retire_link() {
    local token
    token=$(nfqws_link_cli token) || return 0
    case "$token" in ''|*[!0-9a-f]*) return 0;; esac
    [ "${#token}" = 32 ] || return 0
    nfqws_link_cli retire "$token" || :
}

nfqws_preflight() (
    set -f
    local args hash pid facts
    hash=$(sha256sum < /etc/nfqws2/nfqws2.conf) || exit 1
    hash=${hash%% *}
    nfqws_load_config || exit 1
    [ "$(sha256sum < /etc/nfqws2/nfqws2.conf | cut -d ' ' -f 1)" = "$hash" ] || exit 1
    [ -x "$NFQWS_BIN" ] && [ -r "$NFQWS_LIB/args.sh" ] || { echo engine_missing >&2; exit 1; }
    grep -Eq "^${USER}:[^:]*:[0-9]+:" /etc/passwd || { echo engine_user_missing >&2; exit 1; }
    NFQWS_WAN=$(nfqws_uplinks) || NFQWS_WAN=''
    # Validate capture/client settings even while the uplink is down.
    ( NFQWS_WAN=${NFQWS_WAN:-nfqws-wait}; nfqws_validate_rules ) || { echo invalid_firewall_config >&2; exit 1; }
    nfqws_flow_probe || exit 1
    local owned=0
    nfqws_firewall_owned || owned=$?
    [ "$owned" != 1 ] || { echo firewall_owner_conflict >&2; exit 1; }
    facts=$(nfqws_queue_facts "$NFQUEUE_NUM")
    case "$facts" in bound\ *)
        pid=$(nfqws_process_pid) || { echo queue_in_use >&2; exit 1; }
        [ "${facts##* }" = "$pid" ] || { echo queue_in_use >&2; exit 1; };;
    esac
    . "$NFQWS_LIB/args.sh" || exit 1
    ISP_INTERFACE=$NFQWS_WAN
    NFQWS_SMARTDNS_LINK_ARGS=
    nfqws_native_orchestrator_prepare
    args=$(_startup_args) || exit 1
    if [ "${#args}" -gt 131072 ] && [ -n "$ASUS_ORCHESTRATOR_PROFILE_ARGS" ]; then
        nfqws_orchestrator_clear
        args=$(_startup_args) || exit 1
    fi
    [ "${#args}" -le 131072 ] || { echo engine_arguments_limit >&2; exit 1; }
    set -- $args
    # The engine checks options and file access before service/firewall changes.
    if ! "$NFQWS_BIN" --dry-run "$@" > "$NFQWS_RUN/preflight.log" 2>&1; then
        [ -n "$ASUS_ORCHESTRATOR_PROFILE_ARGS" ] || { tail -n 8 "$NFQWS_RUN/preflight.log" >&2; exit 1; }
        nfqws_orchestrator_clear
        args=$(_startup_args) || exit 1
        [ "${#args}" -le 131072 ] || exit 1
        set -- $args
        "$NFQWS_BIN" --dry-run "$@" > "$NFQWS_RUN/preflight.log" 2>&1 || { tail -n 8 "$NFQWS_RUN/preflight.log" >&2; exit 1; }
    fi
    # Quote only, never interpolate a shell program from strategy text.
    nfqws_write_launch "$args" "$hash" ''
)

nfqws_prepare_link() (
    set -f
    local hash link token args
    [ -f "$NFQWS_LIB/smartdns/link-cli.php" ] || exit 0
    . "$NFQWS_RUN/launch.env" || exit 1
    hash=$(sha256sum < /etc/nfqws2/nfqws2.conf) || exit 0
    hash=${hash%% *}
    [ "$hash" = "$NFQWS_LAUNCH_CONFIG_HASH" ] || exit 0
    . "$NFQWS_RUN/config.env" || exit 0
    link=$(nfqws_link_cli prepare "$hash") || exit 0
    [ -n "$link" ] || exit 0
    token=$(nfqws_link_cli token) || token=
    case "$token" in ''|*[!0-9a-f]*) exit 0;; esac
    [ "${#token}" = 32 ] || exit 0
    . "$NFQWS_LIB/args.sh" || { nfqws_link_cli retire "$token"; exit 0; }
    ISP_INTERFACE=$(nfqws_uplinks) || ISP_INTERFACE=
    NFQWS_SMARTDNS_LINK_ARGS=$link
    ASUS_ORCHESTRATOR_BASE_ARGS=;ASUS_ORCHESTRATOR_PROFILE_ARGS=;ASUS_ORCHESTRATOR_REFERENCE_ARGS=
    if [ "${NFQWS_OBSERVE_REPLIES:-0}" = 1 ]; then
        nfqws_native_orchestrator_prepare
        [ -n "$ASUS_ORCHESTRATOR_REFERENCE_ARGS" ] || { nfqws_link_cli retire "$token"; exit 0; }
    fi
    args=$(_startup_args) || args=
    set -- $args
    if [ -z "$args" ] || [ "${#args}" -gt 131072 ] ||
        ! "$NFQWS_BIN" --dry-run "$@" > "$NFQWS_RUN/link-preflight.log" 2>&1 ||
        [ "$(sha256sum < /etc/nfqws2/nfqws2.conf | cut -d ' ' -f 1)" != "$hash" ] ||
        ! nfqws_write_launch "$args" "$hash" "$token"; then
        nfqws_link_cli retire "$token" || :
    fi
)

nfqws_capture() {
    nfqws_load_config || return 1
    NFQWS_OBSERVE_REPLIES=0
    if [ -f "$NFQWS_RUN/launch.env" ] && [ ! -L "$NFQWS_RUN/launch.env" ]; then
        . "$NFQWS_RUN/launch.env" || return 1
    fi
    if [ "${NFQWS_OBSERVE_REPLIES:-0}" = 1 ]; then
        NFQWS_ORCH_LOCAL4=$(nfqws_orchestrator_local4) || return 1
    fi
    # Kernel packages come from the running firmware's feed.
    modprobe nft_queue 2>/dev/null || return 1
    modprobe nfnetlink_queue 2>/dev/null || return 1
    [ -f /proc/sys/net/netfilter/nf_conntrack_acct ] || { echo conntrack_accounting_unavailable >&2; return 1; }
    sysctl -q -w net.netfilter.nf_conntrack_acct=1 || return 1
    NFQWS_WAN=$(nfqws_uplinks) || NFQWS_WAN=''
    if [ -z "$NFQWS_WAN" ]; then
        nfqws_firewall_stop || return 1
        printf 'waiting_uplink\n' > "$NFQWS_RUN/capture.state"
    else
        nfqws_firewall_apply || return 1
        printf 'ready\n' > "$NFQWS_RUN/capture.state"
    fi
}

nfqws_check() {
    local pid queue facts
    pid=$(nfqws_process_pid) || return 1
    queue=$(sed -n "s/^NFQUEUE_NUM='\([0-9]*\)'$/\1/p" "$NFQWS_RUN/config.env" 2>/dev/null)
    facts=$(nfqws_queue_facts "$queue")
    case "$facts" in bound\ *) [ "${facts##* }" = "$pid" ];; *) return 1;; esac
}

nfqws_diagnostics() {
    local pid=null queue=null facts state seq port lifetime=null first second evidence=false running=false uplinks='' separator='' iface capture=unknown acceleration=unknown
    pid=$(nfqws_process_pid) && running=true || pid=null
    queue=$(sed -n "s/^NFQUEUE_NUM='\([0-9]*\)'$/\1/p" "$NFQWS_RUN/config.env" 2>/dev/null)
    case "$queue" in ''|*[!0-9]*) queue=null;; esac
    if [ -r "$NFQWS_LIB/diagnostics.sh" ]; then
        . "$NFQWS_LIB/diagnostics.sh" && evidence=true
    fi
    facts=$(nfqws_queue_facts "$queue"); set -- $facts; state=$1; seq=$2; port=$3
    if [ "$running" = true ] && [ "$state" = bound ] && [ "$evidence" = true ]; then
        first=$(nfqws_diagnostic_lifetime "$port" "$pid" "$NFQWS_BIN")
        facts=$(nfqws_queue_facts "$queue"); set -- $facts; state=$1; seq=$2; port=$3
        second=$(nfqws_diagnostic_lifetime "$port" "$pid" "$NFQWS_BIN")
        [ -z "$first" ] || [ "$first" != "$second" ] || lifetime="\"$first\""
    fi
    if [ -f "$NFQWS_RUN/capture.state" ] && [ ! -L "$NFQWS_RUN/capture.state" ]; then
        capture=$(cat "$NFQWS_RUN/capture.state")
        case "$capture" in ready|waiting_uplink) ;; *) capture=unknown;; esac
    fi
    for iface in $(ISP_INTERFACE=''; nfqws_uplinks); do
        uplinks="$uplinks$separator\"$iface\""; separator=,
    done
    if nfqws_flow_probe >/dev/null 2>&1; then acceleration=$NFQWS_FLOW_STATE; fi
    printf '{"platform":"openwrt","process_running":%s,"pid":%s,"nfqueue":{"queue_number":%s,"state":"%s","sequence":%s,"port_id":%s,"lifetime":%s},"capture":"%s","uplinks":[%s],"acceleration":"%s"}\n' "$running" "$pid" "$queue" "$state" "$seq" "$port" "$lifetime" "$capture" "$uplinks" "$acceleration"
}

[ "$(id -u)" = 0 ] || { echo root_required >&2; exit 1; }
case "$1" in
    diagnostics) nfqws_diagnostics; exit $?;;
    process-pid) nfqws_process_pid; exit $?;;
    status) if nfqws_check; then echo 'nfqws2 is running'; exit 0; else echo 'nfqws2 is stopped or queue is unavailable'; exit 1; fi;;
    check) nfqws_check; exit $?;;
    network-event) nfqws_process_pid >/dev/null || exit 0; exec /etc/init.d/nfqws2-native reload;;
esac
nfqws_runtime_directory || { echo unsafe_runtime_directory >&2; exit 1; }
exec 9>"$NFQWS_RUN/control.lock"
flock -x 9 || exit 1
case "$1" in
    preflight) nfqws_preflight;;
    prepare-link) nfqws_prepare_link;;
    retire-link) nfqws_retire_link;;
    firewall) nfqws_capture;;
    remove-firewall)
        if command -v nfqws_health_stop >/dev/null 2>&1; then nfqws_health_stop || exit 1; fi
        nfqws_firewall_stop && rm -f "$NFQWS_RUN/capture.state";;
    check-started) nfqws_wait_started;;
    *) echo invalid_operation >&2; exit 1;;
esac
