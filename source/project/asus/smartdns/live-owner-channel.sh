#!/bin/sh
# Source after live-journal.sh. The guardian owns the transaction locks.
# This channel addresses one direct child of a separately authenticated owner.

slo_request_id() {
    case "$1" in ''|*[!0-9a-f]*) return 1;; esac
    [ "${#1}" = 32 ]
}

slo_pid() {
    case "$1" in ''|0*|*[!0-9]*) return 1;; esac
    [ "${#1}" -le 10 ] && [ "$1" -gt 1 ] && [ "$1" -le 2147483647 ]
}

slo_ticks() {
    case "$1" in ''|0*|*[!0-9]*) return 1;; esac
    [ "${#1}" -le 20 ]
}

# Native stat-proof already reports FIFO and descriptor type bits. Do not
# use the journal adapter, which deliberately supports only files and dirs.
slo_stamp() (
    local mode=$1 operation=$2 path=$3 raw item IFS=' '
    raw=$("$slo_stat_binary" "$operation" "$path") || exit 1
    set -f
    set -- $raw
    [ "$#" = 8 ] && [ "$1" = "$slj_owner" ] && [ "$2" = "$mode" ] || exit 1
    [ "$mode" = 40700 ] || [ "$3" = 1 ] || exit 1
    for item in "$4" "$5" "$6"; do
        case "$item" in ''|*[!0-9]*) exit 1;; esac
        [ "${#item}" -le 20 ] || exit 1
    done
    [ "$6" != 0 ] || exit 1
    printf '%s\n' "$raw"
)

slo_identity() (
    local stamp IFS=' '
    stamp=$(slo_stamp "$@") || exit 1
    set -- $stamp
    printf '%s:%s\n' "$5" "$6"
)

