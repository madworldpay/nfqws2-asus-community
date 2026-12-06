#!/bin/sh
# Source after live-journal.sh, live-request.sh and live-ack.sh. The caller
# holds the native state and forwarding locks. The claim is removed first
# so the PHP worker cannot re-publish an ACK after an interrupted cleanup.
slk_files='live-request.claimed:512 live-ack:256 live-result:1024 live-handoff:2048 live-context:512'

slk_fail() { printf '%s\n' "$1";exit 1; }
slk_absent() { [ ! -e "$1" ] && [ ! -L "$1" ]; }
slk_held_stamp() { slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6; }

slk_held_fingerprint() {
    local file=$1 limit=$2 stamp=$3 sum digest
    [ "$(slk_held_stamp)" = "$stamp" ] || return 1
    sum=$("$slj_bb" sha256sum < /proc/self/fd/6) || return 1
    digest=${sum%% *}
    slq_hex "$digest" 64 && [ "$sum" = "$digest  -" ] &&
        [ "$(slk_held_stamp)" = "$stamp" ] && [ "$(slj_stamp "$file" "$limit")" = "$stamp" ] ||
        return 1
    printf '%s\t%s\n' "$stamp" "$digest"
}

slk_fingerprint() (
    local stamp
    stamp=$(slj_stamp "$1" "$2") && exec 6< "$1" || exit 1
    slk_held_fingerprint "$1" "$2" "$stamp"
)

slk_collect() {
    local spec name proof
    for spec in $slk_files; do
        name=${spec%:*}
        proof=$(slk_fingerprint "$slj_root/$name" "${spec##*:}") || return 1
        printf '%s\t%s\n' "$name" "$proof"
    done
}

slk_valid_plan() {
    printf '%s\n' "$slk_plan" | "$slj_bb" awk -F '\t' -v files="$slk_files" -v owner="$slj_owner" '
        BEGIN {count=split(files,list," ")}
        {
            split(list[NR],spec,":")
            if (NR>count || NF!=3 || $1!=spec[1] || length($3)!=64 || $3!~/^[0-9a-f]+$/ ||
                split($2,stamp," ")!=8 || stamp[1]!=owner || stamp[2]!="600" ||
                stamp[3]!="1" || stamp[4]>spec[2]) bad=1
            for (i=1;i<=8;i++) if (stamp[i]!~/^[0-9]+$/) bad=1
        }
        END {exit (bad || NR!=count)}
    '
}

slk_manifest() {
    printf '1\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n%s\n' "$slk_boot" "$slk_request" \
        "$slk_active_request" "$slk_engine" "$slk_pointer" "$1" "$2" "$slk_plan"
}

slk_marker_snapshot() (
    local stamp proof bytes
    stamp=$(slj_stamp "$slk_marker" 4096) && exec 6< "$slk_marker" || exit 1
    proof=$(slk_held_fingerprint "$slk_marker" 4096 "$stamp") || exit 1
    bytes=$("$slj_bb" head -c 4097 < /proc/self/fd/6) || exit 1
    printf '%s\n' "$bytes" | "$slj_bb" cmp -s /proc/self/fd/6 - &&
        [ "$(slk_held_fingerprint "$slk_marker" 4096 "$stamp")" = "$proof" ] || exit 1
    printf '%s\n%s\n' "$proof" "$bytes"
)

slk_load_marker() {
    local snapshot bytes schema identity wanted=${1:-}
    snapshot=$(slk_marker_snapshot) || return 1
    slk_marker_proof=${snapshot%%"$slk_newline"*}
    bytes=${snapshot#*"$slk_newline"}
    slk_plan=${bytes#*"$slk_newline"}
    IFS="$slk_tab" read -r schema slk_boot slk_request slk_active_request slk_engine slk_pointer slk_cursor identity <<EOF
$bytes
EOF
    [ "$schema" = 1 ] && { [ -z "$wanted" ] || [ "$identity" = "$wanted" ]; } &&
        [ "$identity" = "$(slj_stat -c '%d:%i' "$slk_marker")" ] &&
        slq_boot_id "$slk_boot" && slq_hex "$slk_request" 32 && slq_hex "$slk_active_request" 32 &&
        sla_terminal_proofs "$slk_engine" "$slk_pointer" && slk_valid_plan || return 1
    case "$slk_cursor" in [0-5]) :;; *) return 1;; esac
    [ "$bytes" = "$(slk_manifest "$slk_cursor" "$identity")" ] && slk_marker_matches
}

