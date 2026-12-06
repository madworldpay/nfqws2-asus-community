#!/bin/sh
# Native and forwarding locks are held. These operations only certify a
# terminal cancellation. They never change the forwarding pointer or stop
# an engine. The original owner must handle any standby after PHP ACK.

slu_executable() { "$slj_bb" readlink "/proc/$1/exe"; }
slu_absent() { [ ! -e "$1" ] && [ ! -L "$1" ]; }

slu_identity_valid() {
    local dev=${1%:*} inode=${1##*:}
    [ "$1" = "$dev:$inode" ] && sla_decimal "$dev" zero && sla_decimal "$inode" positive
}

slu_exact() (
    local file=$1 line=$2 stamp=${3:-}
    if [ -z "$stamp" ]; then stamp=$(slj_stamp "$file" 2048) || exit 1;fi
    [ "$(slj_stamp "$file" 2048)" = "$stamp" ] && exec 6< "$file" &&
        [ "$(sla_held_stamp)" = "$stamp" ] &&
        printf '%s\n' "$line" | "$slj_bb" cmp -s /proc/self/fd/6 - &&
        [ "$(sla_held_stamp)" = "$stamp" ] && [ "$(slj_stamp "$file" 2048)" = "$stamp" ]
)

slu_collect() {
    local observed receipt stamp port pid ticks dev inode hash profile
    IFS= read -r observed < /proc/sys/kernel/random/boot_id &&
        [ "$observed" = "$slu_boot" ] && slj_dir &&
        slu_state_generation=$(slj_stamp "$slj_root/state" 16384) &&
        slg_guard_current "$slu_guard" "$slu_boot" &&
        slq_load_claimed "$slu_guard" "$slu_boot" &&
        slx_load "$slq_request" "$slu_boot" "$slu_guard" "$slq_digest" || return 1
    slu_request=$slq_request;slu_claim=$slq_digest;slu_runtime=$slx_base
    slu_frontend=$slx_frontend;slu_pointer=$sd_runtime_pointer
    slu_guard_identity=$sd_guard_pid:$sd_guard_ticks
    slu_claim_generation=$slq_generation;slu_context_generation=$slx_generation
    case "$sd_runtime_port:$slq_port" in 6054:6055|6055:6054) :;; *) return 1;; esac
    receipt=$slj_root/engine-$sd_runtime_port.receipt
    stamp=$(slj_stamp "$receipt" 256) && IFS= read -r slu_engine < "$receipt" &&
        slu_exact "$receipt" "$slu_engine" "$stamp" && sla_terminal_proofs "$slu_engine" "$slu_pointer" || return 1
    IFS=: read -r port pid ticks dev inode hash profile <<EOF
$slu_engine
EOF
    slu_port=$port;slu_pid=$pid;slu_ticks=$ticks;slu_profile=$profile
    [ "$profile" = "$slq_base" ] && slu_current
}

slu_current() {
    local observed
    [ "$(slj_stamp "$slj_root/state" 16384)" = "$slu_state_generation" ] &&
        slg_guard_current "$slu_guard" "$slu_boot" &&
        [ "$sd_guard_pid:$sd_guard_ticks" = "$slu_guard_identity" ] &&
        [ "$sd_runtime_request_id:$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_profile_hash" = \
            "$slu_runtime:$slu_port:$slu_pid:$slu_ticks:$slu_profile" ] &&
        [ "$sd_runtime_pointer" = "$slu_pointer" ] &&
        observed=$(slu_executable "$slu_pid") && [ "$observed" = "$sd_runtime_exe" ] &&
        observed=$(slr_frontend) && [ "$observed" = "$slu_frontend" ] &&
        observed=$(slr_engine "$slu_engine") && [ "$observed" = "$slu_engine" ] &&
        [ "$(slr_pointer "$slr_directory/servers.conf")" = "$slu_pointer" ] &&
        slq_record_matches "$slj_root/live-request.claimed" "$slu_claim_generation" &&
        slx_exact "$slj_root/live-context" "$slu_context_generation" &&
        [ "$(slj_stamp "$slj_root/state" 16384)" = "$slu_state_generation" ]
}

