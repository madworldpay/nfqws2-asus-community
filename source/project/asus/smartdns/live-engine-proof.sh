#!/bin/sh
# Source after live-journal.sh. Read-only engine callback for live recovery.
# The guardian records a single line in a protected engine-PORT.receipt only
# after launch and profile validation. The engine digest is the executable's
# SHA-256, not the package archive digest.

sle_number() {
    case "$1" in ''|*[!0-9]*) return 1;; esac
    [ "${#1}" -le "$2" ] &&
        case "$1" in 0|[1-9]*) return 0;; *) return 1;; esac
}

sle_digest() {
    case "$1" in ''|*[!0-9a-f]*) return 1;; esac
    [ "${#1}" = 64 ]
}

sle_ticks() {
    local line rest IFS=' '
    IFS= read -r line < "$1" || return 1
    [ "${line%% *}" = "$2" ] || return 1
    rest=${line##*) }
    [ "$rest" != "$line" ] || return 1
    set -- $rest
    case "${1:-}" in R|S|D|I) :;; *) return 1;; esac
    sle_number "${20:-}" 20 && [ "${20}" != 0 ] || return 1
    printf '%s\n' "${20}"
}

sle_loopback_address() { printf '0100007F:%04X\n' "$1"; }

sle_socket_pair() {
    # Read the guardian's network namespace. A PID in a different namespace
    # cannot prove a private loopback listener there merely by matching port.
    "$slj_bb" awk -v local_address="$1" -v wildcard="00000000:${1#*:}" '
        FNR==1 {if ($2!="local_address") bad=1; next}
        $3=="00000000:0000" &&
        ((FILENAME==ARGV[1] && $4=="0A") || (FILENAME==ARGV[2] && $4=="07")) {
            if ($2==wildcard) bad=1
            if ($2==local_address) {
                count[FILENAME]++
                inode[FILENAME]=$10
                if ($10 !~ /^[1-9][0-9]*$/ || length($10)>20) bad=1
            }
        }
        END {
            if (bad || count[ARGV[1]]!=1 || count[ARGV[2]]!=1) exit 1
            printf "%s %s\n",inode[ARGV[1]],inode[ARGV[2]]
        }
    ' /proc/net/tcp /proc/net/udp
}

sle_owns_pair() (
    local path link tcp="socket:[$2]" udp="socket:[$3]"
    # The guardian and the proof parser disable shell expansion. Only expand
    # this fixed directory prefix and numeric kernel FD entries.
    set +f
    for path in "$1"/fd/[0-9]*; do
        case "${path##*/}" in *[!0-9]*) continue;; esac
        link=$("$slj_bb" readlink "$path") || continue
        [ "$link" != "$tcp" ] || tcp=
        [ "$link" != "$udp" ] || udp=
        if [ -z "$tcp" ] && [ -z "$udp" ]; then exit 0;fi
    done
    exit 1
)

