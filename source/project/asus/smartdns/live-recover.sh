#!/bin/sh
# Source after live-journal.sh. The caller holds the native state and
# forwarding locks and supplies identity, reload and LAN-probe callbacks.
slr_directory=$slj_runtime/forward

# The normal route has a fixed, root-owned ancestry. Check the complete
# chain on each call in one BusyBox pass. Never cache a successful check
# across a pointer read, and still check the mount and the file separately.
slr_jffs_chain() {
    LC_ALL=C "$slj_bb" ls -ldn / /jffs "$slj_root" "$slj_root/stat-proof" \
        "$slj_runtime" "$slr_directory" 2>/dev/null |
        "$slj_bb" awk -v root="$slj_root" -v runtime="$slj_runtime" '
            BEGIN {
                want["/"]=want["/jffs"]="parent"
                want[root]="drwx------"
                want[root "/stat-proof"]="-rwx------"
                want[runtime]=want[runtime "/forward"]="drwxr-xr-x"
            }
            {
                if (!($NF in want) || $3!="0") bad=1
                else if (want[$NF]=="parent") {
                    if (substr($1,1,1)!="d" || substr($1,6,1)=="w" || substr($1,9,1)=="w") bad=1
                } else if ($1!=want[$NF] || ($NF==root "/stat-proof" && $2!=1)) bad=1
                delete want[$NF]
            }
            END { exit (bad || NR!=6) }' && slj_runtime_mount_state
}

slr_protected_directory() {
    local path=$slr_directory meta retired=$slj_runtime/.nfqws2-sd-retire.$$
    if [ "$slj_use_stat_proof" = 1 ] && [ "$slj_owner" = 0 ] &&
        [ "$slj_root" = /jffs/nfqws2-asus-smartdns ] &&
        [ "$slj_runtime" = /jffs/nfqws2-smartdns-runtime ] && [ "$path" = "$slj_runtime/forward" ]; then
        slr_jffs_chain
        return $?
    fi
    slj_runtime_valid || return 1
    case "$path" in
        "$slj_runtime/forward") ;;
        "$retired/withdrawn") [ "$(slj_stat -c '%u:%a' "$retired")" = "$slj_owner:700" ] || return 1;;
        *) return 1;;
    esac
    [ "$(slj_stat -c '%u:%a' "$path")" = "$slj_owner:755" ] || return 1
    while [ "$path" != / ]; do
        [ -d "$path" ] && [ ! -L "$path" ] || return 1
        meta=$(slj_stat -c '%u:%a' "$path") || return 1
        case "$meta" in
            0:1777) [ "$path" = /tmp ] || return 1;;
            0:*|"$slj_owner":*)
                case "${meta#*:}" in *[2367]?|*[2367]) return 1;; esac;;
            *) return 1;;
        esac
        path=$("$slj_bb" dirname "$path") || return 1
    done
}

slr_pointer() {
    local file=$1 info port hash
    [ "${file%/*}" = "$slr_directory" ] && slr_protected_directory &&
        [ -f "$file" ] && [ ! -L "$file" ] || return 1
    info=$(slj_stat -c '%u %a %h %s %d %i %Y %Z' "$file") || return 1
    set -- $info
    [ "$#" = 8 ] && [ "$1" = "$slj_owner" ] && [ "$2" = 644 ] &&
        [ "$3" = 1 ] && [ "$4" = 22 ] || return 1
    for port in 6054 6055; do
        if printf 'server=127.0.0.1#%s\n' "$port" | "$slj_bb" cmp -s "$file" -; then
            case "$port" in
                6054) hash=b970603984cb4ed66f573797b1fa28d84b908adb39343c2795fa9e18fccb2fd4;;
                6055) hash=acc9ed4eb01ebaee8cc97482726c328c7aa5aa1f9d40e89da4d680d28ae61a96;;
            esac
            [ "$info" = "$(slj_stat -c '%u %a %h %s %d %i %Y %Z' "$file")" ] || return 1
            printf '%s:%s:%s\n' "$5" "$6" "$hash"
            return 0
        fi
    done
    return 1
}

slr_unchanged() {
    local current_frontend
    slj_record_matches "$slj_root/live-handoff" "$slj_generation" &&
        current_frontend=$(slr_frontend) && [ "$current_frontend" = "$frontend" ] &&
        [ "$(slr_pointer "$route")" = "$1" ]
}

slr_same_engine() {
    local observed
    observed=$(slr_engine "$1") && [ "$observed" = "$1" ]
}

slr_old_owns_route() {
    slr_same_engine "$slj_old" && slr_unchanged "$1"
}

slr_sync_journal() {
    slj_sync "$slj_root/live-handoff" && slj_sync "$slj_root"
}

