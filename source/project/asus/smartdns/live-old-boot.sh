#!/bin/sh
# Caller holds the native state lock. No previous-boot PID is signalled.
sdb_files='live-request:512 live-request.claimed:512 live-context:512 live-handoff:2048 live-result:1024 live-ack:256 live-cleanup:4096 live-restore:256 engine-6054.receipt:256 engine-6055.receipt:256'

sdb_present() { [ -e "$slj_root/$1" ] || [ -L "$slj_root/$1" ]; }

sdb_engine_state() {
    local port pid ticks dev inode elf profile
    sla_terminal_proofs "$1" "$sd_runtime_pointer" || return 1
    IFS=: read -r port pid ticks dev inode elf profile <<EOF
$1
EOF
    [ "$port:$pid:$ticks:$profile" = "$sd_runtime_port:$sd_runtime_pid:$sd_runtime_ticks:$sd_profile_hash" ]
}

sdb_handoff() {
    local slu_ledger=$slj_root/live-handoff slu_tab=$sdb_tab row schema kind
    local slu_request slu_boot slu_guard slu_claim slu_runtime slu_engine slu_pointer
    local slu_guard_identity slu_state_generation slu_claim_generation slu_context_generation
    local slu_result_identity slu_handoff_identity slu_handoff_generation
    if slj_load; then
        [ "$slj_request:$slj_boot" = "$slq_request:$sdb_old_boot" ] &&
            [ "${slj_old##*:}" = "$slq_base" ] &&
            [ "${slj_candidate#*:*:*:*:*:}" = "$slq_executable:$slq_profile" ] &&
            [ "${slj_candidate%%:*}" = "$slq_port" ] || return 1
        sdb_previous_engine=$slj_old;sdb_candidate_engine=$slj_candidate
        case "$sd_runtime_request_id" in
            "$slq_request")
                [ "$slj_phase:$sd_runtime_pointer" = "committed:$slj_candidate_pointer" ] &&
                    sdb_engine_state "$slj_candidate" || return 1;;
            "$slx_base")
                { [ "$sd_runtime_pointer" = "$slj_old_pointer" ] ||
                    [ "$sd_runtime_pointer" = "$slj_restore_pointer" ]; } && sdb_engine_state "$slj_old" || return 1;;
            *) return 1;;
        esac
        sdb_result_phase=$slj_phase
        case "$slj_phase" in
            committed) sdb_result_engine=$slj_candidate;sdb_result_runtime=$slq_request;sdb_result_pointer=$slj_candidate_pointer;;
            rolled_back) sdb_result_engine=$slj_old;sdb_result_runtime=$slx_base;sdb_result_pointer=$slj_restore_pointer
                if [ "$sdb_result_pointer" = - ]; then sdb_result_pointer=$slj_old_pointer;fi;;
        esac
        return 0
    fi
    # An unchanged handoff deliberately has no candidate process proof.
    IFS= read -r row < "$slu_ledger" || return 1
    IFS="$sdb_tab" read -r schema kind slu_request slu_boot slu_guard slu_claim slu_runtime slu_engine slu_pointer \
        slu_guard_identity slu_state_generation slu_claim_generation slu_context_generation \
        slu_result_identity slu_handoff_identity <<EOF
$row
EOF
    [ "$schema:$kind:$slu_request:$slu_boot:$slu_guard:$slu_claim:$slu_runtime" = \
        "2:unchanged:$slq_request:$sdb_old_boot:$sd_request_id:$slq_digest:$slx_base" ] &&
        [ "$slu_runtime:$slu_pointer" = "$sd_runtime_request_id:$sd_runtime_pointer" ] &&
        [ "$slu_guard_identity" = "$sd_guard_pid:$sd_guard_ticks" ] &&
        [ "$slu_claim_generation:$slu_context_generation" = "$slq_generation:$slx_generation" ] &&
        slu_read_handoff && sdb_engine_state "$slu_engine" || return 1
    sdb_previous_engine=$slu_engine;sdb_result_phase=rolled_back;sdb_result_engine=$slu_engine
    sdb_result_runtime=$slu_runtime;sdb_result_pointer=$slu_pointer;sdb_result_inode=$slu_result_identity
}