sle_executable_hash() {
    local tool resolved
    if "$slj_bb" sha256sum < /proc/self/fd/5; then return 0;fi
    for tool in /bin/sha256sum /usr/bin/sha256sum /usr/sbin/sha256sum; do
        [ -x "$tool" ] || continue
        resolved=$("$slj_bb" readlink -f "$tool") || continue
        case "$resolved" in
            /bin/*|/usr/bin/*|/usr/sbin/*)
                "$tool" < /proc/self/fd/5
                return $?;;
        esac
    done
    return 1
}

sle_receipt_matches() {
    [ -f /proc/self/fd/3 ] &&
        [ "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6 6<&3)" = "$3" ] &&
        printf '%s\n' "$2" | "$slj_bb" cmp -s /proc/self/fd/3 - &&
        [ "$(slj_stamp "$1" 256)" = "$3" ]
}

sle_executable_stamp() {
    local expected_dev=$1 expected_inode=$2 stamp mode IFS=' '
    [ -f /proc/self/fd/6 ] || return 1
    stamp=$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6) || return 1
    set -- $stamp
    [ "$#" = 8 ] && [ "$1" = "$slj_owner" ] && [ "$3" = 1 ] &&
        [ "$5" = "$expected_dev" ] && [ "$6" = "$expected_inode" ] &&
        sle_number "$4" 8 && [ "$4" -gt 0 ] && [ "$4" -le 8388608 ] || return 1
    case "$2" in ''|*[!0-7]*) return 1;; esac
    [ "${#2}" -le 4 ] || return 1
    mode=$((0$2))
    [ "$((mode & 07022))" = 0 ] && [ "$((mode & 0100))" -ne 0 ] || return 1
    printf '%s\n' "$stamp"
}

# slr_engine EXPECTED => echo exactly EXPECTED on fresh proof, otherwise fail.
# The per-callback subshell preserves the caller's lock and descriptors.
slr_engine() (
    local proof=${1:-} port pid ticks dev inode engine profile receipt receipt_stamp
    local named base address sockets latest pair_tcp pair_udp executable hash IFS
    [ "$#" = 1 ] && [ "${#proof}" -le 256 ] || exit 1
    set -f
    IFS=:
    set -- $proof
    IFS=' '
    [ "$#" = 7 ] && [ "$proof" = "$1:$2:$3:$4:$5:$6:$7" ] || exit 1
    port=$1;pid=$2;ticks=$3;dev=$4;inode=$5;engine=$6;profile=$7
    case "$port" in 6054|6055) :;; *) exit 1;; esac
    sle_number "$pid" 10 && [ "$pid" -gt 1 ] && [ "$pid" -le 2147483647 ] &&
        sle_number "$ticks" 20 && [ "$ticks" != 0 ] && sle_number "$dev" 20 &&
        sle_number "$inode" 20 && [ "$inode" != 0 ] &&
        sle_digest "$engine" && sle_digest "$profile" && slj_dir || exit 1
    receipt=$slj_root/engine-$port.receipt
    receipt_stamp=$(slj_stamp "$receipt" 256) || exit 1
    exec 3< "$receipt" || exit 1
    sle_receipt_matches "$receipt" "$proof" "$receipt_stamp" || exit 1

    named=/proc/$pid
    base=/proc/self/fd/4
    # A held proc directory never redirects to a later process at the
    # numeric PID. Its children become unreadable once this task is gone.
    exec 4< "$named" || exit 1
    [ "$(sle_ticks "$base/stat" "$pid")" = "$ticks" ] || exit 1
    exec 5< "$base/exe" || exit 1
    executable=$(sle_executable_stamp "$dev" "$inode" 6<&5) || exit 1

    address=$(sle_loopback_address "$port") || exit 1
    sockets=$(sle_socket_pair "$address") || exit 1
    pair_tcp=${sockets%% *};pair_udp=${sockets#* }
    sle_owns_pair "$base" "$pair_tcp" "$pair_udp" || exit 1
    hash=$(sle_executable_hash) && [ "$hash" = "$engine  -" ] || exit 1
    latest=$(sle_socket_pair "$address") && [ "$latest" = "$sockets" ] &&
        sle_owns_pair "$base" "$pair_tcp" "$pair_udp" || exit 1

    # Re-open exe to detect exec at unchanged start ticks. Comparing both
    # fstats also rejects an unlinked, changed, or replaced executable.
    exec 8< "$base/exe" || exit 1
    [ "$(sle_executable_stamp "$dev" "$inode" 6<&8)" = "$executable" ] &&
        [ "$(sle_executable_stamp "$dev" "$inode" 6<&5)" = "$executable" ] &&
        [ "$(sle_ticks "$base/stat" "$pid")" = "$ticks" ] &&
        [ "$(sle_ticks "$named/stat" "$pid")" = "$ticks" ] &&
        slj_dir && sle_receipt_matches "$receipt" "$proof" "$receipt_stamp" || exit 1
    printf '%s\n' "$proof"
) 2>/dev/null
