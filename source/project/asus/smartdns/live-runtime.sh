#!/bin/sh
# Source after native-common.sh in a newly launched /bin/sh child. The
# guardian keeps its update/configuration locks and owns this child via $!.
# The staged request, profile, configuration and installed artifact digests
# come from the trusted transaction. No path is read from the intent.

sdr_digest() {
    case "$1" in ''|*[!a-f0-9]*) return 1;; esac
    [ "${#1}" = "$2" ]
}

sdr_parent() {
    local line rest
    IFS= read -r line < "/proc/$1/stat" || return 1
    rest=${line##*) };set -- $rest
    [ "${1:-Z}" != Z ] && sd_pid "${2:-}" || return 1
    printf '%s\n' "$2"
}

sdr_guardian() {
    local parent helper proof held
    parent=$(sdr_parent "$$") && sd_same "$1" "$2" || return 1
    if [ "$parent" = "$1" ]; then return 0;fi
    helper=$sd_root/live-process-owner
    sd_protected "$helper" - -rwx------ && sd_protected "$sd_root/stat-proof" - -rwx------ &&
        [ "$("$sd_bb" readlink "/proc/$parent/exe")" = "$helper" ] || return 1
    proof=$("$sd_root/stat-proof" lstat "$helper") &&
        held=$("$sd_root/stat-proof" fd /proc/self/fd/6 6<"/proc/$parent/exe") &&
        [ "$proof" = "$held" ] && [ "$(sdr_parent "$parent")" = "$1" ] &&
        [ "$(sdr_parent "$$")" = "$parent" ] && sd_same "$1" "$2"
}

sdr_matches_hash() {
    local actual
    actual=$("$1" sha256sum < "$2") && [ "${actual%% *}" = "$3" ]
}

sdr_config_agrees() {
    local config=$1 request=$2 port=$3
    "$sd_bb" tr -d '\000' < "$config" | "$sd_bb" cmp -s "$config" - || return 1
    "$sd_bb" awk -v request="$request" -v port="$port" '
        BEGIN {
            host="127.0.0.1:" port
            canary="address /nfqws2-" request ".invalid/" (port=="6054" ? "1.1.1.1" : "1.0.0.1")
        }
        {
            key=tolower($1)
            if ($0=="bind " host) udp++
            else if ($0=="bind " host " -no-serve-expired") strict_udp++
            else if ($0=="bind-tcp " host) tcp++
            else if ($0=="bind-tcp " host " -no-serve-expired") strict_tcp++
            else if (key ~ /^(bind|conf|include)(-|$)/) bad=1
            if ($0==canary) sentinel++
        }
        END {exit (bad || udp+strict_udp!=1 || tcp+strict_tcp!=1 || strict_udp!=strict_tcp || sentinel!=1)}
    ' "$config"
}

# sdr_live_exec REQUEST PORT PROFILE_SHA CONFIG_SHA BUNDLE_SHA ELF_SHA GUARD_PID GUARD_TICKS
# Returns 2 on preflight failure and otherwise replaces this shell with
# the pinned foreground executable. The guardian still proves the process
# executable identity and both loopback listener sockets before cutover.
sdr_live_exec() {
    [ "$#" = 8 ] || return 2
    local request=$1 port=$2 profile=$3 config_sha=$4 bundle_sha=$5 elf_sha=$6
    local guardian_pid=$7 guardian_ticks=$8 engine_root bundle run config pidfile size hash_tool
    sdr_digest "$request" 32 && sdr_digest "$profile" 64 && sdr_digest "$config_sha" 64 &&
        sdr_digest "$bundle_sha" 64 && sdr_digest "$elf_sha" 64 &&
        sd_pid "$guardian_pid" && sd_digits "$guardian_ticks" 20 &&
        sdr_guardian "$guardian_pid" "$guardian_ticks" || return 2
    case "$port" in 6054|6055) :;; *) return 2;; esac

    umask 077
    exec 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&-
    engine_root=$("$sd_bb" readlink -f /opt/lib/nfqws2-asus/smartdns-engine) || return 2
    bundle=$engine_root/$bundle_sha
    run=$sd_opt/smartdns/jobs/$request
    config=$run/runtime.conf
    pidfile=$run/runtime.pid
    sd_protected "$engine_root" d drwx------ &&
        sd_protected "$bundle" d drwx------ && sd_protected "$bundle/lib" d drwx------ &&
        sd_protected "$bundle/smartdns" - -rwx------ && [ -x "$bundle/smartdns" ] &&
        sd_protected "$sd_opt/smartdns" d && sd_protected "$sd_opt/smartdns/jobs" d &&
        sd_protected "$run" d drwx------ && sd_protected "$config" - -rw------- &&
        sd_protected "$run/live.intent" - -rw------- && sd_protected "$run/engine.digest" - -rw------- &&
        [ ! -e "$pidfile" ] && [ ! -L "$pidfile" ] || return 2

    printf '1\t%s\t%s\t%s\t%s\n' "$request" "$port" "$profile" "$config_sha" |
        "$sd_bb" cmp -s "$run/live.intent" - || return 2
    printf '%s\n' "$bundle_sha" | "$sd_bb" cmp -s "$run/engine.digest" - || return 2
    size=$("$sd_bb" wc -c < "$config") || return 2
    [ "$size" -gt 0 ] && [ "$size" -le 131072 ] || return 2
    hash_tool=$sd_bb
    if ! "$hash_tool" sha256sum /dev/null >/dev/null 2>&1; then
        hash_tool=/opt/libexec/nfqws2-asus/busybox
        sd_protected "$hash_tool" - && [ -x "$hash_tool" ] || return 2
    fi
    sdr_matches_hash "$hash_tool" "$config" "$config_sha" && sdr_config_agrees "$config" "$request" "$port" &&
        sdr_matches_hash "$hash_tool" "$bundle/smartdns" "$elf_sha" || return 2
    [ "$("$sd_bb" readlink "$engine_root/current")" = "$bundle_sha" ] &&
        sdr_guardian "$guardian_pid" "$guardian_ticks" && cd "$bundle" || return 2
    exec "$sd_bb" env -i PATH=/usr/bin:/bin LANG=C ./smartdns -f -c "$config" -p "$pidfile"
}
