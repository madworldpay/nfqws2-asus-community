#!/bin/sh
# The long-lived shell calls this under its native state lock. No PHP
# process runs while this tick's native and mutation locks are held.

slg_has() { [ -e "$slj_root/$1" ] || [ -L "$slj_root/$1" ]; }

slg_pending() {
    local slg_name
    for slg_name in live-cleanup live-ack live-result live-handoff live-context live-request.claimed live-request; do
        if slg_has "$slg_name"; then return 0;fi
    done
    return 1
}

slg_work() {
    if slg_has live-cleanup; then
        slk_cleanup "$2"
    elif slg_has live-ack; then
        slg_finish_ack "$1" "$2"
    elif slg_has live-result; then
        # The PHP reconciler may still need this result to persist the profile.
        return 0
    elif slg_has live-handoff; then
        slw_reconcile "$1" "$2" || slu_publish "$1" "$2"
    elif slg_has live-request.claimed; then
        # A claim without a cutover journal may only report a proven rollback.
        slu_publish "$1" "$2"
    else
        slg_run_next "$1" "$2"
    fi
}

slg_tick() {
    local slg_monitor_guard=${1:-}
    [ "$#" = 2 ] || return 1
    if slg_pending; then
        slg_health_reset
        slg_with_leases slg_work "$@"
    else
        slg_health_tick "$@"
    fi
}

slg_health_reset() { slg_health_failures=0;slg_health_binding=; }

slg_health_uptime() {
    local uptime idle
    IFS=' ' read -r uptime idle < /proc/uptime || return 1
    uptime=${uptime%%.*}
    case "$uptime" in ''|*[!0-9]*) return 1;; esac
    printf '%s\n' "$uptime"
}

slg_health_engine() (
    local address sockets
    address=$(sle_loopback_address "$sd_runtime_port") || exit 1
    if sockets=$(sle_socket_pair "$address"); then
        exec 4<"/proc/$sd_runtime_pid" && sd_runtime_alive &&
            sle_owns_pair /proc/self/fd/4 "${sockets%% *}" "${sockets#* }" || exit 1
        printf '%s\n' listening
    elif slv_port_empty "$sd_runtime_port"; then
        printf '%s\n' empty
    else
        exit 1
    fi
)

slg_health_fingerprint() {
    local frontend hook
    local runtime="$sd_runtime_request_id:$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_runtime_exe:$sd_profile_hash:$sd_runtime_pointer"
    slg_guard_current "$@" && ! slg_pending && ! slg_has live-restore &&
        [ "$runtime" = "$sd_runtime_request_id:$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_runtime_exe:$sd_profile_hash:$sd_runtime_pointer" ] &&
        sd_runtime_alive && [ "$(sd_live_forward_port)" = "$sd_runtime_port" ] &&
        [ "$(slr_pointer "$slr_directory/servers.conf")" = "$sd_runtime_pointer" ] &&
        frontend=$(slr_frontend) && sd_protected "$sd_hook" - &&
        hook=$(slj_stat -c '%u %a %h %s %d %i %Y %Z' "$sd_hook") || return 1
    printf '%s\n' "$runtime" "$frontend" "$hook"
}

slg_health_check() {
    local now=$3 finished binding engine direct=0 forwarded=0
    binding=$(slg_health_fingerprint "$1" "$2") && engine=$(slg_health_engine) &&
        sd_protected "$sd_root/dns-probe" - -rwx------ || return 1
    if [ "$engine" = listening ] &&
        slc_check_dns "$sd_runtime_request_id" "$sd_runtime_port" "$sd_runtime_port"; then direct=1;fi
    if slc_check_dns "$sd_runtime_request_id" "$sd_runtime_port" 53; then forwarded=1;fi
    if [ "$direct:$forwarded" = 1:1 ]; then slg_health_reset;return 0;fi
    [ "$(slg_health_fingerprint "$1" "$2")" = "$binding" ] &&
        [ "$(slg_health_engine)" = "$engine" ] || return 1
    finished=$(slg_health_uptime) && [ "$finished" -ge "$now" ] || return 1
    # Age only the idle gap. The previous socket and ownership proofs can
    # take longer than the idle cutoff on a busy router.
    if [ "${slg_health_binding:-}" != "$binding" ] || [ "$((now-slg_health_last))" -gt 10 ]; then
        slg_health_reset
        slg_health_binding=$binding;slg_health_first=$finished
    fi
    slg_health_last=$finished
    slg_health_failures=$((slg_health_failures+1))
    slg_health_next=$((finished+6))
    # Space three completed misses across at least 12 uptime ticks.
    if [ "$slg_health_failures" -ge 3 ] && [ "$((finished-slg_health_first))" -ge 12 ]; then
        slg_health_reset
        sd_log dns_validation_failed || :
        # Verified retirement takes its own lock on the forwarding pointer.
        # Keep the native, update and configuration leases during recovery.
        exec 6>&-
        slb_complete_restore owned-hook || sd_stalled=1
    fi
}

slg_health_tick() {
    local now
    [ "$#" = 2 ] && now=$(slg_health_uptime) || { slg_health_reset;return 1; }
    [ "$now" -ge "${slg_health_next:-0}" ] || return 0
    slg_health_next=$((now+10))
    slg_with_leases slg_health_check "$@" "$now" || slg_health_reset
}

