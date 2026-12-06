#!/bin/sh
# The guardian holds the native state and forwarding locks. The frontend and
# original runtime request come from the already claimed handoff context.

slt_route_matches() {
    local slt_port slt_pid slt_ticks slt_dev slt_inode slt_hash slt_profile
    IFS=: read -r slt_port slt_pid slt_ticks slt_dev slt_inode slt_hash slt_profile <<EOF
$slt_engine
EOF
    sd_state_load && [ "$sd_schema:$sd_phase:$sd_request_id:$sd_boot_id" = "2:confirmed:$slt_guard:$slt_boot" ] &&
        [ "$sd_runtime_request_id:$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_profile_hash" = \
            "$slt_runtime:$slt_port:$slt_pid:$slt_ticks:$slt_profile" ] &&
        [ "$sd_runtime_pointer" = "$slt_pointer" ] &&
        [ "$(slr_frontend)" = "$slt_frontend" ] &&
        [ "$(slr_pointer "$slr_directory/servers.conf")" = "$slt_pointer" ] &&
        [ "$(slr_engine "$slt_engine")" = "$slt_engine" ] &&
        slj_record_matches "$slj_root/live-handoff" "$slj_generation"
}

slt_result_matches() {
    [ "$2" = "$(slj_stamp "$1" 1024)" ] &&
        printf '%s\n' "$slt_receipt" | "$slj_bb" cmp -s "$1" - &&
        [ "$2" = "$(slj_stamp "$1" 1024)" ]
}

# slt_publish REQUEST BOOT GUARD FRONTEND BASE_RUNTIME CLAIM_SHA256
# This receipt certifies the current route. It does not acknowledge the PHP
# state, clear the handoff or permit the guardian to retire either engine.
slt_publish() (
    local slt_request=${1:-} slt_boot=${2:-} slt_guard=${3:-} slt_frontend=${4:-}
    local slt_base_runtime=${5:-} slt_claim=${6:-} slt_file=$slj_root/live-result
    local slt_engine slt_pointer slt_runtime slt_generation slt_receipt
    [ "$#" = 6 ] && [ -n "$slt_frontend" ] && [ "$slt_guard" != "$slt_request" ] || exit 1
    case "$slt_claim$slt_base_runtime" in *[!a-f0-9]*) exit 1;; esac
    [ "${#slt_claim}" = 64 ] && [ "${#slt_base_runtime}" = 32 ] &&
        slj_lock && slj_load && [ "$slj_request:$slj_boot" = "$slt_request:$slt_boot" ] || exit 1
    case "$slj_phase" in
        committed)
            slt_engine=$slj_candidate;slt_pointer=$slj_candidate_pointer;slt_runtime=$slt_request;;
        rolled_back)
            slt_engine=$slj_old;slt_pointer=$slj_restore_pointer;slt_runtime=$slt_base_runtime
            if [ "$slt_pointer" = - ]; then slt_pointer=$slj_old_pointer; fi;;
        *) exit 1;;
    esac
    slt_route_matches && slc_check_dns "$slt_runtime" "${slt_engine%%:*}" 53 && slt_route_matches || exit 1
    slt_receipt=$(printf '1\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s' \
        "$slj_phase" "$slt_request" "$slt_boot" "$slt_guard" "$slt_claim" "$slt_runtime" "$slt_engine" "$slt_pointer")
    if [ -e "$slt_file" ] || [ -L "$slt_file" ]; then
        slt_generation=$(slj_stamp "$slt_file" 1024) &&
            slt_result_matches "$slt_file" "$slt_generation" &&
            slj_sync "$slt_file" && slj_sync "$slj_root" &&
            slt_result_matches "$slt_file" "$slt_generation" && slt_route_matches
        exit $?
    fi

    umask 077
    slt_temp=$slj_root/.live-result.$$.new
    [ ! -e "$slt_temp" ] && [ ! -L "$slt_temp" ] &&
        (set -C;: > "$slt_temp") 2>/dev/null || exit 1
    slt_inode=$(slj_stat -c '%d:%i' "$slt_temp") || exit 1
    trap 'if [ ! -L "$slt_temp" ] &&
        [ "$(slj_stat -c "%d:%i" "$slt_temp" 2>/dev/null)" = "$slt_inode" ]; then
        "$slj_bb" rm -f "$slt_temp"
    fi' EXIT
    printf '%s\n' "$slt_receipt" > "$slt_temp" &&
        slj_sync "$slt_temp" && slj_assert_lock && slt_route_matches &&
        [ ! -e "$slt_file" ] && [ ! -L "$slt_file" ] &&
        "$slj_bb" mv "$slt_temp" "$slt_file" && slj_sync "$slj_root" || exit 1
    slt_generation=$(slj_stamp "$slt_file" 1024) &&
        slt_result_matches "$slt_file" "$slt_generation" && slt_route_matches
)
