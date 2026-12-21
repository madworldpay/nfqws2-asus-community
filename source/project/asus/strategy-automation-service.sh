#!/opt/bin/busybox sh
# Private minute scheduler for platforms without ASUS cru. The worker lock
# survives each tick, and stopping waits for an in-progress tick to finish.
umask 077
bb=/opt/bin/busybox
PATH=/opt/bin:/opt/sbin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH
unset REQUEST_METHOD QUERY_STRING CONTENT_TYPE CONTENT_LENGTH SCRIPT_FILENAME
runtime=/tmp/nfqws2-strategy-automation
service=/opt/lib/nfqws2-asus/strategy-automation-service.sh
runner=/opt/lib/nfqws2-asus/strategy-automation-runner.sh
[ "$("$bb" id -u)" = 0 ] || exit 1

private_runtime() {
    [ -d "$runtime" ] && [ ! -L "$runtime" ] || return 1
    [ "$(LC_ALL=C "$bb" ls -ldn "$runtime" | "$bb" awk '{print $1 ":" $3}')" = drwx------:0 ] || return 1
    for name in enabled worker.lock control.lock launch.pid worker.pid; do
        path="$runtime/$name"
        [ -e "$path" ] || [ -L "$path" ] || continue
        [ -f "$path" ] && [ ! -L "$path" ] || return 1
        [ "$(LC_ALL=C "$bb" ls -ln "$path" | "$bb" awk '{print $1 ":" $2 ":" $3}')" = -rw-------:1:0 ] || return 1
    done
}

lock_wait() {
    local fd="$1" remaining="$2"
    until flock -x -n "$fd"; do
        [ "$remaining" -gt 0 ] || return 1
        remaining=$((remaining - 1))
        "$bb" sleep 1
    done
}

process_ticks() {
    "$bb" sed 's/^.*) //' "/proc/$1/stat" 2>/dev/null |
        "$bb" awk '$1 !~ /^[ZXx]$/ && $20 ~ /^[0-9]+$/ {print $20}'
}

scheduler_status() {
    local pid ticks extra
    [ -f "$runtime/enabled" ] && [ -f "$runtime/worker.pid" ] || return 1
    read -r pid ticks extra <"$runtime/worker.pid" || return 1
    case "$pid:$ticks" in :*|*:|*[!0-9:]*) return 1 ;; esac
    [ -z "$extra" ] && [ "$pid" -gt 1 ] 2>/dev/null &&
        [ "$(process_ticks "$pid")" = "$ticks" ]
}

start_worker() {
    scheduler_status && return 0
    (
        exec 8>>"$runtime/worker.lock" || exit 1
        lock_wait 8 8 || exit 1
        : >"$runtime/enabled" || exit 1
        "$bb" rm -f "$runtime/launch.pid" "$runtime/worker.pid" || exit 1
    ) || return 1
    "$bb" start-stop-daemon -S -b -m -p "$runtime/launch.pid" -x "$bb" -- sh "$service" run \
        </dev/null >/dev/null 2>&1 9>&- || { "$bb" rm -f "$runtime/enabled"; return 1; }
    for attempt in 1 2 3 4 5; do
        scheduler_status && return 0
        "$bb" sleep 1
    done
    "$bb" rm -f "$runtime/enabled"
    return 1
}

stop_worker() {
    was_running=0
    scheduler_status && was_running=1
    "$bb" rm -f "$runtime/enabled" || return 1
    if (
        exec 8>>"$runtime/worker.lock" || exit 1
        lock_wait 8 70 || exit 1
        "$runner" clear-vpn 8>&- 9>&-
    ); then
        "$bb" rm -f "$runtime/launch.pid"
        return $?
    fi
    if [ "$was_running" = 1 ]; then start_worker; fi
    return 1
}

[ "$#" = 1 ] || exit 2
case "$1" in
    status) private_runtime && scheduler_status; exit $? ;;
    run)
        private_runtime || exit 1
        exec 8>>"$runtime/worker.lock" || exit 1
        flock -x -n 8 || exit 1
        ticks=$(process_ticks "$$")
        [ -n "$ticks" ] || exit 1
        printf '%s %s\n' "$$" "$ticks" >"$runtime/worker.pid" || exit 1
        trap '"$bb" rm -f "$runtime/worker.pid"' 0
        cd / || exit 1
        while [ -f "$runtime/enabled" ]; do
            "$runner" tick 8>&- >/dev/null 2>&1
            for attempt in 1 2 3 4 5 6 7 8 9 10 11 12; do
                [ -f "$runtime/enabled" ] || exit 0
                "$bb" sleep 5 8>&-
            done
        done
        exit 0 ;;
    start|stop|restart) ;;
    *) exit 2 ;;
esac
if [ ! -e "$runtime" ] && [ ! -L "$runtime" ]; then
    "$bb" mkdir -m 700 "$runtime" || exit 1
fi
private_runtime || exit 1
exec 9>>"$runtime/control.lock" || exit 1
lock_wait 9 5 || exit 1
case "$1" in
    start) start_worker ;;
    stop) stop_worker ;;
    restart) stop_worker && start_worker ;;
esac