slu_ready() { slu_current && slc_check_dns "$slu_runtime" "$slu_port" 53 && slu_current; }

slu_result_line() {
    printf '1\trolled_back\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        "$slu_request" "$slu_boot" "$slu_guard" "$slu_claim" "$slu_runtime" "$slu_engine" "$slu_pointer"
}

slu_handoff_line() {
    printf '2\tunchanged\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        "$slu_request" "$slu_boot" "$slu_guard" "$slu_claim" "$slu_runtime" "$slu_engine" "$slu_pointer" \
        "$slu_guard_identity" "$slu_state_generation" "$slu_claim_generation" "$slu_context_generation" "$1" "$2"
}

slu_stage() (
    local kind=$1 path suffix stamp identity line
    umask 077
    for suffix in 0 1 2 3; do
        path=$slj_root/.live-unchanged-$kind-$slu_request.$suffix.new
        if slu_absent "$path" && (set -C;: > "$path") 2>/dev/null; then
            stamp=$(slj_stamp "$path" 0) && exec 6<> "$path" &&
                [ "$(sla_held_stamp)" = "$stamp" ] || exit 1
            identity=$(slj_stat -Lc '%d:%i' /proc/self/fd/6) || exit 1
            case "$kind" in
                result) line=$(slu_result_line);;
                handoff) line=$(slu_handoff_line "$slu_result_identity" "$identity");;
                *) exit 1;;
            esac
            printf '%s\n' "$line" >&6 && slj_sync "$path" && slj_sync "$slj_root" &&
                [ "$(slj_stat -c '%d:%i' "$path")" = "$identity" ] && slu_exact "$path" "$line" || exit 1
            printf '%s\t%s\n' "$path" "$identity"
            exit 0
        fi
    done
    exit 1
)

slu_result_matches() {
    [ "$(slj_stat -c '%d:%i' "$1")" = "$slu_result_identity" ] &&
        slu_exact "$1" "$(slu_result_line)" &&
        [ "$(slj_stat -c '%d:%i' "$1")" = "$slu_result_identity" ]
}

slu_handoff_matches() {
    [ "$(slj_stat -c '%d:%i' "$slu_ledger")" = "$slu_handoff_identity" ] &&
        slu_exact "$slu_ledger" "$(slu_handoff_line "$slu_result_identity" "$slu_handoff_identity")" "$slu_handoff_generation"
}