sdb_stale_records() {
    local mail= claimed= name proof stamp port candidate claim_bytes=- result_bytes=- ack_bytes=-
    local sdb_previous_engine='' sdb_candidate_engine='' sdb_result_phase='' sdb_result_engine=''
    local sdb_result_runtime='' sdb_result_pointer='' sdb_result_inode=''
    local slk_marker=$slj_root/live-cleanup slk_tab=$sdb_tab slk_newline=$sdb_newline
    local slk_marker_proof slk_plan slk_boot slk_request slk_active_request slk_engine slk_pointer slk_cursor
    if sdb_present live-request.claimed; then mail=live-request.claimed;claimed=yes;fi
    if sdb_present live-request; then [ -z "$mail" ] || return 1;mail=live-request;fi
    if [ -n "$mail" ]; then
        slq_load_binding "$slj_root/$mail" "$sd_request_id" "$sdb_old_boot" || return 1
        claim_bytes=$(slq_line) || return 1
        if [ "$sd_runtime_request_id" = "$slq_request" ]; then
            [ "$claimed:$sd_profile_hash:$sd_runtime_port" = "yes:$slq_profile:$slq_port" ] || return 1
        else
            [ "$sd_profile_hash" = "$slq_base" ] && [ "$sd_runtime_port" != "$slq_port" ] || return 1
        fi
    fi
    if sdb_present live-cleanup; then
        # A previous acknowledged cleanup can already have removed the claim
        # and some terminal files. Verify its exact surviving rows instead.
        [ "$mail" != live-request ] && slk_load_marker &&
            [ "$slk_boot:$slk_active_request:$slk_pointer" = "$sdb_old_boot:$sd_runtime_request_id:$sd_runtime_pointer" ] &&
            sdb_engine_state "$slk_engine" && slk_check_plan "$slk_cursor" replay || return 1
        if [ -n "$mail" ]; then [ "$slk_request" = "$slq_request" ] || return 1;fi
    else
        if sdb_present live-context; then
            [ -n "$mail" ] && slx_load "$slq_request" "$sdb_old_boot" "$sd_request_id" "$slq_digest" || return 1
            case "$sd_runtime_request_id" in "$slx_base"|"$slq_request") :;; *) return 1;; esac
        elif [ -n "$claimed" ]; then return 1;fi
        if sdb_present live-handoff; then
            [ -n "$claimed" ] && sdb_present live-context && sdb_handoff || return 1
        fi
        if sdb_present live-result; then
            case "$sdb_result_phase" in committed|rolled_back) :;; *) return 1;; esac
            [ "$sdb_result_runtime:$sdb_result_pointer" = "$sd_runtime_request_id:$sd_runtime_pointer" ] &&
                sdb_engine_state "$sdb_result_engine" || return 1
            result_bytes=$(printf '1\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s' "$sdb_result_phase" "$slq_request" \
                "$sdb_old_boot" "$sd_request_id" "$slq_digest" "$sdb_result_runtime" "$sdb_result_engine" "$sdb_result_pointer")
            if [ -n "$sdb_result_inode" ]; then
                [ "$(slj_stat -c '%d:%i' "$slj_root/live-result")" = "$sdb_result_inode" ] || return 1
            fi
            stamp=$(slj_stamp "$slj_root/live-result" 1024) &&
                printf '%s\n' "$result_bytes" | "$slj_bb" cmp -s "$slj_root/live-result" - &&
                [ "$stamp" = "$(slj_stamp "$slj_root/live-result" 1024)" ] || return 1
        fi
        if sdb_present live-ack; then
            [ "$result_bytes" != - ] && sla_read "$slq_request" "$sdb_old_boot" "$sd_request_id" "$slq_digest" || return 1
            ack_bytes=$(printf '1\t%s\t%s\t%s\t%s\t%s\t%s' "$slq_request" "$sdb_old_boot" "$sd_request_id" \
                "$sla_result_sha256" "$sla_result_device" "$sla_result_inode")
        fi
    fi
    if sdb_present live-restore; then slb_restore_mark_matches || return 1;fi
    for port in 6054 6055; do
        name=$slj_root/engine-$port.receipt
        sdb_present "engine-$port.receipt" || continue
        stamp=$(slj_stamp "$name" 256) && IFS= read -r proof < "$name" &&
            [ "${proof%%:*}" = "$port" ] && sle_receipt_matches "$name" "$proof" "$stamp" 3< "$name" || return 1
        if [ "$port" = "$sd_runtime_port" ]; then
            sdb_engine_state "$proof" || return 1
        else
            candidate=${proof#*:*:*:*:*:}
            if [ "$proof" = "$sdb_previous_engine" ] || [ "$proof" = "$sdb_candidate_engine" ]; then :
            elif [ -n "$claimed" ] && [ "$port:$candidate" = "$slq_port:$slq_executable:$slq_profile" ]; then
                local pointer_hash
                pointer_hash=$(printf 'server=127.0.0.1#%s\n' "$port" | "$slj_bb" sha256sum) || return 1
                sla_terminal_proofs "$proof" "0:1:${pointer_hash%% *}" || return 1
            else return 1;fi
        fi
    done
    if [ "$result_bytes" = - ] && sdb_present live-result; then result_bytes=$("$slj_bb" cat "$slj_root/live-result") || return 1;fi
    if [ "$ack_bytes" = - ] && sdb_present live-ack; then ack_bytes=$("$slj_bb" cat "$slj_root/live-ack") || return 1;fi
    printf 'claim\t%s\nresult\t%s\nack\t%s\n' "$claim_bytes" "$result_bytes" "$ack_bytes"
}

