#!/bin/sh
# Source after live-journal.sh and live-engine-proof.sh. The guardian owns
# the native and forwarding locks and supplies the trusted launch metadata.

sle_record_stamp() {
    local name=$1 links=$2 size=$3 stamp IFS=' '
    [ -f "$name" ] && [ ! -L "$name" ] || return 1
    stamp=$(slj_stat -c '%u %a %h %s %d %i %Y %Z' "$name") || return 1
    set -- $stamp
    [ "$#" = 8 ] && [ "$1" = "$slj_owner" ] && [ "$2" = 600 ] &&
        [ "$3" = "$links" ] && [ "$4" = "$size" ] || return 1
    printf '%s\n' "$stamp"
}

# Verify the protected name and the descriptor acquired for the stage.
sle_record_exact() {
    local name=$1 proof=$2 links=$3 stamp size
    size=$((${#proof} + 1))
    stamp=$(sle_record_stamp "$name" "$links" "$size") || return 1
    [ "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6 6<&3)" = "$stamp" ] &&
        printf '%s\n' "$proof" | "$slj_bb" cmp -s /proc/self/fd/3 - &&
        [ "$(sle_record_stamp "$name" "$links" "$size")" = "$stamp" ] || return 1
    printf '%s\n' "$stamp"
}

sle_record_still_live() (
    local pid=$1 ticks=$2 dev=$3 inode=$4 exe=$5 address=$6 sockets=$7
    local base=/proc/self/fd/4
    [ "$(sle_socket_pair "$address")" = "$sockets" ] &&
        sle_owns_pair "$base" "${sockets%% *}" "${sockets#* }" &&
        exec 8< "$base/exe" || exit 1
    [ "$(sle_executable_stamp "$dev" "$inode" 6<&8)" = "$exe" ] &&
        [ "$(sle_executable_stamp "$dev" "$inode" 6<&5)" = "$exe" ] &&
        [ "$(sle_ticks "$base/stat" "$pid")" = "$ticks" ] &&
        [ "$(sle_ticks "/proc/$pid/stat" "$pid")" = "$ticks" ]
)

sle_record_cleanup_stage() {
    # Never remove a final receipt or an already-linked stage here.
    if [ -n "$sler_temp_path" ] && [ -n "$sler_temp_identity" ] && slj_dir &&
        slj_stamp "$sler_temp_path" 256 >/dev/null &&
        [ "$(slj_stat -c '%d:%i' "$sler_temp_path")" = "$sler_temp_identity" ]; then
        "$slj_bb" rm "$sler_temp_path"
    fi
}

# sle_record PORT PID START_TICKS EXECUTABLE_SHA256 PROFILE_SHA256
# Prints the exact slr_engine proof after a durable publication and readback.
# A failed publication emits no proof. A prior exact receipt can be retried.
sle_record() (
    local port=${1:-} pid=${2:-} ticks=${3:-} engine=${4:-} profile=${5:-}
    local dev inode executable address sockets hash proof receipt stage stamp
    local base=/proc/self/fd/4 IFS=' '
    [ "$#" = 5 ] || exit 1
    case "$port" in 6054|6055) :;; *) exit 1;; esac
    sle_number "$pid" 10 && [ "$pid" -gt 1 ] && [ "$pid" -le 2147483647 ] &&
        sle_number "$ticks" 20 && [ "$ticks" != 0 ] &&
        sle_digest "$engine" && sle_digest "$profile" && slj_dir || exit 1
    set -f
    umask 077

    exec 4< "/proc/$pid" || exit 1
    [ "$(sle_ticks "$base/stat" "$pid")" = "$ticks" ] || exit 1
    exec 5< "$base/exe" || exit 1
    executable=$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6 6<&5) || exit 1
    set -- $executable
    [ "$#" = 8 ] && sle_number "$5" 20 && sle_number "$6" 20 && [ "$6" != 0 ] || exit 1
    dev=$5;inode=$6
    [ "$(sle_executable_stamp "$dev" "$inode" 6<&5)" = "$executable" ] || exit 1
    proof=$port:$pid:$ticks:$dev:$inode:$engine:$profile
    receipt=$slj_root/engine-$port.receipt
    stage=$slj_root/.engine-$port.$pid.$ticks.new

    if slj_stamp "$receipt" 256 >/dev/null && [ "$(slr_engine "$proof")" = "$proof" ]; then
        slj_sync "$receipt" && slj_sync "$slj_root" || exit 1
        slr_engine "$proof"
        exit $?
    fi

    address=$(sle_loopback_address "$port") || exit 1
    sockets=$(sle_socket_pair "$address") || exit 1
    sle_owns_pair "$base" "${sockets%% *}" "${sockets#* }" || exit 1
    hash=$(sle_executable_hash) && [ "$hash" = "$engine  -" ] || exit 1

    # Keep trap state in this subshell. Older ash unwinds locals before EXIT.
    sler_temp_path=
    sler_temp_identity=
    trap 'sle_record_cleanup_stage' EXIT
    if [ ! -e "$stage" ] && [ ! -L "$stage" ]; then
        [ ! -e "$receipt" ] && [ ! -L "$receipt" ] || exit 1
        (set -C; : > "$stage") || exit 1
        sler_temp_path=$stage
        sler_temp_identity=$(slj_stat -c '%d:%i' "$stage") || exit 1
        stamp=$(slj_stamp "$stage" 0) || exit 1
        exec 3<> "$stage" || exit 1
        [ "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6 6<&3)" = "$stamp" ] &&
            [ "$(slj_stat -Lc '%d:%i' /proc/self/fd/6 6<&3)" = "$sler_temp_identity" ] &&
            printf '%s\n' "$proof" >&3 || exit 1
    else
        [ -f "$stage" ] && [ ! -L "$stage" ] || exit 1
        exec 3< "$stage" || exit 1
    fi

    if [ ! -e "$receipt" ] && [ ! -L "$receipt" ]; then
        sle_record_exact "$stage" "$proof" 1 >/dev/null && slj_sync "$stage" &&
            sle_record_still_live "$pid" "$ticks" "$dev" "$inode" "$executable" "$address" "$sockets" &&
            slj_dir && sle_record_exact "$stage" "$proof" 1 >/dev/null || exit 1
        # A hard link publishes the complete contents atomically without
        # replacing an existing entry. -T also refuses a racing directory.
        "$slj_bb" ln -nT "$stage" "$receipt" || exit 1
    else
        sle_record_still_live "$pid" "$ticks" "$dev" "$inode" "$executable" "$address" "$sockets" &&
            slj_dir || exit 1
    fi

    # A retry may find both links after an interrupted publication. Drop
    # only the exact stage paired with the receipt and our held descriptor.
    stamp=$(sle_record_exact "$stage" "$proof" 2) &&
        [ "$(sle_record_exact "$receipt" "$proof" 2)" = "$stamp" ] &&
        "$slj_bb" rm "$stage" &&
        slj_sync "$receipt" && slj_sync "$slj_root" || exit 1
    sler_temp_path=
    slr_engine "$proof"
) 2>/dev/null
