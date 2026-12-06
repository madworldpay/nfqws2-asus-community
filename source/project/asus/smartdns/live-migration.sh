#!/bin/sh
# Source after live-journal.sh and live-recover.sh. The caller holds its
# native state lock across migration and enables live postconf explicitly.
# This module initializes a data file and never changes dnsmasq itself.

slm_parent() {
    local parent=${slr_directory%/*}
    [ "$slr_directory" = /tmp/nfqws2-smartdns-forward ] &&
        [ -d "$parent" ] && [ ! -L "$parent" ] || return 1
    case "$(slj_stat -c '%u:%a' "$parent")" in
        "$slj_owner":755|0:1777) :;;
        *) return 1;;
    esac
    printf '%s\n' "$parent"
}

slm_hold_switch() {
    local file=$slr_directory/switch.lock
    slr_protected_directory || return 1
    slm_lock_generation=$(slj_stamp "$file" 0) || return 1
    exec 6<"$file" || return 1
    "$slj_flock" -n 6 && slm_held_switch
}

slm_held_switch() {
    slr_protected_directory &&
        [ "$slm_lock_generation" = "$(slj_stamp "$slr_directory/switch.lock" 0)" ] &&
        [ "$slm_lock_generation" = "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6)" ]
}

slm_seed_proof() {
    local route=$slr_directory/servers.conf first lock_inode
    slm_held_switch || return 1
    first=$(slr_pointer "$route") || return 1
    printf '%s\n' 'server=127.0.0.1#6054' | "$slj_bb" cmp -s "$route" - || return 1
    [ "$first" = "$(slr_pointer "$route")" ] || return 1
    lock_inode=$(slj_stat -c '%d:%i' "$slr_directory/switch.lock") || return 1
    slm_held_switch && printf '1\t%s\t%s\n' "$lock_inode" "$first"
}

slm_recorded_seed() {
    local marker=$slr_directory/seed.receipt stamp proof
    stamp=$(slj_stamp "$marker" 256) && proof=$(slm_seed_proof) || return 1
    printf '%s\n' "$proof" | "$slj_bb" cmp -s "$marker" - &&
        [ "$stamp" = "$(slj_stamp "$marker" 256)" ] || return 1
    printf '%s\n' "$proof"
}

# slm_prepare takes no arguments and returns a receipt for the seed owned
# by this migration. Re-running verifies an already prepared, unchanged
# seed. It refuses to adopt a partially initialized or foreign directory.
slm_prepare() (
    local lock=$slr_directory/switch.lock route=$slr_directory/servers.conf
    local marker=$slr_directory/seed.receipt slm_lock_generation receipt fresh=0
    [ "$#" = 0 ] && slm_parent >/dev/null || exit 1
    umask 077
    if [ ! -e "$slr_directory" ] && [ ! -L "$slr_directory" ]; then
        "$slj_bb" mkdir -m 755 "$slr_directory" 2>/dev/null && slr_protected_directory || exit 1
        (set -C; : > "$lock") 2>/dev/null || exit 1
        fresh=1
    fi
    slm_hold_switch || exit 1
    if [ "$fresh" = 1 ]; then
        (set -C; printf '%s\n' 'server=127.0.0.1#6054' > "$route") 2>/dev/null || exit 1
        "$slj_bb" chmod 644 "$route" && slj_sync "$route" || exit 1
        receipt=$(slm_seed_proof) || exit 1
        (set -C; printf '%s\n' "$receipt" > "$marker") 2>/dev/null || exit 1
    fi
    receipt=$(slm_recorded_seed) && slm_only_seed_files &&
        slj_sync "$marker" && slj_sync "$slr_directory" || exit 1
    [ "$(slm_recorded_seed)" = "$receipt" ] && printf '%s\n' "$receipt"
)

slm_only_seed_files() (
    local file
    set +f
    for file in "$slr_directory"/* "$slr_directory"/.[!.]* "$slr_directory"/..?*; do
        [ -e "$file" ] || [ -L "$file" ] || continue
        case "$file" in
            "$slr_directory/servers.conf"|"$slr_directory/switch.lock"|"$slr_directory/seed.receipt") :;;
            *) exit 1;;
        esac
    done
    exit 0
)

# The first migration receipt continues to identify the original owned lock
# after the active servers file has changed generation.
slm_active_route() {
    local expected=$1 seed=$slr_directory/seed.receipt stamp bootless lock_inode tab version saved_lock seeded
    slm_held_switch && [ "$(slr_pointer "$slr_directory/servers.conf")" = "$expected" ] || return 1
    stamp=$(slj_stamp "$seed" 256) && lock_inode=$(slj_stat -c '%d:%i' "$slr_directory/switch.lock") || return 1
    tab=$(printf '\t')
    IFS="$tab" read -r version saved_lock seeded < "$seed" || return 1
    [ "$version:$saved_lock" = "1:$lock_inode" ] || return 1
    bootless=$("$slj_bb" sha256sum <<EOF
server=127.0.0.1#6054
EOF
    ) || return 1
    printf '%s\n' "$seeded" | "$slj_bb" awk -F: -v expected="${bootless%% *}" '
        NR==1 && NF==3 && $1~/^(0|[1-9][0-9]*)$/ && $2~/^[1-9][0-9]*$/ && $3==expected {ok=1}
        END {exit !(NR==1 && ok)}' || return 1
    printf '1\t%s\t%s\n' "$lock_inode" "$seeded" | "$slj_bb" cmp -s "$seed" - &&
        [ "$(slj_stamp "$seed" 256)" = "$stamp" ] && slm_held_switch &&
        [ "$(slr_pointer "$slr_directory/servers.conf")" = "$expected" ]
}

slm_expected_route() {
    case "$1" in
        seed) [ "$(slm_recorded_seed)" = "$2" ];;
        active) slm_active_route "$2";;
        *) return 1;;
    esac
}

slm_withdraw() (
    local mode=$1 expected=$2 parent retired original=$slr_directory slm_lock_generation
    [ -n "$expected" ] && parent=$(slm_parent) || exit 1
    if [ ! -e "$original" ] && [ ! -L "$original" ]; then exit 0;fi
    slm_hold_switch && slm_expected_route "$mode" "$expected" &&
        slm_only_seed_files && slm_detached || exit 1
    retired=$parent/.nfqws2-sd-retire.$$
    (umask 077; "$slj_bb" mkdir "$retired") 2>/dev/null || exit 1
    # The destination is absent inside our 0700 directory. Native mv
    # cannot treat it as an existing directory or replace a foreign path.
    if ! { slm_expected_route "$mode" "$expected" && slm_only_seed_files &&
        slm_detached && "$slj_bb" mv "$original" "$retired/withdrawn"; }; then
        "$slj_bb" rmdir "$retired" 2>/dev/null || :
        exit 1
    fi
    slr_directory=$retired/withdrawn
    slm_expected_route "$mode" "$expected" && slm_only_seed_files || exit 1
    "$slj_bb" rm "$slr_directory/servers.conf" "$slr_directory/seed.receipt" "$slr_directory/switch.lock" &&
        "$slj_bb" rmdir "$slr_directory" "$retired" && slj_sync "$parent"
)

# Only a caller that has proved firmware DNS no longer uses this pointer
# can withdraw the initial seed or a guardian's exact active generation.
slm_cleanup() { [ "$#" = 1 ] && slm_withdraw seed "$1"; }
slm_withdraw_active() { [ "$#" = 1 ] && slm_withdraw active "$1"; }
