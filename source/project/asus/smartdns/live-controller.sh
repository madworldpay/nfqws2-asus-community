#!/bin/sh
# The guardian holds the native state and forwarding locks. Keep both
# engines until a verified terminal route and its receipts are reconciled.

slr_probe_lan() {
    if [ "$1" = "$slc_previous_engine" ]; then
        slc_check_dns "$slc_previous_request" "${slc_previous_engine%%:*}" 53
    elif [ "$1" = "$slc_next_engine" ]; then
        slc_check_dns "$slc_request" "${slc_next_engine%%:*}" 53
    else return 1
    fi
}

sls_probe_direct() {
    [ "$1" = "$slc_next_engine" ] &&
        slc_check_dns "$slc_request" "${slc_next_engine%%:*}" "${slc_next_engine%%:*}"
}

slc_check_journal() {
    slj_load && [ "$slj_request" = "$slc_request" ] && [ "$slj_boot" = "$slc_boot" ] &&
        [ "$slj_old" = "$slc_previous_engine" ] && [ "$slj_candidate" = "$slc_next_engine" ] &&
        [ "$slj_old_pointer" = "$slc_previous_pointer" ]
}

slc_sync_old_state() {
    local slc_restore slc_port slc_pid slc_ticks slc_dev slc_inode slc_elf slc_hash
    slc_check_journal && [ "$slj_phase" = rolled_back ] && sd_state_load || return 1
    IFS=: read -r slc_port slc_pid slc_ticks slc_dev slc_inode slc_elf slc_hash <<EOF
$slj_old
EOF
    [ "$sd_schema" = 2 ] && [ "$sd_phase" = confirmed ] && [ "$sd_boot_id" = "$slc_boot" ] &&
        [ "$sd_runtime_request_id" = "$slc_previous_request" ] &&
        [ "$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_profile_hash" = "$slc_port:$slc_pid:$slc_ticks:$slc_hash" ] || return 1
    slc_restore=$slj_restore_pointer
    if [ "$slc_restore" = - ]; then slc_restore=$slj_old_pointer; fi
    [ "$(slr_pointer "$slr_directory/servers.conf")" = "$slc_restore" ] || return 1
    sd_runtime_pointer=$slc_restore
    sd_state_save && slj_sync "$sd_root/state" && slj_sync "$sd_root"
}

# slc_change_route REQUEST BOOT FRONTEND OLD_ENGINE NEW_ENGINE OLD_POINTER OLD_RUNTIME_REQUEST
slc_change_route() (
    local slc_request=${1:-} slc_boot=${2:-} slc_frontend=${3:-}
    local slc_previous_engine=${4:-} slc_next_engine=${5:-} slc_previous_pointer=${6:-} slc_previous_request=${7:-}
    local slc_result slc_ledger=$slj_root/live-handoff
    [ "$#" = 7 ] || exit 1
    if [ -e "$slc_ledger" ] || [ -L "$slc_ledger" ]; then
        slc_check_journal || { printf '%s\n' conflict;exit 1; }
        if [ "$slj_phase" = committed ]; then
            slp_promote "$slc_request" "$slc_boot" "$slc_frontend"
            exit $?
        fi
    fi
    if slc_result=$(sls_switch "$slc_request" "$slc_boot" "$slc_frontend" "$slc_previous_engine" \
        "$slc_next_engine" "$slc_previous_pointer") && [ "$slc_result" = verified ]; then
        if slp_promote "$slc_request" "$slc_boot" "$slc_frontend" >/dev/null; then
            printf '%s\n' promoted;exit 0
        fi
    fi
    if [ ! -e "$slc_ledger" ] && [ ! -L "$slc_ledger" ]; then
        if [ "$slc_result" = candidate_unhealthy ] && [ "$(slr_frontend)" = "$slc_frontend" ] &&
            [ "$(slr_pointer "$slr_directory/servers.conf")" = "$slc_previous_pointer" ] &&
            [ "$(slr_engine "$slc_previous_engine")" = "$slc_previous_engine" ] && slr_probe_lan "$slc_previous_engine"; then
            printf '%s\n' rejected;exit 0
        fi
        printf '%s\n' conflict;exit 1
    fi
    slc_check_journal || { printf '%s\n' conflict;exit 1; }
    if [ "$slj_phase" = committed ]; then
        # A durable commit is never undone by retrying a failed write.
        slp_promote "$slc_request" "$slc_boot" "$slc_frontend"
        exit $?
    fi
    if slc_result=$(slr_recover "$slc_request" "$slc_boot" "$slc_frontend") &&
        [ "$slc_result" = rolled_back ] && slc_sync_old_state; then
        printf '%s\n' rolled_back;exit 0
    fi
    printf '%s\n' conflict;exit 1
)
