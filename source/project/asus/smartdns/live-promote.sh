#!/bin/sh
# Caller holds the native state and forwarding locks. Keep both engine
# processes until the native and PHP journals agree on the new active slot.

slp_executable() { "$slj_bb" readlink "/proc/$1/exe"; }

slp_candidate_live() {
    slj_record_matches "$slj_root/live-handoff" "$slj_generation" &&
        [ "$(slr_frontend)" = "$slp_frontend" ] &&
        [ "$(slr_pointer "$slr_directory/servers.conf")" = "$slj_candidate_pointer" ] &&
        [ "$(slr_engine "$slj_candidate")" = "$slj_candidate" ]
}

# slp_promote REQUEST BOOT FRONTEND
# The durable commit comes first. If publication of native active state is
# interrupted, replay checks the same selected route and resumes the write.
slp_promote() (
    local slp_request=${1:-} slp_boot=${2:-} slp_frontend=${3:-}
    local slp_previous_port slp_previous_pid slp_previous_ticks slp_previous_profile
    local slp_port slp_pid slp_ticks slp_profile slp_exe slp_unused slp_other slp_promoted=0
    if [ "$#" != 3 ] || [ -z "$slp_frontend" ] || ! slj_load ||
        [ "$slj_request" != "$slp_request" ] || [ "$slj_boot" != "$slp_boot" ]; then
        printf '%s\n' conflict;exit 1
    fi
    case "$slj_phase" in verified|committed) :;; *) printf '%s\n' conflict;exit 1;; esac
    IFS=: read -r slp_previous_port slp_previous_pid slp_previous_ticks slp_unused slp_other slp_unused slp_previous_profile <<EOF
$slj_old
EOF
    IFS=: read -r slp_port slp_pid slp_ticks slp_unused slp_other slp_unused slp_profile <<EOF
$slj_candidate
EOF
    if ! sd_state_load || [ "$sd_schema" != 2 ] || [ "$sd_phase" != confirmed ] ||
        [ "$sd_boot_id" != "$slp_boot" ]; then
        printf '%s\n' conflict;exit 1
    fi
    if [ "$slj_phase" = committed ] && [ "$sd_runtime_request_id" = "$slp_request" ] &&
        [ "$sd_runtime_pointer" = "$slj_candidate_pointer" ] &&
        [ "$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_profile_hash" = "$slp_port:$slp_pid:$slp_ticks:$slp_profile" ]; then
        slp_promoted=1
    elif [ "$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_profile_hash" != "$slp_previous_port:$slp_previous_pid:$slp_previous_ticks:$slp_previous_profile" ]; then
        printf '%s\n' conflict;exit 1
    fi
    if ! slp_candidate_live || ! slr_probe_lan "$slj_candidate" || ! slp_candidate_live; then
        printf '%s\n' unverified;exit 1
    fi
    slp_exe=$(slp_executable "$slp_pid") || { printf '%s\n' unverified;exit 1; }
    case "$slp_exe" in /*) :;; *) printf '%s\n' unverified;exit 1;; esac

    if [ "$slj_phase" = verified ]; then
        slj_advance "$slp_request" verified committed - && slj_load &&
            [ "$slj_request" = "$slp_request" ] && [ "$slj_phase" = committed ] ||
            { printf '%s\n' unverified;exit 1; }
    fi
    slj_sync "$slj_root/live-handoff" && slj_sync "$slj_root" && slp_candidate_live ||
        { printf '%s\n' unverified;exit 1; }
    if [ "$slp_promoted" = 0 ]; then
        sd_runtime_request_id=$slp_request;sd_runtime_port=$slp_port;sd_runtime_pid=$slp_pid
        sd_runtime_ticks=$slp_ticks;sd_runtime_exe=$slp_exe;sd_profile_hash=$slp_profile;sd_runtime_pointer=$slj_candidate_pointer
        sd_state_save || { printf '%s\n' unverified;exit 1; }
    elif [ "$sd_runtime_exe" != "$slp_exe" ]; then
        printf '%s\n' conflict;exit 1
    fi
    slj_sync "$sd_root/state" && slj_sync "$sd_root" && slp_candidate_live ||
        { printf '%s\n' unverified;exit 1; }
    printf '%s\n' promoted
)
