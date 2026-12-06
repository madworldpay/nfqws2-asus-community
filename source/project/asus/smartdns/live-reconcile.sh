#!/bin/sh
# Called by the guardian under the native state and forwarding locks. An
# admitted request with no handoff cannot start a cutover through this path.

slw_reconcile() (
    local slw_guard=${1:-} slw_boot=${2:-} slw_state slw_expected
    local slw_port slw_pid slw_ticks slw_device slw_inode slw_elf slw_hash
    [ "$#" = 2 ] && sd_state_load && [ "$sd_schema:$sd_phase:$sd_request_id:$sd_boot_id" = \
        "2:confirmed:$slw_guard:$slw_boot" ] &&
        slq_load_claimed "$slw_guard" "$slw_boot" &&
        slx_load "$slq_request" "$slw_boot" "$slw_guard" "$slq_digest" &&
        slj_load && [ "$slj_request:$slj_boot" = "$slq_request:$slw_boot" ] &&
        [ "${slj_old##*:}" = "$slq_base" ] && [ "$(slr_frontend)" = "$slx_frontend" ] || exit 1
    IFS=: read -r slw_port slw_pid slw_ticks slw_device slw_inode slw_elf slw_hash <<EOF
$slj_candidate
EOF
    [ "$slw_port:$slw_elf:$slw_hash" = "$slq_port:$slq_executable:$slq_profile" ] &&
        slq_record_matches "$slj_root/live-request.claimed" "$slq_generation" &&
        slx_exact "$slj_root/live-context" "$slx_generation" || exit 1

    case "$slj_phase" in
        committed) slw_expected=promoted;;
        prepared|switching|recovering|rolled_back) slw_expected=rolled_back;;
        verified) slw_expected=either;;
        *) exit 1;;
    esac
    slw_state=$(slc_change_route "$slq_request" "$slw_boot" "$slx_frontend" "$slj_old" \
        "$slj_candidate" "$slj_old_pointer" "$slx_base") || exit 1
    case "$slw_expected:$slw_state" in
        promoted:promoted|rolled_back:rolled_back|either:promoted|either:rolled_back) :;;
        *) exit 1;;
    esac
    slq_record_matches "$slj_root/live-request.claimed" "$slq_generation" &&
        slx_exact "$slj_root/live-context" "$slx_generation" &&
        slt_publish "$slq_request" "$slw_boot" "$slw_guard" "$slx_frontend" "$slx_base" "$slq_digest"
)