# Private failure statuses: 21 means the repeated probe failed, 22 an
# invalid stamp, and 23 a returned stamp that does not prove a safe parent.
slo_parent_path() (
    local path=$1 raw mode IFS=' '
    case "$path" in
        /) exit 0;;
        /*/) exit 1;;
        /*) :;;
        *) exit 1;;
    esac
    set -f
    while [ "$path" != / ]; do
        # A failed stat command supplies no proof. Retry once before checking
        # the same strict permissions and ownership on the returned stamp.
        if ! raw=$("$slo_stat_binary" lstat "$path"); then
            "$slj_bb" usleep 20000 || exit 1
            raw=$("$slo_stat_binary" lstat "$path") || exit 21
        fi
        set -- $raw
        [ "$#" = 8 ] || exit 22
        case "$2" in ''|*[!0-7]*) exit 22;; esac
        [ "${#2}" -le 6 ] || exit 22
        mode=$((0$2))
        [ "$((mode & 0170000))" = "$((0040000))" ] || exit 23
        if [ "$path:$1:$2" != /tmp:0:41777 ]; then
            [ "$1" = 0 ] || [ "$1" = "$slj_owner" ] || exit 23
            [ "$((mode & 0022))" = 0 ] || exit 23
        fi
        path=${path%/*}
        path=${path:-/}
    done
)

# Return the process parent and start time as a single kernel sample.
slo_process() (
    local pid=$1 line rest IFS=' '
    slo_pid "$pid" && IFS= read -r line 2>/dev/null < "/proc/$pid/stat" && [ "${line%% *}" = "$pid" ] || exit 1
    rest=${line##*) }
    [ "$rest" != "$line" ] || exit 1
    set -f
    set -- $rest
    case "${1:-}" in R|S|D|I) :;; *) exit 1;; esac
    case "${2:-}" in 0|1) :;; *) slo_pid "${2:-}" || exit 1;; esac
    slo_ticks "${20:-}" || exit 1
    printf '%s:%s\n' "$2" "${20}"
)

slo_context() {
    local guardian boot parent
    slo_stat_binary=$slj_root/stat-proof
    slo_helper=$slj_root/live-process-owner
    case "$slo_base" in /*) :;; *) return 1;; esac
    case "$slo_base/" in */../*|*/./*|*//*|*[!a-zA-Z0-9_./-]*) return 1;; esac
    parent=${slo_base%/*}
    slj_dir && [ -x "$slo_stat_binary" ] && [ -x "$slo_helper" ] &&
        slo_stamp 100700 lstat "$slo_stat_binary" >/dev/null || return 1
    # Preserve the private parent-proof result for the initial guard journal.
    slo_parent_path "${parent:-/}" || return "$?"
    slo_helper_id=$(slo_identity 100700 lstat "$slo_helper") || return 1
    guardian=$(slo_process "$$") || return 1
    slo_guard_ticks=${guardian#*:}
    IFS= read -r boot < /proc/sys/kernel/random/boot_id || return 1
    case "$boot" in ''|*[!a-f0-9-]*) return 1;; esac
    [ "${#boot}" = 36 ] || return 1
    slo_boot=$boot
}

slo_stage_line() {
    local dir control report
    dir=$(slo_identity 40700 lstat "$slo_channel") &&
        control=$(slo_identity 10600 lstat "$slo_channel/control") &&
        report=$(slo_identity 10600 lstat "$slo_channel/report") && [ "$control" != "$report" ] || return 1
    printf '1\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s' \
        "$slo_request" "$slo_boot" "$$" "$slo_guard_ticks" "$slo_helper_id" "$dir" "$control" "$report"
}

slo_read_open() (
    local before=$1 path=$2 line size IFS=' '
    [ "$(slo_stamp 100600 fd /proc/self/fd/3)" = "$before" ] || exit 1
    set -- $before
    size=$4
    [ "$size" -gt 0 ] && [ "$size" -le 512 ] && IFS= read -r line <&3 || exit 1
    [ "$(slo_stamp 100600 fd /proc/self/fd/3)" = "$before" ] &&
        printf '%s\n' "$line" | "$slj_bb" cmp -s /proc/self/fd/3 - || exit 1
    [ "$(slo_stamp 100600 lstat "$path")" = "$before" ] || exit 1
    printf '%s' "$line"
)

slo_read() {
    local before
    before=$(slo_stamp 100600 lstat "$1") || return 1
    slo_read_open "$before" "$1" 3<"$1"
}

slo_publish() (
    local file=$1 line=$2 tmp=$1.new
    umask 077
    [ ! -e "$file" ] && [ ! -L "$file" ] && [ ! -e "$tmp" ] && [ ! -L "$tmp" ] || exit 1
    (set -C;printf '%s\n' "$line" > "$tmp") 2>/dev/null &&
        [ "$(slo_read "$tmp")" = "$line" ] && slj_sync "$tmp" &&
        "$slj_bb" mv "$tmp" "$file" && slj_sync "$slo_channel" && [ "$(slo_read "$file")" = "$line" ]
)

slo_owner_live() {
    local owner=$1 owner_ticks=$2 child=$3 child_ticks=$4
    slo_pid "$owner" && slo_ticks "$owner_ticks" && slo_pid "$child" && slo_ticks "$child_ticks" &&
        [ "$(slo_process "$$")" = "${slo_guard_parent}:$slo_guard_ticks" ] &&
        [ "$(slo_process "$owner")" = "$$:$owner_ticks" ] &&
        [ "$("$slj_bb" readlink "/proc/$owner/exe")" = "$slo_helper" ] &&
        [ "$(slo_identity 100700 fd /proc/self/fd/6 6<"/proc/$owner/exe")" = "$slo_helper_id" ] &&
        [ "$(slo_identity 100700 lstat "$slo_helper")" = "$slo_helper_id" ] &&
        [ "$(slo_process "$child")" = "$owner:$child_ticks" ] &&
        [ "$(slo_process "$owner")" = "$$:$owner_ticks" ]
}

slo_same_fifo() {
    local held named
    held=$(slo_identity 10600 fd "/proc/self/fd/$1") &&
        named=$(slo_identity 10600 lstat "$slo_channel/$2") && [ "$held" = "$named" ]
}

slo_control_held() {
    slo_same_fifo 4 control &&
        [ "$(slo_stage_line)" = "$slo_stage" ] && [ "$(slo_read "$slo_channel/stage")" = "$slo_stage" ]
}

# Only the original start still holds this channel and its exact child proof
# before publication. Leave that child time to exit before native rollback.
slo_cancel_start_held() {
    local owner=$1 owner_ticks=$2 child=$3 child_ticks=$4 tries=0
    slo_control_held && slo_owner_live "$owner" "$owner_ticks" "$child" "$child_ticks" &&
        slo_same_fifo 4 control && printf T >&4 || return 1
    while [ "$(slo_process "$child" 2>/dev/null)" = "$owner:$child_ticks" ]; do
        [ "$tries" -lt 15 ] || return 1
        tries=$((tries+1))
        "$slj_bb" usleep 200000 || return 1
    done
}

slo_start_held() {
    local binding lineage owner child owner_ticks child_ticks
    slo_same_fifo 4 control && slo_same_fifo 5 report &&
        [ "$(slo_stage_line)" = "$slo_stage" ] && [ "$(slo_read "$slo_channel/stage")" = "$slo_stage" ] || return 1
    "$slo_helper" 4 5 -- "$@" </dev/null >/dev/null 2>&1 3>&- 6>&- 7>&- 8>&- 9>&- &
    owner=$!
    slo_owner_pid=$owner
    IFS= read -r -t 3 child <&5 && slo_pid "$child" || return 1
    binding=$(slo_process "$owner") && lineage=$(slo_process "$child") || return 1
    owner_ticks=${binding#*:};child_ticks=${lineage#*:}
    slo_owner_live "$owner" "$owner_ticks" "$child" "$child_ticks" &&
        [ "$(slo_stage_line)" = "$slo_stage" ] || return 1
    slo_owner_ticks=$owner_ticks;slo_child_pid=$child;slo_child_ticks=$child_ticks
    local receipt
    if receipt=$(printf '%s\t%s\t%s\t%s\t%s' "$slo_stage" "$owner" "$owner_ticks" "$child" "$child_ticks") &&
        slo_publish "$slo_channel/receipt" "$receipt"; then return 0;fi
    slo_cancel_start_held "$owner" "$owner_ticks" "$child" "$child_ticks" || :
    return 1
}

# Call directly in the guardian, never in a command substitution.
slo_start() {
    local slo_request=${1:-} slo_base=$slj_runtime/owners
    local slo_stat_binary slo_helper slo_helper_id slo_guard_ticks slo_boot slo_channel slo_stage slo_guard_parent
    local myself binding
    slo_owner_pid=;slo_owner_ticks=;slo_child_pid=;slo_child_ticks=
    [ "$#" -ge 2 ] && slo_request_id "$slo_request" || return 1
    shift
    case "$1" in /*) :;; *) return 1;; esac
    IFS= read -r myself < /proc/self/stat && [ "${myself%% *}" = "$$" ] || return 1
    slj_runtime_valid || return 1
    slo_context || return "$?"
    binding=$(slo_process "$$") || return 1
    slo_guard_parent=${binding%%:*}
    slo_channel=$slo_base/$slo_request
    if [ ! -e "$slo_base" ] && [ ! -L "$slo_base" ]; then
        "$slj_bb" mkdir -m 700 "$slo_base" || return 1
    fi
    slo_stamp 40700 lstat "$slo_base" >/dev/null && [ ! -e "$slo_channel" ] && [ ! -L "$slo_channel" ] &&
        "$slj_bb" mkdir -m 700 "$slo_channel" &&
        "$slj_bb" mknod -m 600 "$slo_channel/control" p && "$slj_bb" mknod -m 600 "$slo_channel/report" p &&
        slj_sync "$slo_base" || return 1
    slo_stage=$(slo_stage_line) && slo_publish "$slo_channel/stage" "$slo_stage" || return 1
    slo_start_held "$@" 4<>"$slo_channel/control" 5<>"$slo_channel/report" || return 1
}

slo_stop_held() {
    local owner=$1 owner_ticks=$2 child=$3 child_ticks=$4
    slo_control_held && [ "$(slo_read "$slo_channel/receipt")" = "$slo_receipt" ] &&
        slo_owner_live "$owner" "$owner_ticks" "$child" "$child_ticks" && slo_same_fifo 4 control && printf T >&4
}

# Success means a command was sent, not that the DNS process already exited.
slo_stop() (
    local slo_request=${1:-} expected_pid=${2:-} expected_ticks=${3:-}
    local slo_base=$slj_runtime/owners slo_stat_binary slo_helper slo_helper_id slo_guard_ticks slo_guard_parent
    local slo_boot slo_channel slo_stage slo_receipt prefix binding tail tab owner owner_ticks child child_ticks
    [ "$#" = 3 ] && slo_request_id "$slo_request" && slo_pid "$expected_pid" && slo_ticks "$expected_ticks" &&
        slj_runtime_valid && slo_context || exit 1
    binding=$(slo_process "$$") || exit 1
    slo_guard_parent=${binding%%:*}
    slo_channel=$slo_base/$slo_request
    slo_stamp 40700 lstat "$slo_base" >/dev/null &&
        slo_stage=$(slo_stage_line) && [ "$(slo_read "$slo_channel/stage")" = "$slo_stage" ] || exit 1
    slo_receipt=$(slo_read "$slo_channel/receipt") || exit 1
    tab=$(printf '\t');prefix=$slo_stage$tab;tail=${slo_receipt#"$prefix"}
    [ "$tail" != "$slo_receipt" ] || exit 1
    IFS="$tab" read -r owner owner_ticks child child_ticks <<EOF
$tail
EOF
    [ "$tail" = "$owner$tab$owner_ticks$tab$child$tab$child_ticks" ] &&
        [ "$child:$child_ticks" = "$expected_pid:$expected_ticks" ] || exit 1
    slo_stop_held "$owner" "$owner_ticks" "$child" "$child_ticks" 4<>"$slo_channel/control"
)