slk_marker_matches() { [ "$(slk_fingerprint "$slk_marker" 4096)" = "$slk_marker_proof" ]; }

slk_active() {
    slk_prove_active "$slk_request" "$slk_boot" "$slk_active_request" "$slk_engine" "$slk_pointer" >/dev/null
}

# Before the cursor everything must stay absent. Beyond it every source
# remains exact. Only an already-durable current row may be absent.
slk_check_plan() {
    local index=0 spec name limit row stamp digest actual
    for spec in $slk_files; do
        name=${spec%:*};limit=${spec##*:}
        IFS="$slk_tab" read -r row stamp digest || return 1
        [ "$row" = "$name" ] || return 1
        actual=$slj_root/$name
        if [ "$index" -eq "$1" ]; then
            slk_current=$actual;slk_limit=$limit;slk_proof=$stamp$slk_tab$digest
        fi
        if [ "$index" -lt "$1" ]; then
            slk_absent "$actual" || return 1
        elif [ "$index" != "$1" ] || [ "$2" != replay ] || ! slk_absent "$actual"; then
            [ "$(slk_fingerprint "$actual" "$limit")" = "$stamp$slk_tab$digest" ] || return 1
        fi
        index=$((index+1))
    done <<EOF
$slk_plan
EOF
}

slk_checkpoint() (
    local next=$1 temporary suffix stamp fingerprint
    umask 077
    slk_temp=
    for suffix in 0 1 2 3; do
        temporary=$slj_root/.live-cleanup.$$.$suffix.new
        slk_absent "$temporary" || continue
        if (set -C; : > "$temporary") 2>/dev/null; then slk_temp=$temporary;break;fi
    done
    [ -n "$slk_temp" ] || exit 1
    slk_temp_inode=$(slj_stat -c '%d:%i' "$slk_temp") || exit 1
    trap 'if [ -n "${slk_temp:-}" ] && [ ! -L "$slk_temp" ] &&
        [ "$(slj_stat -c "%d:%i" "$slk_temp" 2>/dev/null)" = "$slk_temp_inode" ];
        then "$slj_bb" rm -f "$slk_temp";fi' EXIT
    stamp=$(slj_stamp "$slk_temp" 0) && exec 6<> "$slk_temp" &&
        [ "$(slk_held_stamp)" = "$stamp" ] &&
        [ "$(slj_stat -Lc '%d:%i' /proc/self/fd/6)" = "$slk_temp_inode" ] || exit 2
    slk_manifest "$next" "$slk_temp_inode" >&6 && slj_sync "$slk_temp" || exit 1
    stamp=$(slk_held_stamp) &&
        fingerprint=$(slk_held_fingerprint "$slk_temp" 4096 "$stamp") &&
        slk_manifest "$next" "$slk_temp_inode" | "$slj_bb" cmp -s /proc/self/fd/6 - || exit 2
    slk_active && slk_check_plan "$next" staged || exit 2
    [ "$(slk_held_fingerprint "$slk_temp" 4096 "$stamp")" = "$fingerprint" ] || exit 2
    if [ -n "$slk_marker_proof" ]; then slk_marker_matches || exit 2
    else slk_absent "$slk_marker" || exit 2;fi
    "$slj_bb" mv -f "$slk_temp" "$slk_marker" || exit 1
    slk_temp=
    slj_sync "$slj_root" || exit 1
    [ "$(slj_stat -c '%d:%i' "$slk_marker")" = "$slk_temp_inode" ] &&
        slk_manifest "$next" "$slk_temp_inode" | "$slj_bb" cmp -s /proc/self/fd/6 - || exit 2
    printf '%s\n' "$slk_temp_inode"
)

slk_checkpoint_error() {
    if [ "$1" = 2 ]; then slk_fail conflict;fi
    slk_fail unverified
}

slk_unlink_current() (
    local stamp
    slk_active && slk_marker_matches && slk_check_plan "$slk_cursor" replay || exit 1
    slk_absent "$slk_current" && exit 0
    stamp=${slk_proof%%"$slk_tab"*}
    [ "$(slj_stamp "$slk_current" "$slk_limit")" = "$stamp" ] &&
        exec 6< "$slk_current" &&
        [ "$(slk_held_fingerprint "$slk_current" "$slk_limit" "$stamp")" = "$slk_proof" ] &&
        "$slj_bb" rm "$slk_current"
)

# slk_cleanup BOOT [REQUEST ACTIVE_REQUEST ENGINE POINTER]
# slk_ready and slk_prove_active receive REQUEST BOOT ACTIVE_REQUEST
# ENGINE POINTER. Readiness proves terminal ACK and completed retirement
# before the first marker. Active proof must work without the five files.
# Resume without explicit proofs loads the existing same-boot marker.
slk_cleanup() (
    local kernel_boot slk_marker=$slj_root/live-cleanup slk_marker_proof=''
    local slk_boot=${1:-} slk_request=${2:-} slk_active_request=${3:-} slk_engine=${4:-} slk_pointer=${5:-}
    local slk_tab slk_newline='
' slk_plan slk_cursor=0 slk_current slk_limit slk_proof expected='' next identity=''
    set -f
    { [ "$#" = 1 ] || [ "$#" = 5 ]; } && slj_dir && slq_boot_id "$slk_boot" &&
        IFS= read -r kernel_boot < /proc/sys/kernel/random/boot_id || slk_fail conflict
    [ "$kernel_boot" = "$slk_boot" ] || slk_fail stale_boot
    slk_tab=$(printf '\t')
    if [ "$#" = 5 ]; then
        slq_hex "$slk_request" 32 && slq_hex "$slk_active_request" 32 &&
            sla_terminal_proofs "$slk_engine" "$slk_pointer" || slk_fail conflict
        expected=$slk_request$slk_tab$slk_active_request$slk_tab$slk_engine$slk_tab$slk_pointer
    fi
    if slk_absent "$slk_marker"; then
        if [ "$#" = 1 ]; then printf '%s\n' idle;exit 0;fi
        slk_plan=$(slk_collect) && slk_valid_plan && slk_ready "$slk_request" "$slk_boot" \
            "$slk_active_request" "$slk_engine" "$slk_pointer" >/dev/null &&
            slk_active && slk_check_plan 0 staged || slk_fail conflict
        identity=$(slk_checkpoint 0) || slk_checkpoint_error "$?"
    fi
    slk_load_marker "$identity" || slk_fail conflict
    [ "$slk_boot" = "$kernel_boot" ] || slk_fail stale_boot
    if [ -n "$expected" ] &&
        [ "$expected" != "$slk_request$slk_tab$slk_active_request$slk_tab$slk_engine$slk_tab$slk_pointer" ]; then
        slk_fail conflict
    fi
    slj_sync "$slk_marker" && slj_sync "$slj_root" || slk_fail unverified
    while [ "$slk_cursor" != 5 ]; do
        slk_unlink_current || slk_fail conflict
        slj_sync "$slj_root" || slk_fail unverified
        next=$((slk_cursor+1))
        identity=$(slk_checkpoint "$next") || slk_checkpoint_error "$?"
        slk_load_marker "$identity" && [ "$slk_cursor:$slk_boot" = "$next:$kernel_boot" ] || slk_fail conflict
    done
    slk_active && slk_marker_matches && slk_check_plan 5 replay || slk_fail conflict
    "$slj_bb" rm "$slk_marker" && slj_sync "$slj_root" || slk_fail unverified
    printf '%s\n' cleaned
) 2>/dev/null
