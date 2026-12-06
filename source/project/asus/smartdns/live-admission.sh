#!/bin/sh
# The guardian holds the native, forwarding, and mutation locks. This
# prepares a fresh child launch. A claimed request belongs to reconciliation.

slg_guard_current() {
    sd_state_load && [ "$sd_schema:$sd_phase:$sd_request_id:$sd_boot_id:$sd_guard_pid" = "2:confirmed:$1:$2:$$" ] &&
        [ "$(sd_startof "$$")" = "$sd_guard_ticks" ]
}

slg_clear_launch() {
    slg_old=;slg_request=;slg_frontend=;slg_port=;slg_profile=;slg_base=
    slg_config=;slg_bundle=;slg_executable=;slg_claim_digest=;slg_pointer=
}

# slg_prepare GUARD BOOT
# On success, the slg_* fields describe the exact next child and the old
# route. The guardian still proves the child, then switches under its locks.
slg_prepare() {
    local slg_boot slg_guard slg_pending slg_record slg_initial_port slg_initial_digest
    local slg_initial_runtime slg_initial_ticks slg_initial_pid slg_initial_pointer slg_old_engine
    local slg_bound_request slg_bound_digest slg_bound_generation slg_bound_frontend
    slg_clear_launch
    [ "$#" = 2 ] || return 1
    slg_guard=$1;slg_boot=$2;slg_pending=$slj_root/live-request
    for slg_record in live-request.claimed live-result live-handoff live-ack live-cleanup live-restore; do
        [ ! -e "$slj_root/$slg_record" ] && [ ! -L "$slj_root/$slg_record" ] || return 1
    done
    slg_guard_current "$slg_guard" "$slg_boot" &&
        slq_load_binding "$slg_pending" "$slg_guard" "$slg_boot" && [ "$slq_base" = "$sd_profile_hash" ] || return 1
    case "$sd_runtime_port:$slq_port" in 6054:6055|6055:6054) :;; *) return 1;; esac
    slg_bound_request=$slq_request;slg_bound_digest=$slq_digest;slg_bound_generation=$slq_generation
    slg_initial_port=$sd_runtime_port;slg_initial_digest=$sd_profile_hash;slg_initial_runtime=$sd_runtime_request_id
    slg_initial_pid=$sd_runtime_pid;slg_initial_ticks=$sd_runtime_ticks;slg_initial_pointer=$sd_runtime_pointer
    slg_old_engine=$(sle_record "$slg_initial_port" "$slg_initial_pid" "$slg_initial_ticks" "$slq_executable" "$slg_initial_digest") &&
        [ "$(slr_pointer "$slr_directory/servers.conf")" = "$slg_initial_pointer" ] &&
        slc_check_dns "$slg_initial_runtime" "$slg_initial_port" 53 &&
        slg_guard_current "$slg_guard" "$slg_boot" &&
        [ "$sd_runtime_port:$sd_profile_hash:$sd_runtime_request_id:$sd_runtime_pid:$sd_runtime_ticks:$sd_runtime_pointer" = \
            "$slg_initial_port:$slg_initial_digest:$slg_initial_runtime:$slg_initial_pid:$slg_initial_ticks:$slg_initial_pointer" ] &&
        slx_capture "$slg_bound_request" "$slg_boot" "$slg_guard" "$slg_bound_digest" "$slg_initial_runtime" &&
        slx_load "$slg_bound_request" "$slg_boot" "$slg_guard" "$slg_bound_digest" &&
        slq_claim_bound "$slg_guard" "$slg_boot" "$slg_bound_digest" "$slg_bound_generation" || return 1
    slg_bound_frontend=$slx_frontend
    slq_load "$slj_root/live-request.claimed" "$slg_guard" "$slg_boot" "$slg_initial_digest" "$slg_initial_port" "$(sd_now)" &&
        [ "$(slr_frontend)" = "$slg_bound_frontend" ] &&
        [ "$(slr_pointer "$slr_directory/servers.conf")" = "$slg_initial_pointer" ] || return 1
    slg_old=$slg_old_engine;slg_request=$slq_request;slg_frontend=$slg_bound_frontend
    slg_port=$slq_port;slg_profile=$slq_profile;slg_base=$slg_initial_runtime
    slg_config=$slq_config;slg_bundle=$slq_bundle;slg_executable=$slq_executable
    slg_claim_digest=$slg_bound_digest;slg_pointer=$slg_initial_pointer
}
