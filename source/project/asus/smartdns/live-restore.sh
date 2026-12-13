#!/bin/sh
# A schema-2 disconnect hands off termination to the original guardian.
# A different root CLI never sends a numeric signal to a resolver process.

slb_restore_line() { printf '1\t%s\t%s\n' "$sd_request_id" "$sd_boot_id"; }

slb_restore_mark_stamp() {
    local slb_path=$sd_root/live-restore slb_stamp
    slb_stamp=$(slj_stamp "$slb_path" 256) &&
        slb_restore_line | "$sd_bb" cmp -s "$slb_path" - &&
        [ "$(slj_stamp "$slb_path" 256)" = "$slb_stamp" ] &&
        printf '%s\n' "$slb_stamp"
}

slb_restore_mark_matches() { slb_restore_mark_stamp >/dev/null; }

slb_mark_restore() (
    local slb_path=$sd_root/live-restore slb_previous=''
    if [ -e "$slb_path" ] || [ -L "$slb_path" ]; then
        slb_previous=$(slb_restore_mark_stamp) || exit 1
        if [ "$sd_phase" != conflict ]; then
            slj_sync "$slb_path" && slj_sync "$sd_root"
            exit $?
        fi
    fi
    slb_restore_temp=$sd_root/.live-restore.$$.new
    [ ! -e "$slb_restore_temp" ] && [ ! -L "$slb_restore_temp" ] &&
        (set -C;: > "$slb_restore_temp") 2>/dev/null || exit 1
    slb_restore_inode=$(slj_stat -c '%d:%i' "$slb_restore_temp") || exit 1
    trap 'if [ ! -L "$slb_restore_temp" ] &&
        [ "$(slj_stat -c "%d:%i" "$slb_restore_temp" 2>/dev/null)" = "$slb_restore_inode" ]; then
        "$sd_bb" rm -f "$slb_restore_temp"
    fi' EXIT
    slb_restore_line > "$slb_restore_temp" && slj_sync "$slb_restore_temp" || exit 1
    if [ -n "$slb_previous" ]; then
        [ "$(slb_restore_mark_stamp)" = "$slb_previous" ] || exit 1
    else
        [ ! -e "$slb_path" ] && [ ! -L "$slb_path" ] || exit 1
    fi
    "$sd_bb" mv "$slb_restore_temp" "$slb_path" &&
        slj_sync "$sd_root" && slb_restore_mark_matches
)

# The guardian holds the native state lock. Each verified generation grants
# one attempt. A failed generation stays recorded until an explicit retry.
slb_claim_restore() {
    local slb_stamp
    [ "$sd_schema" = 2 ] && [ "$sd_phase" != rolled_back ] &&
        [ "$sd_guard_pid" = "$$" ] && sd_same "$$" "$sd_guard_ticks" || return 1
    slb_stamp=$(slb_restore_mark_stamp) && [ "$slb_stamp" != "$sd_restore_attempt" ] || return 1
    sd_restore_attempt=$slb_stamp
}

slb_wait_restore() (
    local slb_target=$1 slb_boot=$2 slb_guard=$3 slb_ticks=$4
    local slb_previous=$5 slb_until=${6-} slb_current slb_after slb_read slb_index=0
    while :; do
        if [ -n "$slb_until" ]; then
            sd_before "$slb_until" || exit 1
        else
            [ "$slb_index" -lt 26 ] || exit 1
        fi
        slb_current=$(slj_stamp "$sd_root/state" 16384) || exit 1
        slb_read=0
        sd_state_load || slb_read=$?
        slb_after=$(slj_stamp "$sd_root/state" 16384) || exit 1
        if [ "$slb_after" = "$slb_current" ]; then
            [ "$slb_read" = 0 ] || exit 1
            [ "$sd_request_id:$sd_boot_id:$sd_guard_pid:$sd_guard_ticks" = \
                "$slb_target:$slb_boot:$slb_guard:$slb_ticks" ] || exit 1
            case "$sd_phase" in
                rolled_back)
                    [ -z "$slb_until" ] || sd_before "$slb_until" || exit 1
                    exit 0;;
                # The previous conflict is still visible until the owner
                # takes this fresh request. Only a new conflict is failure.
                conflict) [ "$slb_current" = "$slb_previous" ] || exit 1;;
            esac
        fi
        slb_index=$((slb_index+1))
        "$sd_bb" sleep 1
    done
)

