#!/bin/sh
# Call in the guardian shell itself, with its native and mutation locks held,
# so the next SmartDNS process is a direct child with a known start time.

slg_start_child() {
    local slg_entry=$sd_root/live-child.sh
    sd_protected "$slg_entry" - -rwx------ || return 1
    slg_launch_attempt=$slg_request
    slo_start "$slg_request" /bin/sh "$slg_entry" "$slg_request" "$slg_port" \
            "$slg_profile" "$slg_config" "$slg_bundle" "$slg_executable" "$$" "$sd_guard_ticks" || return 1
    slg_child_pid=$slo_child_pid
}

slg_wait_child() {
    local slg_ticks slg_attempt=0 slg_proof
    slg_ticks=$(sd_startof "$slg_child_pid") || return 1
    while [ "$slg_attempt" -lt 24 ] && sd_same "$slg_child_pid" "$slg_ticks" &&
        [ "${sd_signal:-0}" = 0 ]; do
        if slg_proof=$(sle_record "$slg_port" "$slg_child_pid" "$slg_ticks" "$slg_executable" "$slg_profile"); then
            printf '%s\n' "$slg_proof"
            return 0
        fi
        slg_attempt=$((slg_attempt+1))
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
        slg_start_child && slg_next=$(slg_wait_child) && slg_still_fresh "$1" "$2" && [ "${sd_signal:-0}" = 0 ] || return 1
    slg_result=$(slc_change_route "$slg_request" "$2" "$slg_frontend" "$slg_old" \
        "$slg_next" "$slg_pointer" "$slg_base") || return 1
    case "$slg_result" in promoted|rolled_back) :;; *) return 1;; esac
    slt_publish "$slg_request" "$2" "$1" "$slg_frontend" "$slg_base" "$slg_claim_digest"
}
