#!/bin/sh
# Source after live-journal.sh and live-request.sh. The caller holds the
# native state lock across reading the acknowledgement and any later action.

sla_decimal() {
    case "$1" in ''|*[!0-9]*) return 1;; esac
    case "$1" in 0) [ "$2" = zero ];return $?;; 0*) return 1;; esac
    [ "${#1}" -lt 20 ] ||
        { [ "${#1}" = 20 ] && [ "$1" \< 18446744073709551616 ]; }
}

sla_terminal_proofs() {
    local port pid ticks dev inode elf profile pointer_dev pointer_ino pointer_sha wanted
    IFS=: read -r port pid ticks dev inode elf profile <<EOF
$1
EOF
    case "$port" in
        6054) wanted=b970603984cb4ed66f573797b1fa28d84b908adb39343c2795fa9e18fccb2fd4;;
        6055) wanted=acc9ed4eb01ebaee8cc97482726c328c7aa5aa1f9d40e89da4d680d28ae61a96;;
        *) return 1;;
    esac
    [ "$1" = "$port:$pid:$ticks:$dev:$inode:$elf:$profile" ] &&
        sla_decimal "$pid" positive && [ "${#pid}" -le 10 ] &&
        [ "$pid" -gt 1 ] && [ "$pid" -le 2147483647 ] &&
        sla_decimal "$ticks" positive && sla_decimal "$dev" zero && sla_decimal "$inode" positive &&
        slq_hex "$elf" 64 && slq_hex "$profile" 64 || return 1
    IFS=: read -r pointer_dev pointer_ino pointer_sha <<EOF
$2
EOF
    [ "$2" = "$pointer_dev:$pointer_ino:$pointer_sha" ] &&
        sla_decimal "$pointer_dev" zero && sla_decimal "$pointer_ino" positive &&
        [ "$pointer_sha" = "$wanted" ]
}

sla_held_stamp() {
    slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6
}

# Read both fixed files with pinned descriptors. A same-byte replacement
# changes the named generation and cannot authorize the next operation.
sla_read_pair() (
    local request=${1:-} boot=${2:-} guard=${3:-} claim=${4:-}
    local ack=$slj_root/live-ack result=$slj_root/live-result ack_stamp result_stamp
    local ack_schema ack_request ack_boot ack_guard ack_sha ack_dev ack_inode
    local schema phase result_request result_boot result_guard result_claim runtime engine pointer
    local result_dev result_inode sum digest tab IFS=' '
    [ "$#" = 4 ] && slj_dir && slq_hex "$request" 32 && slq_hex "$guard" 32 &&
        [ "$request" != "$guard" ] && slq_boot_id "$boot" && slq_hex "$claim" 64 || exit 1
    set -f
    ack_stamp=$(slj_stamp "$ack" 256) && result_stamp=$(slj_stamp "$result" 1024) || exit 1
    set -- $result_stamp
    [ "$#" = 8 ] && sla_decimal "$5" zero && sla_decimal "$6" positive || exit 1
    result_dev=$5;result_inode=$6
    exec 4< "$ack" 5< "$result" || exit 1
    [ "$(sla_held_stamp 6<&4)" = "$ack_stamp" ] &&
        [ "$(sla_held_stamp 6<&5)" = "$result_stamp" ] || exit 1

    tab=$(printf '\t')
    IFS="$tab" read -r ack_schema ack_request ack_boot ack_guard ack_sha ack_dev ack_inode <&4 || exit 1
    [ "$ack_schema:$ack_request:$ack_boot:$ack_guard" = "1:$request:$boot:$guard" ] &&
        [ "$ack_dev:$ack_inode" = "$result_dev:$result_inode" ] && slq_hex "$ack_sha" 64 || exit 1
    IFS="$tab" read -r schema phase result_request result_boot result_guard result_claim runtime engine pointer <&5 || exit 1
    [ "$schema:$result_request:$result_boot:$result_guard:$result_claim" = "1:$request:$boot:$guard:$claim" ] &&
        slq_hex "$runtime" 32 && sla_terminal_proofs "$engine" "$pointer" || exit 1
    case "$phase" in
        committed) [ "$runtime" = "$request" ] || exit 1;;
        rolled_back) [ "$runtime" != "$request" ] || exit 1;;
        *) exit 1;;
    esac

    sum=$("$slj_bb" sha256sum < /proc/self/fd/5) || exit 1
    digest=${sum%% *}
    [ "$sum" = "$digest  -" ] && [ "$digest" = "$ack_sha" ] || exit 1
    printf '1\t%s\t%s\t%s\t%s\t%s\t%s\n' "$request" "$boot" "$guard" "$digest" "$result_dev" "$result_inode" |
        "$slj_bb" cmp -s /proc/self/fd/4 - || exit 1
    printf '1\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$phase" "$request" "$boot" "$guard" "$claim" "$runtime" "$engine" "$pointer" |
        "$slj_bb" cmp -s /proc/self/fd/5 - || exit 1

    slj_dir && [ "$(sla_held_stamp 6<&4)" = "$ack_stamp" ] &&
        [ "$(sla_held_stamp 6<&5)" = "$result_stamp" ] &&
        [ "$(slj_stamp "$ack" 256)" = "$ack_stamp" ] &&
        [ "$(slj_stamp "$result" 1024)" = "$result_stamp" ] || exit 1
    printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        "$ack_stamp" "$result_stamp" "$digest" "$result_dev" "$result_inode" "$phase" "$runtime" "$engine" "$pointer"
) 2>/dev/null

# sla_read REQUEST BOOT GUARD CLAIM_SHA256
# Exports a verified generation pair and terminal proof without consuming it.
sla_read() {
    local pair tab
    sla_ack_generation=;sla_result_generation=;sla_result_sha256=
    sla_result_device=;sla_result_inode=;sla_phase=;sla_runtime_request=
    sla_engine=;sla_pointer=
    pair=$(sla_read_pair "$@") || return 1
    tab=$(printf '\t')
    IFS="$tab" read -r sla_ack_generation sla_result_generation sla_result_sha256 \
        sla_result_device sla_result_inode sla_phase sla_runtime_request sla_engine sla_pointer <<EOF
$pair
EOF
}