slr_stage_old() (
    local file
    slr_protected_directory || exit 1
    for file in "$stage".0 "$stage".1 "$stage".2 "$stage".3; do
        [ ! -e "$file" ] && [ ! -L "$file" ] || continue
        # A failed or interrupted attempt leaves only a protected sibling.
        # No later attempt adopts it without its recorded generation.
        (umask 077;set -C;printf 'server=127.0.0.1#%s\n' "${slj_old%%:*}" > "$file") 2>/dev/null ||
            exit 1
        "$slj_bb" chmod 644 "$file" && slj_sync "$file" && slj_sync "$slr_directory" &&
            slr_pointer "$file" || exit 1
        exit 0
    done
    exit 1
)

# slr_recover REQUEST CURRENT_BOOT EXPECTED_FRONTEND_PID:TICKS
# slr_frontend proves dnsmasq currently uses the fixed servers-file and
# emits its identity. slr_engine emits a fresh full engine proof for the
# expected listening engine. slr_hup
# rechecks the exact authorized identity immediately before sending HUP.
# slr_probe_lan proves that dnsmasq reaches the specified engine on both
# transports, using a distinct, uncached known answer. The caller bounds
# all callbacks and handles post-rollback process cleanup separately.
slr_recover() (
    local request=${1:-} boot=${2:-} frontend=${3:-}
    local route=$slr_directory/servers.conf stage=$slr_directory/.restore-$request
    local pointer old candidate decision restore file found=''
    if [ "$#" != 3 ] || [ -z "$frontend" ] ||
        ! slj_load || [ "$slj_request" != "$request" ]; then
        printf '%s\n' conflict
        exit 1
    fi
    if [ "$slj_boot" != "$boot" ]; then
        printf '%s\n' stale_boot
        exit 1
    fi
    pointer=$(slr_pointer "$route") || pointer=-
    old=$(slr_engine "$slj_old") || old=-
    candidate=$(slr_engine "$slj_candidate") || candidate=-
    decision=$(slj_decide "$boot" "$pointer" "$old" "$candidate") || decision=conflict
    case "$decision" in
        keep_candidate)
            if slr_same_engine "$slj_candidate" && slr_unchanged "$pointer"; then
                printf '%s\n' kept_candidate
                exit 0
            fi
            printf '%s\n' conflict
            exit 1;;
        keep_old|restore_old)
            if ! slr_old_owns_route "$pointer"; then
                printf '%s\n' conflict
                exit 1
            fi;;
        *)
            printf '%s\n' conflict
            exit 1;;
    esac

    if [ "$decision" = restore_old ]; then
        if [ "$slj_phase" != recovering ]; then
            restore=$(slr_stage_old) || { printf '%s\n' unverified;exit 1; }
            slr_old_owns_route "$pointer" || { printf '%s\n' conflict;exit 1; }
            slj_advance "$request" "$slj_phase" recovering "$restore" ||
                { printf '%s\n' unverified;exit 1; }
            slj_load && [ "$slj_request" = "$request" ] && [ "$slj_boot" = "$boot" ] &&
                [ "$slj_phase" = recovering ] && [ "$slj_restore_pointer" = "$restore" ] ||
                { printf '%s\n' conflict;exit 1; }
        fi
        for file in "$stage".0 "$stage".1 "$stage".2 "$stage".3; do
            if [ "$(slr_pointer "$file")" = "$slj_restore_pointer" ]; then
                found=$file
                break
            fi
        done
        [ -n "$found" ] || { printf '%s\n' conflict;exit 1; }
        # A previous journal rename might have returned a sync failure.
        slr_sync_journal || { printf '%s\n' unverified;exit 1; }
        slr_old_owns_route "$slj_candidate_pointer" &&
            [ "$(slr_pointer "$found")" = "$slj_restore_pointer" ] ||
            { printf '%s\n' conflict;exit 1; }
        "$slj_bb" mv -f "$found" "$route" ||
            { printf '%s\n' unverified;exit 1; }
        pointer=$slj_restore_pointer
    fi

    if [ "$slj_phase" = recovering ]; then
        slj_sync "$slr_directory" || { printf '%s\n' unverified;exit 1; }
    fi
    slr_old_owns_route "$pointer" || { printf '%s\n' conflict;exit 1; }
    if ! slr_probe_lan "$slj_old"; then
        # The pointer may already be in place after a crash before HUP.
        # A terminal receipt is only checked and is never reapplied.
        [ "$slj_phase" != rolled_back ] || { printf '%s\n' unverified;exit 1; }
        slr_old_owns_route "$pointer" || { printf '%s\n' conflict;exit 1; }
        slr_hup "$frontend" && slr_probe_lan "$slj_old" ||
            { printf '%s\n' unverified;exit 1; }
    fi
    slr_old_owns_route "$pointer" || { printf '%s\n' conflict;exit 1; }
    if [ "$slj_phase" = rolled_back ]; then
        # A previous terminal write can have succeeded before sync failed.
        slr_sync_journal || { printf '%s\n' unverified;exit 1; }
        slr_old_owns_route "$pointer" || { printf '%s\n' conflict;exit 1; }
    else
        slj_advance "$request" "$slj_phase" rolled_back - ||
            { printf '%s\n' unverified;exit 1; }
    fi
    printf '%s\n' rolled_back
)