slb_control_restore() {
    local slb_target=$sd_request_id slb_previous='' slb_until=${NFQWS_SMARTDNS_RESTORE_UNTIL-}
    if [ "$sd_phase" = rolled_back ]; then sd_unlock;return 0;fi
    if [ "$sd_boot_id" != "$sd_current_boot" ] || ! sd_same "$sd_guard_pid" "$sd_guard_ticks"; then
        # The stock DNS path can still be restored without touching an owner
        # from a previous boot or an unverified surviving runtime.
        local slb_result=0
        sd_rollback || slb_result=$?
        sd_unlock
        return "$slb_result"
    fi
    if [ "$sd_phase" = conflict ]; then
        slb_previous=$(slj_stamp "$sd_root/state" 16384) || { sd_unlock;return 1; }
    fi
    # The update caller supplies its existing same-boot apply deadline. Old
    # callers use the original poll budget; the deadline only governs waiting.
    if [ -n "$slb_until" ] && ! "$sd_bb" awk -v end="$slb_until" '
        NR==1 {exit !(end~/^[0-9]+\.[0-9][0-9][0-9]$/ && length(end)<=20 && end+0>$1 && end-$1<=1800)}
    ' /proc/uptime; then
        sd_unlock;return 1
    fi
    if ! slb_mark_restore; then sd_unlock;return 1;fi
    sd_unlock
    slb_wait_restore "$slb_target" "$sd_boot_id" "$sd_guard_pid" "$sd_guard_ticks" "$slb_previous" "$slb_until"
}

slm_detached() {
    [ "$sd_phase" = rolling_back ] && sd_restored_config && sd_dns53
}

slb_forget_runtime_receipt() (
    local path=$slj_root/engine-$sd_runtime_port.receipt proof stamp
    local port pid ticks dev inode engine profile
    if [ ! -e "$path" ] && [ ! -L "$path" ]; then exit 0;fi
    stamp=$(slj_stamp "$path" 256) && exec 3< "$path" && IFS= read -r proof <&3 &&
        sle_receipt_matches "$path" "$proof" "$stamp" || exit 1
    IFS=: read -r port pid ticks dev inode engine profile <<EOF
$proof
EOF
    sla_terminal_proofs "$proof" "$sd_runtime_pointer" &&
        [ "$port:$pid:$ticks:$profile" = "$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_profile_hash" ] &&
        ! sd_runtime_alive && slv_port_empty "$port" &&
        sle_receipt_matches "$path" "$proof" "$stamp" && "$sd_bb" rm "$path" && slj_sync "$slj_root"
)

slb_stop_owned_runtime() {
    local slb_tries=0
    if sd_runtime_alive; then
        [ "$sd_guard_pid" = "$$" ] && sd_same "$$" "$sd_guard_ticks" &&
            slo_stop "$sd_runtime_request_id" "$sd_runtime_pid" "$sd_runtime_ticks" || return 1
        while sd_runtime_alive; do
            [ "$slb_tries" -lt 15 ] || return 1
            slb_tries=$((slb_tries+1))
            "$sd_bb" usleep 200000 || "$sd_bb" sleep 1 || return 1
        done
    fi
    if [ -n "$sd_runtime_pointer" ]; then
        slm_withdraw_active "$sd_runtime_pointer" || return 1
    fi
    slb_forget_runtime_receipt
}

slb_complete_restore() {
    local slb_marker=$sd_root/live-restore
    sd_rollback "$@" || return 1
    if [ -e "$slb_marker" ] || [ -L "$slb_marker" ]; then
        slb_restore_mark_matches && "$sd_bb" rm "$slb_marker" && slj_sync "$sd_root" || return 1
    fi
}
