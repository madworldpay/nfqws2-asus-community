#!/bin/sh
# Source after live-journal.sh, live-engine-proof.sh and live-recover.sh.
# The direct guardian holds its native state and forwarding locks. Its
# slv_selected_acked callback proves the exact selected route and PHP ACK.

# A caller may provide a protected native implementation after sourcing
# this file. It must signal the process represented by the inherited proc
# directory FD, never interpret it or another argument as a numeric PID.
# Kernels without a safe stop primitive leave the displaced engine intact.
slv_term_held() { return 1; }

slv_fail() { printf '%s\n' "$1";exit 1; }

slv_process() {
    local proc=$1 expected_pid=$2 expected_ticks=$3 parent=${4:-} line rest IFS=' '
    IFS= read -r line < "$proc/stat" || return 1
    [ "${line%% *}" = "$expected_pid" ] || return 1
    rest=${line##*) }
    [ "$rest" != "$line" ] || return 1
    set -- $rest
    sle_number "${20:-}" 20 || return 1
    if [ "${20}" != "$expected_ticks" ] || [ "$1" = Z ] || [ "$1" = X ]; then
        printf '%s\n' gone
        return 0
    fi
    [ -z "$parent" ] || [ "$2" = "$parent" ] || return 1
    case "$1" in R|S|D|I) printf '%s\n' live;; *) return 1;; esac
}

slv_named_process() {
    if [ -d "$named" ]; then slv_process "$named" "$pid" "$ticks";else printf '%s\n' gone;fi
}

# slv_engine_owned PROC_FD EXPECTED_PID START_TICKS. A trusted supervisor
# integration can replace this function after sourcing. The default only
# recognizes the guardian's own immediate child through the held proc FD.
slv_engine_owned() {
    [ "$#" = 3 ] && [ "$1" = 4 ] &&
        [ "$(slv_process "/proc/self/fd/$1" "$2" "$3" "$$")" = live ]
}

# Any TCP listener or UDP socket on this local port makes the slot busy.
# TCP connections already closing can outlive a removed listening socket.
slv_port_empty() {
    local address
    address=$(sle_loopback_address "$1") || return 1
    set -- /proc/net/tcp /proc/net/udp
    if [ -e /proc/net/tcp6 ] || [ -e /proc/net/udp6 ]; then
        set -- "$@" /proc/net/tcp6 /proc/net/udp6
    fi
    "$slj_bb" awk -v suffix=":${address##*:}" -v files="$#" '
        FNR==1 {if ($2!="local_address") bad=1; headers++; next}
        substr($2,length($2)-4)==suffix && ($4=="0A" || FILENAME~/\/udp6?$/) {busy=1}
        END {exit (bad || busy || headers!=files)}
    ' "$@"
}

slv_selection_matches() {
    slj_record_matches "$slj_root/live-handoff" "$slj_generation" &&
        slv_selected_acked "$selected" "$displaced" >/dev/null &&
        slr_same_engine "$selected" &&
        [ "$(slr_pointer "$slr_directory/servers.conf")" = "$pointer" ] &&
        slj_record_matches "$slj_root/live-handoff" "$slj_generation"
}

slv_can_stop() {
    slv_engine_owned 4 "$pid" "$ticks" >/dev/null &&
        slr_same_engine "$displaced" && slv_selection_matches &&
        sle_receipt_matches "$receipt" "$displaced" "$receipt_stamp" &&
        exec 5< /proc/self/fd/4/exe || return 1
    sle_executable_stamp "$dev" "$inode" 6<&5 >/dev/null &&
        slv_engine_owned 4 "$pid" "$ticks" >/dev/null &&
        [ "$(slv_process /proc/self/fd/4 "$pid" "$ticks")" = live ] && [ "$(slv_named_process)" = live ]
}

# slv_stop_displaced SELECTED_ENGINE DISPLACED_ENGINE
# Prints retired only after the displaced listener is gone, its slot is
# empty, and its own exact receipt has been removed. The other transaction
# receipts remain for the coordinator. Only a graceful TERM is attempted.
slv_stop_displaced() (
    local selected=${1:-} displaced=${2:-} boot pointer port pid ticks dev inode hash profile
    local receipt receipt_stamp='' named state tries=0
    set -f
    [ "$#" = 2 ] && [ "$selected" != "$displaced" ] && slj_dir &&
        IFS= read -r boot < /proc/sys/kernel/random/boot_id &&
        slj_load && [ "$slj_boot" = "$boot" ] || slv_fail conflict
    case "$slj_phase" in
        committed)
            [ "$selected" = "$slj_candidate" ] && [ "$displaced" = "$slj_old" ] || slv_fail conflict
            pointer=$slj_candidate_pointer;;
        rolled_back)
            [ "$selected" = "$slj_old" ] && [ "$displaced" = "$slj_candidate" ] || slv_fail conflict
            pointer=$slj_restore_pointer
            if [ "$pointer" = - ]; then pointer=$slj_old_pointer;fi;;
        *) slv_fail conflict;;
    esac
    IFS=: read -r port pid ticks dev inode hash profile <<EOF
$displaced
EOF
    receipt=$slj_root/engine-$port.receipt
    named=/proc/$pid
    if [ -e "$receipt" ] || [ -L "$receipt" ]; then
        receipt_stamp=$(slj_stamp "$receipt" 256) && exec 3< "$receipt" &&
            sle_receipt_matches "$receipt" "$displaced" "$receipt_stamp" || slv_fail conflict
    fi
    slv_selection_matches || slv_fail conflict
    state=$(slv_named_process) || slv_fail conflict
    if [ "$state" = live ]; then
        [ -n "$receipt_stamp" ] && exec 4< "$named" || slv_fail conflict
        slv_can_stop || slv_fail conflict
        if ! slv_term_held 4 >/dev/null && [ "$(slv_named_process)" != gone ]; then
            slv_fail stop_unavailable
        fi
        while [ "$(slv_named_process)" != gone ]; do
            [ "$tries" -lt 10 ] || slv_fail unverified
            "$slj_bb" usleep 200000 || "$slj_bb" sleep 1 || slv_fail unverified
            tries=$((tries+1))
        done
    fi
    slv_selection_matches && [ "$(slv_named_process)" = gone ] && slv_port_empty "$port" || slv_fail conflict
    if [ -n "$receipt_stamp" ]; then
        sle_receipt_matches "$receipt" "$displaced" "$receipt_stamp" || slv_fail conflict
        "$slj_bb" rm "$receipt" || slv_fail unverified
    elif [ -e "$receipt" ] || [ -L "$receipt" ]; then
        slv_fail conflict
    fi
    slj_sync "$slj_root" || slv_fail unverified
    printf '%s\n' retired
) 2>/dev/null
