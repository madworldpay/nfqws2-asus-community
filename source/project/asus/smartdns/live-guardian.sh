#!/bin/sh
# Call in the guardian shell itself, with its native and mutation locks held,
# so the next SmartDNS process is a direct child with a known start time.

slg_start_child() {
    local slg_entry=$sd_root/live-child.sh
    sd_protected "$slg_entry" - -rwx------ || return 1
    slg_launch_attempt=$slg_request
    slo_start "$slg_request" /bin/sh "$slg_entry" "$slg_request" "$slg_port" \
            "$slg_profile" "$slg_config" "$slg_bundle" "$slg_executable" "$$" "$sd_guard_ticks" || return 1
    slg_child_pid=$slo_child_pid;slg_child_ticks=$slo_child_ticks
}

# Limit socket startup to five seconds and never extend the claimed request.
# /proc/uptime has centisecond precision. Reject a missing or regressing clock.
slg_child_time() {
    "$sd_bb" awk -v start="$1" -v previous="$2" -v expires="$slq_expires" '
        NR==1 && $1~/^[0-9]+[.][0-9][0-9]$/ &&
        $1+0>=previous+0 && $1+0<expires+0 && (start=="" || $1+0<start+5) {
            print $1; valid=1
        }
        END {if (!valid) exit 1}
    ' /proc/uptime
}

# Run in the guardian so the signal trap remains visible during the wait.
# Only retry listener readiness. The full ownership and hash proof below
# must still succeed, and a failed proof must not be retried as slow startup.
slg_wait_child() {
    local slg_address slg_since= slg_last= slg_now
    slq_uptime "${slq_expires:-}" && slg_address=$(sle_loopback_address "$slg_port") || return 1
    while [ "${sd_signal:-0}" = 0 ] && sd_same "$slg_child_pid" "$slg_child_ticks"; do
        slg_now=$(slg_child_time "$slg_since" "$slg_last") || return 1
        [ "$slg_now" != "$slg_last" ] || return 1
        [ -n "$slg_since" ] || slg_since=$slg_now
        if sle_socket_pair "$slg_address" >/dev/null; then
            slg_child_time "$slg_since" "$slg_now" >/dev/null &&
                sd_same "$slg_child_pid" "$slg_child_ticks" && [ "${sd_signal:-0}" = 0 ]
            return $?
        fi
        slg_last=$slg_now
        [ "${sd_signal:-0}" = 0 ] || return 1
        "$sd_bb" usleep 100000 || "$sd_bb" sleep 1 || return 1
    done
    return 1
}

slg_still_fresh() (
    local slg_guard=$1 slg_boot=$2
    slg_guard_current "$slg_guard" "$slg_boot" &&
        [ "$sd_runtime_request_id:$sd_runtime_pointer" = "$slg_base:$slg_pointer" ] &&
        slq_load "$slj_root/live-request.claimed" "$slg_guard" "$slg_boot" "$sd_profile_hash" "$sd_runtime_port" "$(sd_now)" &&
        slq_load_claimed "$slg_guard" "$slg_boot" && [ "$slq_digest" = "$slg_claim_digest" ] &&
        slx_load "$slg_request" "$slg_boot" "$slg_guard" "$slg_claim_digest" &&
        [ "$slx_frontend:$slx_base" = "$slg_frontend:$slg_base" ] &&
        [ "$(slr_frontend)" = "$slg_frontend" ]
)

# The transaction remains private until its native result is attested.
# Failed startup and partial handoffs remain available to reconciliation.
slg_run_next() {
    local slg_next slg_result
    [ "$#" = 2 ] && [ "${sd_signal:-0}" = 0 ] && slg_prepare "$1" "$2" &&
        slg_start_child && slg_wait_child &&
        slg_next=$(sle_record "$slg_port" "$slg_child_pid" "$slg_child_ticks" "$slg_executable" "$slg_profile") &&
        slg_still_fresh "$1" "$2" && [ "${sd_signal:-0}" = 0 ] || return 1
    slg_result=$(slc_change_route "$slg_request" "$2" "$slg_frontend" "$slg_old" \
        "$slg_next" "$slg_pointer" "$slg_base") || return 1
    case "$slg_result" in promoted|rolled_back) :;; *) return 1;; esac
    slt_publish "$slg_request" "$2" "$1" "$slg_frontend" "$slg_base" "$slg_claim_digest"
}