slk_prove_active() (
    local slg_verify_boot=$2 slg_verify_runtime=$3 slg_verify_engine=$4 slg_verify_pointer=$5
    local slg_port slg_pid slg_ticks slg_dev slg_inode slg_elf slg_hash
    [ "$#" = 5 ] || exit 1
    IFS=: read -r slg_port slg_pid slg_ticks slg_dev slg_inode slg_elf slg_hash <<EOF
$slg_verify_engine
EOF
    slg_guard_current "$slg_monitor_guard" "$slg_verify_boot" &&
        [ "$sd_runtime_request_id:$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_profile_hash" = \
            "$slg_verify_runtime:$slg_port:$slg_pid:$slg_ticks:$slg_hash" ] &&
        [ "$sd_runtime_pointer" = "$slg_verify_pointer" ] &&
        [ "$(slr_pointer "$slr_directory/servers.conf")" = "$slg_verify_pointer" ] &&
        slr_frontend >/dev/null && [ "$(slr_engine "$slg_verify_engine")" = "$slg_verify_engine" ] &&
        slc_check_dns "$slg_verify_runtime" "$slg_port" 53
)

slv_selected_acked() {
    [ "$#:$1:$2" = "2:$slg_selected:$slg_displaced" ] &&
        sla_read "$slq_request" "$slg_ack_boot" "$slg_monitor_guard" "$slq_digest" &&
        [ "$sla_engine" = "$slg_selected" ] && [ "$(slr_frontend)" = "$slx_frontend" ] &&
        slk_prove_active "$slq_request" "$slg_ack_boot" "$sla_runtime_request" "$sla_engine" "$sla_pointer"
}

# The owned-channel helper makes the stronger parent, start-time, executable
# and held FIFO checks immediately before it relays a command. No PID signal
# happens through this shell callback.
slv_engine_owned() {
    [ "$#:$1" = 3:4 ] && [ "$(slv_process /proc/self/fd/4 "$2" "$3")" = live ]
}

slv_term_held() {
    local slg_port slg_pid slg_ticks slg_rest
    [ "$#:$1" = 1:4 ] || return 1
    IFS=: read -r slg_port slg_pid slg_ticks slg_rest <<EOF
$slg_displaced
EOF
    slv_engine_owned 4 "$slg_pid" "$slg_ticks" && slo_stop "$slg_displaced_request" "$slg_pid" "$slg_ticks"
}

slk_ready() {
    if [ -n "${slg_unchanged:-}" ]; then
        [ "$(slu_verify_acked "$slg_monitor_guard" "$2")" = "$slg_unchanged" ] &&
            slv_port_empty "$slg_standby" && ! slg_has "engine-$slg_standby.receipt"
        return $?
    fi
    [ "$#:$1:$2:$3:$4:$5" = "5:$slq_request:$slg_ack_boot:$sla_runtime_request:$sla_engine:$sla_pointer" ] &&
        slv_selected_acked "$slg_selected" "$slg_displaced" &&
        slv_port_empty "${slg_displaced%%:*}"
}

slg_discard_standby() (
    local request=$1 port=$2 receipt=$slj_root/engine-$2.receipt proof stamp
    local actual pid ticks dev inode elf profile
    if [ "${slg_launch_attempt:-}" = "$request" ] && [ -n "${slo_owner_pid:-}" ]; then
        if [ -z "${slo_child_ticks:-}" ]; then
            [ ! -e "/proc/$slo_owner_pid" ] || exit 1
        elif sd_same "$slo_child_pid" "$slo_child_ticks"; then
            slo_stop "$request" "$slo_child_pid" "$slo_child_ticks"
            exit 1
        fi
    fi
    slv_port_empty "$port" || exit 1
    if slg_has "engine-$port.receipt"; then
        [ "${slg_launch_attempt:-}" = "$request" ] && [ -n "${slo_child_ticks:-}" ] || exit 1
        stamp=$(slj_stamp "$receipt" 256) && exec 3< "$receipt" && IFS= read -r proof <&3 || exit 1
        IFS=: read -r actual pid ticks dev inode elf profile <<EOF
$proof
EOF
        [ "$actual:$pid:$ticks:$elf:$profile" = "$port:$slo_child_pid:$slo_child_ticks:$slq_executable:$slq_profile" ] &&
            sle_receipt_matches "$receipt" "$proof" "$stamp" && slv_port_empty "$port" &&
            "$slj_bb" rm "$receipt" && slj_sync "$slj_root" || exit 1
    fi
)

slg_finish_unchanged() (
    local slg_unchanged slg_standby request baseline engine pointer tab
    slg_unchanged=$(slu_verify_acked "$1" "$2") || exit 1
    tab=$(printf '\t')
    IFS="$tab" read -r request baseline engine pointer slg_standby <<EOF
$slg_unchanged
EOF
    [ "$request" = "$slq_request" ] && slg_discard_standby "$request" "$slg_standby" &&
        slk_cleanup "$2" "$request" "$baseline" "$engine" "$pointer"
)

slg_finish_ack() (
    local slg_ack_boot=$2 slg_selected slg_displaced slg_displaced_request
    [ "$#" = 2 ] && slq_load_claimed "$1" "$2" &&
        slx_load "$slq_request" "$2" "$1" "$slq_digest" &&
        sla_read "$slq_request" "$2" "$1" "$slq_digest" || exit 1
    if ! slj_load; then slg_finish_unchanged "$1" "$2";exit $?;fi
    [ "$slj_request:$slj_boot:$slj_phase" = "$slq_request:$2:$sla_phase" ] || exit 1
    case "$slj_phase" in
        committed)
            slg_selected=$slj_candidate;slg_displaced=$slj_old;slg_displaced_request=$slx_base;;
        rolled_back)
            slg_selected=$slj_old;slg_displaced=$slj_candidate;slg_displaced_request=$slq_request;;
        *) exit 1;;
    esac
    [ "$sla_engine" = "$slg_selected" ] &&
        [ "$(slv_stop_displaced "$slg_selected" "$slg_displaced")" = retired ] &&
        slk_cleanup "$2" "$slq_request" "$sla_runtime_request" "$sla_engine" "$sla_pointer"
)