slu_read_handoff() {
    local row prefix wanted=${1:-}
    slu_handoff_generation=$(slj_stamp "$slu_ledger" 2048) && IFS= read -r row < "$slu_ledger" || return 1
    case "$row" in "2${slu_tab}unchanged${slu_tab}"*) :;; *) return 1;; esac
    slu_handoff_identity=${row##*"$slu_tab"};prefix=${row%"$slu_tab"*}
    slu_result_identity=${prefix##*"$slu_tab"}
    { [ -z "$wanted" ] || [ "$slu_handoff_identity" = "$wanted" ]; } &&
        slu_identity_valid "$slu_handoff_identity" && slu_identity_valid "$slu_result_identity" &&
        [ "$slu_handoff_identity" != "$slu_result_identity" ] && slu_handoff_matches
}

# slu_publish GUARD BOOT. A previously accepted claim may be expired.
slu_publish() (
    local slu_guard=${1:-} slu_boot=${2:-} slu_ledger=$slj_root/live-handoff slu_result=$slj_root/live-result
    local slu_tab stage pair result_stage candidate slot expected_handoff=''
    local slu_request slu_claim slu_runtime slu_frontend slu_pointer slu_engine slu_port slu_pid slu_ticks slu_profile
    local slu_state_generation slu_claim_generation slu_context_generation slu_guard_identity
    local slu_result_identity slu_handoff_identity slu_handoff_generation
    [ "$#" = 2 ] && slj_lock && slu_collect || exit 1
    slu_tab=$(printf '\t')
    if slu_absent "$slu_ledger"; then
        slu_absent "$slu_result" && slu_absent "$slj_root/live-ack" && slu_ready || exit 1
        pair=$(slu_stage result) || exit 1
        result_stage=${pair%%"$slu_tab"*};slu_result_identity=${pair##*"$slu_tab"}
        pair=$(slu_stage handoff) || exit 1
        stage=${pair%%"$slu_tab"*};slu_handoff_identity=${pair##*"$slu_tab"}
        expected_handoff=$slu_handoff_identity
        slu_current && slj_assert_lock && slu_result_matches "$result_stage" &&
            [ "$(slj_stat -c '%d:%i' "$stage")" = "$slu_handoff_identity" ] &&
            slu_exact "$stage" "$(slu_handoff_line "$slu_result_identity" "$slu_handoff_identity")" &&
            slu_absent "$slu_ledger" && slu_absent "$slu_result" &&
            "$slj_bb" mv "$stage" "$slu_ledger" && slj_sync "$slj_root" || exit 1
    fi
    slu_read_handoff "$expected_handoff" && slj_sync "$slu_ledger" && slj_sync "$slj_root" && slu_ready || exit 1
    if slu_absent "$slu_result"; then
        slu_absent "$slj_root/live-ack" || exit 1
        result_stage=
        for slot in 0 1 2 3; do
            candidate=$slj_root/.live-unchanged-result-$slu_request.$slot.new
            if slu_result_matches "$candidate" 2>/dev/null; then result_stage=$candidate;break;fi
        done
        [ -n "$result_stage" ] && slu_handoff_matches && slj_assert_lock &&
            slu_result_matches "$result_stage" && slu_absent "$slu_result" &&
            "$slj_bb" mv "$result_stage" "$slu_result" || exit 1
    fi
    slu_result_matches "$slu_result" && slj_sync "$slu_result" && slj_sync "$slj_root" &&
        slu_handoff_matches && slu_result_matches "$slu_result" && slu_current || exit 1
    printf '%s\n' rolled_back
) 2>/dev/null

slu_ack_matches() {
    sla_read "$slu_request" "$slu_boot" "$slu_guard" "$slu_claim" &&
        [ "$sla_phase" = rolled_back ] && [ "$sla_runtime_request" = "$slu_runtime" ] &&
        [ "$sla_engine" = "$slu_engine" ] && [ "$sla_pointer" = "$slu_pointer" ] &&
        [ "$sla_result_device:$sla_result_inode" = "$slu_result_identity" ]
}

# slu_verify_acked GUARD BOOT. Successful read-only output is the claimed
# request, old runtime request, old engine, old pointer, and standby port.
slu_verify_acked() (
    local slu_guard=${1:-} slu_boot=${2:-} slu_ledger=$slj_root/live-handoff slu_result=$slj_root/live-result
    local slu_tab verify_ack
    local slu_request slu_claim slu_runtime slu_frontend slu_pointer slu_engine slu_port slu_pid slu_ticks slu_profile
    local slu_state_generation slu_claim_generation slu_context_generation slu_guard_identity
    local slu_result_identity slu_handoff_identity slu_handoff_generation
    [ "$#" = 2 ] && slu_collect || exit 1
    slu_tab=$(printf '\t')
    slu_read_handoff && slu_result_matches "$slu_result" && slu_ack_matches || exit 1
    verify_ack=$sla_ack_generation
    slu_ready && slu_handoff_matches && slu_result_matches "$slu_result" &&
        slu_ack_matches && [ "$sla_ack_generation" = "$verify_ack" ] || exit 1
    printf '%s\t%s\t%s\t%s\t%s\n' "$slu_request" "$slu_runtime" "$slu_engine" "$slu_pointer" "$slq_port"
) 2>/dev/null
