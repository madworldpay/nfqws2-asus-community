#!/bin/sh
# Unwired ASUS guardian library. The caller owns and verifies both processes
# and takes the native and pointer locks across each decision and its action.
slj_root=/jffs/nfqws2-asus-smartdns
slj_runtime=/jffs/nfqws2-smartdns-runtime
slj_owner=0
slj_bb=/bin/busybox
slj_flock=/usr/bin/flock
# Enable only after the native guardian verifies the installed JFFS receipt.
slj_use_stat_proof=0

# Use a native file metadata tool only. An eventual guardian may adapt this
# function to its own fixed, verified JFFS executable when firmware lacks it.
slj_firmware_stat() {
    local tool resolved
    for tool in /bin/stat /usr/bin/stat; do
        [ -x "$tool" ] || continue
        resolved=$("$slj_bb" readlink -f "$tool") || continue
        case "$resolved" in /bin/*|/usr/bin/*) printf '%s\n' "$tool";return 0;; esac
    done
    return 1
}

slj_stat() {
    local tool
    if [ "$slj_use_stat_proof" = 1 ]; then slj_jffs_stat "$@"
    elif tool=$(slj_firmware_stat); then "$tool" "$@"
    else "$slj_bb" stat "$@"
    fi
}

# Adapt the fixed native fstat/lstat protocol to the three internal formats.
slj_jffs_stat() {
    local binary=$slj_root/stat-proof format operation proof item permissions mode IFS=' '
    [ "$#" = 3 ] || return 1
    case "$1" in
        -c) operation=lstat;;
        -Lc) [ "$3" = /proc/self/fd/6 ] || return 1;operation=fd;;
        *) return 1;;
    esac
    format=$2
    [ -d "$slj_root" ] && [ ! -L "$slj_root" ] && [ -f "$binary" ] &&
        [ ! -L "$binary" ] && [ -x "$binary" ] || return 1
    "$slj_bb" ls -ldn "$binary" | "$slj_bb" awk -v owner="$slj_owner" '
        NR==1 {ok=substr($1,1,10)=="-rwx------" && $2==1 && $3==owner}
        END {exit !(NR==1 && ok)}' || return 1
    proof=$("$binary" "$operation" "$3") || return 1
    set -- $proof
    [ "$#" = 8 ] || return 1
    for item do
        case "$item" in ''|*[!0-9]*) return 1;; esac
        [ "${#item}" -le 20 ] || return 1
    done
    case "$2" in *[89]*) return 1;; esac
    [ "${#2}" -le 6 ] || return 1
    mode=$((0$2))
    permissions=$((mode & 07777))
    case "$format" in
        '%u:%a')
            [ "$((mode & 0170000))" = "$((0040000))" ] || return 1
            printf '%s:%o\n' "$1" "$permissions";;
        '%u %a %h %s %d %i %Y %Z')
            [ "$((mode & 0170000))" = "$((0100000))" ] || return 1
            printf '%s %o %s %s %s %s %s %s\n' "$1" "$permissions" "$3" "$4" "$5" "$6" "$7" "$8";;
        '%d:%i')
            [ "$((mode & 0170000))" = "$((0100000))" ] || return 1
            printf '%s:%s\n' "$5" "$6";;
        *) return 1;;
    esac
}

slj_dir() {
    local path meta
    case "$slj_root" in /*) :;; *) return 1;; esac
    [ -d "$slj_root" ] && [ ! -L "$slj_root" ] &&
        [ "$(slj_stat -c '%u:%a' "$slj_root")" = "$slj_owner:700" ] || return 1
    path=$slj_root
    while [ "$path" != / ]; do
        path=$("$slj_bb" dirname "$path") || return 1
        [ -d "$path" ] && [ ! -L "$path" ] || return 1
        meta=$(slj_stat -c '%u:%a' "$path") || return 1
        case "$meta" in
            0:1777) [ "$path" = /tmp ] || return 1;;
            0:*|"$slj_owner":*)
                case "${meta#*:}" in
                    *[2367]?|*[2367]) return 1;;
                esac;;
            *) return 1;;
        esac
    done
}

slj_runtime_mountinfo() { "$slj_bb" cat /proc/self/mountinfo; }

# 0: our mount, 1: unmounted, 2: foreign, nested or unreadable mount.
slj_runtime_mount_state() {
    local info
    info=$(slj_runtime_mountinfo) && [ -n "$info" ] || return 2
    printf '%s\n' "$info" | "$slj_bb" awk -v target="$slj_runtime" '
        function option(list,name) { return index("," list ",", "," name ",") != 0 }
        NF>=10 && $1~/^[0-9]+$/ && $5=="/" {root=1}
        index($5,target "/")==1 {bad=1}
        $5==target {
            count++
            for (separator=7; separator<=NF && $separator!="-"; separator++) { }
            if ($4!="/" || separator+3!=NF || $(separator+1)!="tmpfs" ||
                $(separator+2)!="nfqws2-smartdns" || !option($6,"rw") ||
                !option($6,"nosuid") || !option($6,"nodev") || !option($6,"noexec") ||
                !option($NF,"rw")) bad=1
        }
        END {if (!root || bad || count>1) exit 2; exit !count}'
}

slj_runtime_valid() {
    [ "${slj_runtime%/*}" = "${slj_root%/*}" ] && slj_dir &&
        [ -d "$slj_runtime" ] && [ ! -L "$slj_runtime" ] &&
        [ "$(slj_stat -c '%u:%a' "$slj_runtime")" = "$slj_owner:755" ] &&
        slj_runtime_mount_state
}

# Called by the initial guardian after the user's saved profile is approved.
# No status or postconf path creates a mount or makes stale forwarding live.
slj_runtime_prepare() (
    slj_runtime_valid && exit 0
    [ "${slj_runtime%/*}" = "${slj_root%/*}" ] && slj_lock || exit 1
    slj_runtime_valid && exit 0
    state=0;slj_runtime_mount_state || state=$?
    [ "$state" = 1 ] || exit 1
    if [ ! -e "$slj_runtime" ] && [ ! -L "$slj_runtime" ]; then
        "$slj_bb" mkdir -m 755 "$slj_runtime" || exit 1
    fi
    [ -d "$slj_runtime" ] && [ ! -L "$slj_runtime" ] &&
        [ "$(slj_stat -c '%u:%a' "$slj_runtime")" = "$slj_owner:755" ] || exit 1
    entries=$("$slj_bb" ls -A "$slj_runtime") && [ -z "$entries" ] || exit 1
    "$slj_bb" mount -t tmpfs -o rw,nosuid,nodev,noexec,mode=0755,size=1m nfqws2-smartdns "$slj_runtime" || exit 1
    slj_runtime_valid
)

# Bound the data file and retain its full identity for later CAS.
slj_stamp() {
    local file=$1 limit=$2 info
    [ -f "$file" ] && [ ! -L "$file" ] || return 1
    info=$(slj_stat -c '%u %a %h %s %d %i %Y %Z' "$file") || return 1
    set -- $info
    [ "$#" = 8 ] && [ "$1" = "$slj_owner" ] && [ "$2" = 600 ] &&
        [ "$3" = 1 ] && [ "$4" -le "$limit" ] || return 1
    printf '%s\n' "$info"
}

slj_record_matches() {
    local file=$1 expected=$2
    [ -n "${slj_loaded_line:-}" ] && [ "$expected" = "$(slj_stamp "$file" 2048)" ] &&
        printf '%s\n' "$slj_loaded_line" | "$slj_bb" cmp -s "$file" - &&
        [ "$expected" = "$(slj_stamp "$file" 2048)" ]
}

slj_lock() {
    local file=$slj_root/live-handoff.lock
    slj_dir || return 1
    slj_lock_generation=$(slj_stamp "$file" 0) || return 1
    exec 6<>"$file" || return 1
    "$slj_flock" -n 6 || return 1
    slj_assert_lock
}

slj_assert_lock() {
    local file=$slj_root/live-handoff.lock
    slj_dir && [ "$slj_lock_generation" = "$(slj_stamp "$file" 0)" ] &&
        [ "$slj_lock_generation" = "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6)" ]
}

slj_line() {
    printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        "$slj_schema" "$slj_request" "$slj_boot" "$slj_phase" "$slj_old" "$slj_candidate" \
        "$slj_old_pointer" "$slj_candidate_pointer" "$slj_restore_pointer"
}

# A process proof carries port, PID, /proc start ticks, executable device,
# executable inode, engine digest and profile digest. Boot ID is shared.
# A pointer proof is device:inode:SHA-256 of the fixed servers-file bytes.
slj_valid() {
    slj_line | "$slj_bb" awk -F '\t' '
        function hex(s,n) {return length(s)==n && s ~ /^[a-f0-9]+$/}
        function number(s,n) {return length(s)<=n && s ~ /^[1-9][0-9]*$/}
        function device(s) {return s=="0" || number(s,20)}
        function boot(s,parts,n) {
            n=split(s,parts,"-")
            return n==5 && hex(parts[1],8) && hex(parts[2],4) && hex(parts[3],4) &&
                hex(parts[4],4) && hex(parts[5],12)
        }
        function process(s,parts) {
            return split(s,parts,":")==7 && (parts[1]=="6054" || parts[1]=="6055") &&
                number(parts[2],10) && parts[2]>1 && parts[2]<=2147483647 && number(parts[3],20) &&
                device(parts[4]) && number(parts[5],20) && hex(parts[6],64) && hex(parts[7],64)
        }
        function pointer(s,port,parts,hash) {
            hash=port=="6054"?"b970603984cb4ed66f573797b1fa28d84b908adb39343c2795fa9e18fccb2fd4":
                "acc9ed4eb01ebaee8cc97482726c328c7aa5aa1f9d40e89da4d680d28ae61a96"
            return split(s,parts,":")==3 && device(parts[1]) && number(parts[2],20) && parts[3]==hash
        }
        function inode(s,parts) {split(s,parts,":");return parts[1] ":" parts[2]}
        NR==1 && NF==9 {
            ok=$1=="1" && hex($2,32) && boot($3) &&
                $4 ~ /^(prepared|switching|verified|committed|recovering|rolled_back|conflict)$/ &&
                process($5,old) && process($6,new) && old[1]!=new[1] && old[2]!=new[2] &&
                pointer($7,old[1]) && pointer($8,new[1]) && inode($7)!=inode($8)
            if ($9!="-") ok=ok && $4 ~ /^(recovering|rolled_back|conflict)$/ &&
                pointer($9,old[1]) && inode($9)!=inode($7) && inode($9)!=inode($8)
            else if ($4=="recovering") ok=0
        }
        END {exit !(NR==1 && ok)}
    '
}

slj_load() {
    local file=$slj_root/live-handoff tab
    slj_dir || return 1
    slj_generation=$(slj_stamp "$file" 2048) || return 1
    tab=$(printf '\t')
    IFS="$tab" read -r slj_schema slj_request slj_boot slj_phase slj_old slj_candidate \
        slj_old_pointer slj_candidate_pointer slj_restore_pointer < "$file" || return 1
    slj_valid || return 1
    slj_loaded_line=$(slj_line)
    slj_record_matches "$file" "$slj_generation"
}

# Old native BusyBox may only provide global sync. A real per-file sync
# error is never replaced with an unrelated successful global operation.
slj_sync_has_file() {
    local help
    help=$("$slj_bb" sync --help 2>&1) || :
    case "$help" in *'FILE'*) return 0;; *) return 1;; esac
}

slj_sync_file() { "$slj_bb" sync "$1"; }
slj_sync_global() {
    if [ -x /bin/sync ]; then /bin/sync;else "$slj_bb" sync;fi
}
slj_sync() { if slj_sync_has_file; then slj_sync_file "$1";else slj_sync_global;fi; }

slj_save() (
    local expected=$1 file=$slj_root/live-handoff
    slj_valid && slj_assert_lock || exit 1
    umask 077
    # This function is a subshell. Keep the trap variables available in
    # older ash versions that unwind locals before evaluating EXIT.
    slj_temp_path=$slj_root/.handoff.$$.new
    [ ! -e "$slj_temp_path" ] && [ ! -L "$slj_temp_path" ] &&
        (set -C;: > "$slj_temp_path") 2>/dev/null || exit 1
    slj_temp_inode=$(slj_stat -c '%d:%i' "$slj_temp_path") || exit 1
    trap 'if [ -n "${slj_temp_path:-}" ] && [ ! -L "$slj_temp_path" ] &&
        [ "$(slj_stat -c "%d:%i" "$slj_temp_path" 2>/dev/null)" = "$slj_temp_inode" ];
        then "$slj_bb" rm -f "$slj_temp_path";fi' EXIT
    slj_line > "$slj_temp_path" && slj_sync "$slj_temp_path" || exit 1
    if [ "$expected" = - ]; then
        [ ! -e "$file" ] && [ ! -L "$file" ] || exit 1
    else
        slj_record_matches "$file" "$expected" || exit 1
    fi
    slj_assert_lock || exit 1
    "$slj_bb" mv -f "$slj_temp_path" "$file" || exit 1
    slj_temp_path=
    slj_sync "$slj_root"
)

# begin REQUEST BOOT OLD_PROCESS CANDIDATE_PROCESS OLD_POINTER STAGED_POINTER
# The candidate pointer must already exist as an unpublished, owned inode.
slj_begin() (
    [ "$#" = 6 ] && slj_lock || exit 1
    slj_schema=1;slj_request=$1;slj_boot=$2;slj_phase=prepared
    slj_old=$3;slj_candidate=$4;slj_old_pointer=$5;slj_candidate_pointer=$6;slj_restore_pointer=-
    slj_save -
)

# advance REQUEST FROM TO RESTORE_POINTER_OR_DASH
# Record a separately staged old-port inode before rollback publishes it.
slj_advance() (
    [ "$#" = 4 ] && slj_lock && slj_load &&
        [ "$slj_request" = "$1" ] && [ "$slj_phase" = "$2" ] || exit 1
    case "$2:$3" in
        prepared:switching|prepared:rolled_back|prepared:conflict|switching:verified|\
        switching:recovering|switching:rolled_back|switching:conflict|verified:committed|\
        verified:recovering|verified:rolled_back|verified:conflict|recovering:rolled_back|recovering:conflict)
            :;;
        *) exit 1;;
    esac
    if [ "$3" = recovering ]; then
        [ "$4" != - ] || exit 1
        slj_restore_pointer=$4
    else [ "$4" = - ] || exit 1
    fi
    slj_phase=$3
    slj_save "$slj_generation"
)

# decide CURRENT_BOOT OBSERVED_POINTER OBSERVED_OLD_PROCESS OBSERVED_CANDIDATE
# Supply fresh native proofs, or a dash when unavailable. This never writes,
# signals, or commits anything. Recheck proofs under the guardian's locks
# before acting. A failed operation may have reached disk before sync failed.
slj_decide() (
    [ "$#" = 4 ] && slj_load || exit 1
    if [ "$slj_boot" != "$1" ]; then printf '%s\n' stale_boot;exit 0;fi
    result=conflict
    case "$slj_phase" in
        prepared)
            if [ "$2" = "$slj_old_pointer" ] && [ "$3" = "$slj_old" ]; then result=keep_old;fi;;
        switching|verified|recovering)
            if [ "$3" = "$slj_old" ]; then
                if [ "$2" = "$slj_old_pointer" ] ||
                    { [ "$slj_restore_pointer" != - ] && [ "$2" = "$slj_restore_pointer" ]; }
                then result=keep_old
                elif [ "$2" = "$slj_candidate_pointer" ]; then result=restore_old
                fi
            fi;;
        committed)
            if [ "$2" = "$slj_candidate_pointer" ] && [ "$4" = "$slj_candidate" ]; then result=keep_candidate;fi;;
        rolled_back)
            expected=$slj_old_pointer
            if [ "$slj_restore_pointer" != - ]; then expected=$slj_restore_pointer;fi
            if [ "$2" = "$expected" ] && [ "$3" = "$slj_old" ]; then result=keep_old;fi;;
        conflict) :;;
    esac
    printf '%s\n' "$result"
)

# Clear only a matching terminal receipt after the guardian has committed its
# separate runtime state. A conflict is retained for operator reconciliation.
slj_clear() (
    [ "$#" = 2 ] && slj_lock && slj_load &&
        [ "$slj_request" = "$1" ] && [ "$slj_phase" = "$2" ] || exit 1
    case "$2" in committed|rolled_back) :;; *) exit 1;; esac
    file=$slj_root/live-handoff
    slj_assert_lock && slj_record_matches "$file" "$slj_generation" || exit 1
    "$slj_bb" rm "$file" && slj_sync "$slj_root"
)