sdb_layout() {
    local spec name proof
    for spec in $sdb_files; do
        name=${spec%:*};proof=-
        if sdb_present "$name"; then proof=$(slk_fingerprint "$slj_root/$name" "${spec##*:}") || return 1;fi
        printf '%s\t%s\n' "$name" "$proof"
    done
}

sdb_check_layout() {
    local spec name row stamp digest proof
    for spec in $sdb_files; do
        name=${spec%:*}
        IFS="$sdb_tab" read -r row stamp digest || return 1
        [ "$row" = "$name" ] || return 1
        if [ "$stamp" = - ]; then
            ! sdb_present "$name" && [ -z "$digest" ] || return 1
        elif sdb_present "$name"; then
            proof=$(slk_fingerprint "$slj_root/$name" "${spec##*:}") || return 1
            [ "$proof" = "$stamp$sdb_tab$digest" ] || return 1
        fi
    done <<EOF
$sdb_plan
EOF
}

sdb_valid_layout() {
    printf '%s\n' "$sdb_plan" | "$slj_bb" awk -F '\t' -v specs="$sdb_files" -v owner="$slj_owner" '
        BEGIN { count=split(specs, rows, " ") }
        NR<=count {
            split(rows[NR], spec, ":")
            if ($1!=spec[1]) bad=1
            if (NF==2 && $2=="-") next
            if (NF!=3 || length($3)!=64 || $3!~/^[0-9a-f]+$/ || split($2, stat, " ")!=8 ||
                stat[1]!=owner || stat[2]!="600" || stat[3]!="1" || stat[4]>spec[2]) bad=1
            for (i=1;i<=8;i++) if (stat[i]!~/^[0-9]+$/) bad=1
            next
        }
        NR==count+1 { if ($1!="claim") bad=1; next }
        NR==count+2 { if ($1!="result") bad=1; next }
        NR==count+3 { if ($1!="ack") bad=1; next }
        END { exit (bad || NR!=count+3) }'
}

sdb_scope() {
    local current
    IFS= read -r current < /proc/sys/kernel/random/boot_id && [ "$current" = "$sd_current_boot" ] &&
        sd_state_load && [ "$sd_boot_id" = "$sdb_old_boot" ] && [ "$sd_request_id" = "$sdb_request" ] &&
        [ "$sd_runtime_request_id:$sd_profile_hash" = "$sdb_runtime:$sdb_profile" ] &&
        { [ -z "${sdb_state_stamp:-}" ] || [ "$(slk_fingerprint "$sd_root/state" 16384)" = "$sdb_state_stamp" ]; } &&
        [ "$sd_boot_id" != "$current" ] && [ ! -e "$slr_directory" ] && [ ! -L "$slr_directory" ] &&
        slv_port_empty 6054 && slv_port_empty 6055 && slj_assert_lock
}

