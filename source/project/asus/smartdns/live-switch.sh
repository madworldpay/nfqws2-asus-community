#!/bin/sh
# Source after live-journal.sh and live-recover.sh. The caller holds the
# native and forwarding locks. The frontend callback returns the same
# opaque PID/start/config proof used by slr_hup, which revalidates it
# immediately before signaling the verified native dnsmasq.

sls_live() {
    local observed
    slr_same_engine "$old" && slr_same_engine "$candidate" &&
        observed=$(slr_frontend) && [ "$observed" = "$frontend" ] &&
        [ "$(slr_pointer "$route")" = "$1" ]
}

sls_protected() {
    sls_live "$1" && slj_record_matches "$slj_root/live-handoff" "$slj_generation"
}

sls_transaction() {
    slj_load && [ "$slj_request" = "$request" ] && [ "$slj_boot" = "$boot" ] &&
        [ "$slj_old" = "$old" ] && [ "$slj_candidate" = "$candidate" ] &&
        [ "$slj_old_pointer" = "$old_pointer" ]
}

sls_fail() { printf '%s\n' "$1";exit 1; }

# sls_switch REQUEST BOOT FRONTEND OLD_ENGINE CANDIDATE_ENGINE OLD_POINTER
# slr_probe_lan ENGINE and sls_probe_direct ENGINE use bounded UDP and
# TCP probes with resolver-specific answers. An interrupted prepared or
# switching receipt is resolved only by slr_recover. A verified receipt
# can be rechecked without signaling again. The caller runs slp_promote.
sls_switch() (
    local request=${1:-} boot=${2:-} frontend=${3:-} old=${4:-} candidate=${5:-}
    local old_pointer=${6:-} route=$slr_directory/servers.conf
    local stage=$slr_directory/.candidate-$request ledger=$slj_root/live-handoff
    local port=${candidate%%:*} staged
    [ "$#" = 6 ] && [ -n "$frontend" ] && [ "${#request}" = 32 ] || sls_fail conflict
    case "$request" in *[!a-f0-9]*) sls_fail conflict;; esac
    case "${old%%:*}:$port" in 6054:6055|6055:6054) :;; *) sls_fail conflict;; esac

    if [ -e "$ledger" ] || [ -L "$ledger" ]; then
        sls_transaction || sls_fail conflict
        case "$slj_phase" in
            prepared|switching) sls_fail recovery_required;;
            verified)
                sls_protected "$slj_candidate_pointer" && slr_probe_lan "$candidate" &&
                    slr_sync_journal && sls_protected "$slj_candidate_pointer" || sls_fail unverified
                printf '%s\n' verified
                exit 0;;
            *) sls_fail conflict;;
        esac
    fi

    sls_live "$old_pointer" || sls_fail conflict
    slr_probe_lan "$old" || sls_fail old_unhealthy
    sls_probe_direct "$candidate" || sls_fail candidate_unhealthy
    sls_live "$old_pointer" || sls_fail conflict
    [ ! -e "$stage" ] && [ ! -L "$stage" ] || sls_fail conflict
    (umask 077;set -C;printf 'server=127.0.0.1#%s\n' "$port" > "$stage") 2>/dev/null ||
        sls_fail unverified
    sls_temp_path=$stage
    sls_temp_inode=$(slj_stat -c '%d:%i' "$stage") || sls_fail unverified
    # Keep these two variables in the subshell scope for older ash EXIT
    # traps. Clean only this unpublished inode, never a replacement.
    trap 'if [ -n "${sls_temp_path:-}" ] && [ ! -L "$sls_temp_path" ] &&
        [ "$(slj_stat -c "%d:%i" "$sls_temp_path" 2>/dev/null)" = "$sls_temp_inode" ];
        then "$slj_bb" rm -f "$sls_temp_path";fi' EXIT
    "$slj_bb" chmod 644 "$stage" && slj_sync "$stage" && slj_sync "$slr_directory" ||
        sls_fail unverified
    staged=$(slr_pointer "$stage") || sls_fail conflict
    sls_live "$old_pointer" || sls_fail conflict
    slj_begin "$request" "$boot" "$old" "$candidate" "$old_pointer" "$staged" || sls_fail unverified
    sls_transaction && [ "$slj_phase" = prepared ] && [ "$slj_candidate_pointer" = "$staged" ] &&
        sls_protected "$old_pointer" || sls_fail conflict
    slj_advance "$request" prepared switching - || sls_fail unverified
    sls_transaction && [ "$slj_phase" = switching ] && [ "$slj_candidate_pointer" = "$staged" ] &&
        sls_protected "$old_pointer" && [ "$(slr_pointer "$stage")" = "$staged" ] ||
        sls_fail conflict

    "$slj_bb" mv -f "$stage" "$route" || sls_fail unverified
    sls_temp_path=
    slj_sync "$slr_directory" || sls_fail unverified
    sls_protected "$staged" || sls_fail conflict
    slr_hup "$frontend" && slr_probe_lan "$candidate" || sls_fail unverified
    sls_protected "$staged" || sls_fail conflict
    slj_advance "$request" switching verified - || sls_fail unverified
    sls_transaction && [ "$slj_phase" = verified ] && [ "$slj_candidate_pointer" = "$staged" ] &&
        sls_protected "$staged" || sls_fail conflict
    printf '%s\n' verified
)
