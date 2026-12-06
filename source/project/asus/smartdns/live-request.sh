#!/bin/sh
# Trusted data shared between the panel worker and native guardian.
# Read or claim it only under the fixed native state lock.

slq_line() {
    printf '1\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        "$slq_boot" "$slq_guard" "$slq_request" "$slq_base" "$slq_profile" \
        "$slq_config" "$slq_bundle" "$slq_executable" "$slq_port" "$slq_expires"
}

slq_hex() {
    case "$1" in ''|*[!a-f0-9]*) return 1;; esac
    [ "${#1}" = "$2" ]
}

slq_uptime() {
    local slq_fraction=${1#*.}
    case "$1" in ''|*[!0-9.]*|.*|*.*.*|*.) return 1;; esac
    [ "${#1}" -le 20 ] && [ "$slq_fraction" != "$1" ] && [ "${#slq_fraction}" = 3 ]
}

slq_boot_id() {
    local IFS='-'
    case "$1" in ''|*[!0-9a-f-]*) return 1;; esac
    [ "${#1}" = 36 ] || return 1
    set -- $1
    [ "$#" = 5 ] && slq_hex "$1" 8 && slq_hex "$2" 4 &&
        slq_hex "$3" 4 && slq_hex "$4" 4 && slq_hex "$5" 12
}

# Verify the canonical bytes and the named inode before exporting a proof.
# The subshell preserves an FD 6 already held by the native caller.
slq_record_matches() (
    [ "$(slj_stamp "$1" 512)" = "$2" ] || exit 1
    exec 6< "$1" || exit 1
    [ "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6)" = "$2" ] &&
        slq_line | "$slj_bb" cmp -s /proc/self/fd/6 - &&
        [ "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6)" = "$2" ] &&
        [ "$(slj_stamp "$1" 512)" = "$2" ]
)

# Shared protected parser. The public readers decide how to use the record.
slq_read() {
    local slq_file=$1 slq_tab slq_schema slq_stamp_before
    slj_dir || return 1
    case "$slq_file" in "$slj_root/live-request"|"$slj_root/live-request.claimed") :;; *) return 1;; esac
    slq_stamp_before=$(slj_stamp "$slq_file" 512) || return 1
    slq_tab=$(printf '\t')
    IFS="$slq_tab" read -r slq_schema slq_boot slq_guard slq_request slq_base slq_profile \
        slq_config slq_bundle slq_executable slq_port slq_expires < "$slq_file" || return 1
    [ "$slq_schema" = 1 ] && [ "$slq_guard" = "$2" ] && [ "$slq_boot" = "$3" ] &&
        slq_boot_id "$slq_boot" && [ "$slq_request" != "$slq_guard" ] &&
        slq_hex "$slq_guard" 32 && slq_hex "$slq_request" 32 && slq_hex "$slq_base" 64 &&
        slq_hex "$slq_profile" 64 && slq_hex "$slq_config" 64 && slq_hex "$slq_bundle" 64 &&
        slq_hex "$slq_executable" 64 || return 1
    case "$slq_port" in 6054|6055) :;; *) return 1;; esac
    slq_uptime "$slq_expires" && slq_record_matches "$slq_file" "$slq_stamp_before" || return 1
    slq_read_generation=$slq_stamp_before
}

# slq_load FILE GUARD BOOT ACTIVE_HASH ACTIVE_PORT NOW
# The original base, standby port and monotonic deadline are admission checks.
slq_load() {
    local slq_read_generation
    slq_generation=;slq_digest=
    [ "$#" = 6 ] && slq_read "$1" "$2" "$3" && [ "$slq_base" = "$4" ] || return 1
    case "$5:$slq_port" in 6054:6055|6055:6054) :;; *) return 1;; esac
    slq_uptime "$6" &&
        "$slj_bb" awk -v end="$slq_expires" -v now="$6" 'BEGIN {exit !(end>now && end-now<=120)}' || return 1
    slq_record_matches "$1" "$slq_read_generation" || return 1
    slq_generation=$slq_read_generation
}

# slq_load_claimed GUARD BOOT
# Reconciliation may read this record after its original deadline or base
# changes. Starting the cutover still requires successful strict slq_load.
slq_load_claimed() {
    [ "$#" = 2 ] && slq_load_binding "$slj_root/live-request.claimed" "$@"
}

slq_load_binding() {
    local slq_read_generation sum digest
    slq_generation=;slq_digest=
    [ "$#" = 3 ] && slq_read "$@" || return 1
    sum=$(slq_line | "$slj_bb" sha256sum) || return 1
    digest=${sum%% *}
    slq_hex "$digest" 64 && [ "$sum" = "$digest  -" ] &&
        slq_record_matches "$1" "$slq_read_generation" || return 1
    slq_generation=$slq_read_generation;slq_digest=$digest
}

# Move the exact prepared record without requiring its deadline to remain
# open. The guardian still checks the deadline before starting a child.
slq_claim_bound() {
    local slq_source=$slj_root/live-request slq_target=$slj_root/live-request.claimed
    [ "$#" = 4 ] && slq_load_binding "$slq_source" "$1" "$2" &&
        [ "$slq_digest:$slq_generation" = "$3:$4" ] || return 1
    [ ! -e "$slq_target" ] && [ ! -L "$slq_target" ] &&
        "$slj_bb" mv "$slq_source" "$slq_target" && slj_sync "$slj_root" &&
        slq_load_claimed "$1" "$2" && [ "$slq_digest" = "$3" ]
}