sdb_stock() {
    local previous identity
    sdb_scope && sd_remove_hook && previous=$(sd_primary_identity) || return 1
    if ! sd_restored_config; then sd_restart_verified restored "$previous" || return 1;fi
    identity=$(sd_primary_identity) && sd_restored_config && sd_dns53 &&
        sd_protected "$sd_root/dns-probe" - &&
        "$sd_root/dns-probe" 127.0.0.1 53 example.com A tcp 2500 >/dev/null 2>&1 6>&- 7>&- 8>&- 9>&- &&
        [ "$(sd_primary_identity)" = "$identity" ] && sd_restored_config && sdb_scope || return 1
    sdb_primary=$identity
}

sdb_atomic() (
    local target=$1 expected=$2 temporary identity contents
    umask 077
    temporary=$slj_root/.stock-$target.$$.new
    slk_absent "$temporary" && (set -C;: > "$temporary") 2>/dev/null || exit 1
    identity=$(slj_stat -c '%d:%i' "$temporary") || exit 1
    trap 'if [ "$(slj_stat -c "%d:%i" "$temporary" 2>/dev/null)" = "$identity" ];then "$slj_bb" rm "$temporary";fi' EXIT
    contents=$("$slj_bb" cat) || exit 1
    if [ "$target" = live-stock.receipt ]; then
        contents=${contents%%"$sdb_newline"*}$sdb_tab$identity$sdb_newline${contents#*"$sdb_newline"}
    fi
    printf '%s\n' "$contents" > "$temporary" && slj_sync "$temporary" &&
        [ "$(slj_stat -c '%d:%i' "$temporary")" = "$identity" ] && sdb_scope || exit 1
    if [ "$expected" = - ]; then slk_absent "$slj_root/$target" || exit 1
    else [ "$(slk_fingerprint "$slj_root/$target" 16384)" = "$expected" ] || exit 1;fi
    "$slj_bb" mv -f "$temporary" "$slj_root/$target" && slj_sync "$slj_root" &&
        [ "$(slj_stat -c '%d:%i' "$slj_root/$target")" = "$identity" ] &&
        printf '%s\n' "$contents" | "$slj_bb" cmp -s "$slj_root/$target" -
)

# Native caller holds state.lock. On success stdout is a single TSV receipt
# for the matching old generation and verified stock DNS in this kernel boot.
sdb_cold_stock() (
    local sdb_request=$1 sdb_old_boot=$sd_boot_id sdb_runtime=$sd_runtime_request_id sdb_profile=$sd_profile_hash
    local sdb_tab sdb_newline='
' sdb_primary sdb_plan='' sdb_initial sdb_archive sdb_record=- sdb_prev_done=- sdb_state_stamp='' sdb_prior=-
    local receipt=live-stock.receipt done=live-stock.complete version boot guard runtime profile state_metadata state_hash prior identity
    local spec name row stamp fingerprint hash
    [ "$#" = 1 ] && [ "$sd_schema" = 2 ] && [ "$sd_request_id" = "$sdb_request" ] &&
        slq_boot_id "$sdb_old_boot" && [ "$sd_boot_id" != "$sd_current_boot" ] && slj_lock && sdb_scope || exit 1
    sdb_tab=$(printf '\t')
    # Stock recovery is independent of the validity of optional live artifacts.
    # Only the later evidence cleanup depends on the complete native bindings.
    sdb_stock || exit 1
    if sdb_present "$receipt"; then
        sdb_record=$(slk_fingerprint "$slj_root/$receipt" 16384) && sdb_archive=$("$slj_bb" cat "$slj_root/$receipt") &&
            printf '%s\n' "$sdb_archive" | "$slj_bb" cmp -s "$slj_root/$receipt" - &&
            [ "$(slk_fingerprint "$slj_root/$receipt" 16384)" = "$sdb_record" ] || exit 1
        IFS="$sdb_tab" read -r version boot guard runtime profile state_metadata state_hash prior identity <<EOF
$sdb_archive
EOF
        [ "$version" = 1 ] && slq_boot_id "$boot" && slq_hex "$guard" 32 && slq_hex "$runtime" 32 &&
            slq_hex "$profile" 64 && slq_hex "$state_hash" 64 && { [ "$prior" = - ] || slq_hex "$prior" 64; } &&
            [ "$identity" = "$(slj_stat -c '%d:%i' "$slj_root/$receipt")" ] || exit 1
        if [ "$version:$boot:$guard:$runtime:$profile" = "1:$sdb_old_boot:$sdb_request:$sdb_runtime:$sdb_profile" ]; then
            sdb_plan=${sdb_archive#*"$sdb_newline"}
            sdb_state_stamp=$state_metadata$sdb_tab$state_hash
            sdb_prior=$prior
            sdb_scope && sdb_valid_layout && sdb_check_layout || exit 1
        else
            hash=${sdb_record##*"$sdb_tab"}
            sdb_prev_done=$(slk_fingerprint "$slj_root/$done" 16384) &&
                printf '1\t%s\n' "$hash" | "$slj_bb" cmp -s "$slj_root/$done" - || exit 1
            sdb_prior=$hash
        fi
    elif sdb_present "$done"; then exit 1;fi
    if [ -z "${sdb_plan:-}" ]; then
        sdb_initial=$(sdb_layout) && sdb_archive=$(sdb_stale_records) && [ "$(sdb_layout)" = "$sdb_initial" ] || exit 1
        if [ "$sd_phase" != rolled_back ]; then sd_phase=rolled_back;sd_state_save || exit 1;fi
        slj_sync "$sd_root/state" && slj_sync "$sd_root" &&
            [ "$(sdb_layout)" = "$sdb_initial" ] || exit 1
        sdb_plan=$sdb_initial$sdb_newline$sdb_archive
        sdb_state_stamp=$(slk_fingerprint "$sd_root/state" 16384) && sdb_valid_layout || exit 1
        printf '1\t%s\t%s\t%s\t%s\t%s\t%s\n%s\n' "$sdb_old_boot" "$sdb_request" "$sdb_runtime" "$sdb_profile" \
            "$sdb_state_stamp" "$sdb_prior" "$sdb_plan" |
            sdb_atomic "$receipt" "$sdb_record" || exit 1
        sdb_record=$(slk_fingerprint "$slj_root/$receipt" 16384) || exit 1
    fi
    slj_sync "$slj_root/$receipt" && slj_sync "$slj_root" && sdb_check_layout || exit 1

    for spec in $sdb_files; do
        name=${spec%:*}
        IFS="$sdb_tab" read -r row stamp hash || exit 1
        [ "$row" = "$name" ] && sdb_scope &&
            [ "$(slk_fingerprint "$slj_root/$receipt" 16384)" = "$sdb_record" ] &&
            [ "$(sd_primary_identity)" = "$sdb_primary" ] && sd_restored_config || exit 1
        if sdb_present "$name"; then
            [ "$stamp" != - ] && fingerprint=$(slk_fingerprint "$slj_root/$name" "${spec##*:}") &&
                [ "$fingerprint" = "$stamp$sdb_tab$hash" ] && "$slj_bb" rm "$slj_root/$name" && slj_sync "$slj_root" || exit 1
        fi
    done <<EOF
$sdb_plan
EOF
    hash=${sdb_record##*"$sdb_tab"}
    if sdb_present "$done"; then
        sdb_prev_done=$(slk_fingerprint "$slj_root/$done" 16384) || exit 1
        if ! printf '1\t%s\n' "$hash" | "$slj_bb" cmp -s "$slj_root/$done" -; then
            [ "$sdb_prior" != - ] && printf '1\t%s\n' "$sdb_prior" | "$slj_bb" cmp -s "$slj_root/$done" - || exit 1
            printf '1\t%s\n' "$hash" | sdb_atomic "$done" "$sdb_prev_done" || exit 1
        fi
    else printf '1\t%s\n' "$hash" | sdb_atomic "$done" - || exit 1;fi
    for spec in $sdb_files; do ! sdb_present "${spec%:*}" || exit 1;done
    sdb_scope && sd_restored_config && [ "$(sd_primary_identity)" = "$sdb_primary" ] &&
        [ "$(slk_fingerprint "$slj_root/$receipt" 16384)" = "$sdb_record" ] &&
        printf '1\t%s\n' "$hash" | "$slj_bb" cmp -s "$slj_root/$done" - &&
        printf '1\t%s\t%s\t%s\t%s\t%s\t%s\n' "$sdb_old_boot" "$sd_current_boot" "$sdb_request" "$sdb_runtime" "$sdb_profile" "$hash"
) 2>/dev/null
