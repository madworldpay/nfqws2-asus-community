#!/bin/sh
# Actor primitives below are shared with installer/install.sh::keenetic_emit_worker.
# Only this closed command interface is used by the staged pair transaction.
set -eu
PATH=/opt/bin:/opt/sbin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH
service=/opt/etc/init.d/S51nfqws2
pidfile=/opt/var/run/nfqws2.pid
engine=/opt/usr/bin/nfqws2
file_hash() {
    [ -f "$1" ] && [ ! -L "$1" ] || return 1
    if [ "$HASH_BUSYBOX" = 1 ]; then checksum=$("$HASH" sha256sum "$1") || return 1
    else checksum=$("$HASH" "$1") || return 1; fi
    printf '%s\n' "${checksum%% *}"
}
service_state() {
    [ -x "$service" ] && [ ! -L "$service" ] || return 1
    service_line=$("$service" status) || return 1
    case "$service_line" in
        'Service NFQWS2 is running') printf 'running\n' ;;
        'Service NFQWS2 is stopped') printf 'stopped\n' ;;
        *) return 1 ;;
    esac
}
process_stat() {
    if ! IFS= read -r stat_line 2>/dev/null < "$1/stat"; then
        [ -d "$1" ] && return 1
        return 2
    fi
    process_fields=${stat_line##*) }
    [ "$process_fields" != "$stat_line" ] || return 1
    process_name=${stat_line%") $process_fields"}
    process_name=${process_name#*(}
    process_state=${process_fields%% *}
}
process_ticks() {
    printf '%s\n' "$process_fields" | awk '$20~/^[1-9][0-9]*$/ {print $20;found=1} END {if(!found)exit 1}'
}
engine_actors_match() {
    expected_pid=${1-} expected_ticks=${2-} expected_exe=${3-}
    actor_found=0
    for process in /proc/[0-9]*; do
        [ -d "$process" ] || continue
        if process_stat "$process"; then
            case "$process_state" in Z|X|x) continue ;; esac
            executable=$(readlink "$process/exe" 2>/dev/null) || executable=''
            case "$process_name:${executable##*/}" in
                nfqws2:*|*:nfqws2|*:'nfqws2 (deleted)') ;;
                *) continue ;;
            esac
            [ "${process##*/}" = "$expected_pid" ] && [ "$executable" = "$expected_exe" ] &&
                [ "$(process_ticks)" = "$expected_ticks" ] || return 1
            actor_found=1
        else
            [ "$?" = 2 ] || return 1
        fi
    done
    if [ -n "$expected_pid" ]; then [ "$actor_found" = 1 ]; else [ "$actor_found" = 0 ]; fi
}
running_actor() {
    [ -f "$pidfile" ] && [ ! -L "$pidfile" ] || return 1
    actor_pid=$(cat "$pidfile") || return 1
    case "$actor_pid" in ''|*[!0-9]*) return 1 ;; esac
    [ "$actor_pid" -gt 1 ] 2>/dev/null && process_stat "/proc/$actor_pid" || return 1
    case "$process_state" in Z|X|x) return 1 ;; esac
    actor_ticks=$(process_ticks) && actor_exe=$(readlink -f "$engine") || return 1
    engine_actors_match "$actor_pid" "$actor_ticks" "$actor_exe" &&
        [ "$(cat "$pidfile")" = "$actor_pid" ] || return 1
    printf '%s %s\n' "$actor_pid" "$actor_ticks"
}
old_actor_closed() {
    if process_stat "/proc/${original_actor%% *}"; then
        case "$process_state" in Z|X|x) return 0 ;; esac
        remaining_ticks=$(process_ticks) || return 1
        [ "$remaining_ticks" != "${original_actor#* }" ]
    else
        [ "$?" = 2 ]
    fi
}
wait_for_engine_exit() {
    # Stock stop removes its pidfile as soon as TERM is sent. Wait for the
    # same kernel process, then check for any other NFQWS2 engine.
    attempts=0
    until old_actor_closed; do
        [ "$attempts" -lt 10 ] || return 1
        sleep 1
        attempts=$((attempts+1))
    done
    engine_actors_match
}

[ "$#" -ge 1 ] || exit 1
case "$1" in
status)
    [ "$#" = 1 ] || exit 1
    state=$(service_state) || exit 1
    if [ "$state" = running ]; then actor=$(running_actor) || exit 1; printf 'running %s\n' "$actor"
    else engine_actors_match || exit 1; printf 'stopped\n'; fi
    ;;
stop)
    [ "$#" = 3 ] || exit 1
    case "$2:$3" in *[!0-9:]*|:*) exit 1;; esac
    original_actor="$2 $3"
    [ "$(service_state)" = running ] && [ "$(running_actor)" = "$original_actor" ] || exit 1
    "$service" stop >&2
    [ "$(service_state)" = stopped ] && wait_for_engine_exit || exit 1
    printf 'stopped\n'
    ;;
start)
    [ "$#" = 1 ] || exit 1
    [ "$(service_state)" = stopped ] && engine_actors_match || exit 1
    "$service" start >&2
    [ "$(service_state)" = running ] && actor=$(running_actor) || exit 1
    printf 'running %s\n' "$actor"
    ;;
*) exit 1;;
esac
