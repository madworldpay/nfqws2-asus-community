#!/bin/sh

asus_core_binary() {
    /opt/bin/php-cgi -n -d extension=/opt/lib/php8/openssl.so -q \
        -f /opt/lib/nfqws2-asus/core-binary.php
}

asus_core_component_path() {
    local physical remainder digest
    physical=$(readlink -f /opt) || return 1
    [ -n "$physical" ] && [ "$physical" != / ] || return 1
    case "$1" in
        "$physical"/var/lib/nfqws2-asus/core/objects/*/nfqws2) ;;
        *) return 1 ;;
    esac
    remainder=${1#"$physical"/var/lib/nfqws2-asus/core/objects/}
    digest=${remainder%/nfqws2}
    case "$digest" in ''|*[!0-9a-f]*) return 1 ;; esac
    [ "${#digest}" -eq 64 ]
}

asus_core_ticks() {
    sed 's/^.*) //' "/proc/$1/stat" 2>/dev/null | awk '$1 != "Z" {print $20}'
}

asus_core_digest() {
    sha256sum < "$1" | awk 'length($1)==64 && $1 ~ /^[a-f0-9]+$/ {print $1}'
}

asus_core_remember() (
    local pid ticks boot digest executable temporary
    pid=$(cat "$PIDFILE") || return 1
    case "$pid" in ''|*[!0-9]*) return 1 ;; esac
    [ "$pid" -gt 1 ] || return 1
    asus_core_component_path "$NFQWS_BIN" || return 1
    ticks=$(asus_core_ticks "$pid")
    boot=$(cat /proc/sys/kernel/random/boot_id)
    executable=$(readlink "/proc/$pid/exe") || return 1
    [ -n "$ticks" ] && [ -n "$boot" ] && [ "$executable" = "$NFQWS_BIN" ] || return 1
    digest=$(asus_core_digest "/proc/$pid/exe")
    [ -n "$digest" ] && [ "$digest" = "$(asus_core_digest "$NFQWS_BIN")" ] || return 1
    [ "$ticks" = "$(asus_core_ticks "$pid")" ] || return 1
    temporary=$(/opt/libexec/nfqws2-asus/busybox mktemp "$RUN_DIR/.core-process.XXXXXX") || return 1
    trap 'rm -f "$temporary"' EXIT
    printf '%s\n' "$pid" "$ticks" "$boot" "$executable" "$digest" > "$temporary" &&
        mv "$temporary" "$RUN_DIR/core-process"
)

# Output the owned live PID. Return 1 when that process is gone, 2 when
# the protected record or the observed process cannot authorize a stop.
asus_core_recorded_pid() {
    local record=$RUN_DIR/core-process pid ticks boot executable digest seen path
    [ ! -L "$RUN_DIR" ] && [ ! -L "$record" ] && [ -f "$record" ] || return 2
    stat -t "$RUN_DIR" | awk '$4=="41c0" && $5==0 {ok=1} END{exit !ok}' || return 2
    stat -t "$record" | awk '$2<=4608 && $4=="8180" && $5==0 && $9==1 {ok=1} END{exit !ok}' || return 2
    {
        IFS= read -r pid && IFS= read -r ticks && IFS= read -r boot &&
            IFS= read -r executable && IFS= read -r digest && ! IFS= read -r seen
    } < "$record" || return 2
    case "$pid" in ''|*[!0-9]*) return 2 ;; esac
    case "$ticks" in ''|*[!0-9]*) return 2 ;; esac
    case "$digest" in ''|*[!0-9a-f]*) return 2 ;; esac
    [ "$pid" -gt 1 ] && [ "${#digest}" -eq 64 ] && asus_core_component_path "$executable" || return 2
    [ "$boot" = "$(cat /proc/sys/kernel/random/boot_id)" ] || return 1
    seen=$(asus_core_ticks "$pid")
    [ "$seen" = "$ticks" ] || return 1
    [ "$pid" = "$(cat "$PIDFILE" 2>/dev/null)" ] || return 2
    path=$(readlink "/proc/$pid/exe" 2>/dev/null) || return 2
    case "$path" in "$executable"|"$executable (deleted)") ;; *) return 2 ;; esac
    [ "$(asus_core_digest "/proc/$pid/exe")" = "$digest" ] || return 2
    [ "$ticks" = "$(asus_core_ticks "$pid")" ] || return 1
    printf '%s\n' "$pid"
}

asus_core_has_record() {
    [ -e "$RUN_DIR/core-process" ] || [ -L "$RUN_DIR/core-process" ]
}

asus_core_prepare() {
    local action=$1 pid='' status observed expected
    if asus_core_has_record; then
        pid=$(asus_core_recorded_pid)
        status=$?
        [ "$status" -le 1 ] || return 1
        # Stop may use the saved process identity even when selection is damaged.
        [ "$action" != stop ] || return 0
    fi
    NFQWS_BIN=$(asus_core_binary) || return 1
    if [ "$NFQWS_BIN" != /opt/usr/bin/nfqws2 ]; then
        asus_core_component_path "$NFQWS_BIN" || return 1
    fi
    if ! asus_core_has_record && [ -f "$PIDFILE" ]; then
        pid=$(cat "$PIDFILE") || return 1
        case "$pid" in ''|*[!0-9]*) return 1 ;; esac
        [ "$pid" -gt 1 ] || return 1
        [ -n "$(asus_core_ticks "$pid")" ] || pid=''
    fi
    if [ -n "$pid" ]; then
        observed=$(readlink "/proc/$pid/exe" 2>/dev/null) || return 1
        expected=$(readlink -f "$NFQWS_BIN") || return 1
        if [ "$NFQWS_BIN" = /opt/usr/bin/nfqws2 ] && [ "$observed" = "$expected (deleted)" ]; then
            return 0
        fi
        [ "$observed" = "$expected" ] || return 1
    fi
}

asus_core_retire() {
    local pid status tries=0
    pid=$(asus_core_recorded_pid)
    status=$?
    if [ "$status" = 0 ]; then
        kill -TERM "$pid" || return 1
        while [ "$tries" -lt 5 ]; do
            asus_core_recorded_pid >/dev/null
            status=$?
            [ "$status" = 0 ] || break
            sleep 1
            tries=$((tries+1))
        done
        if [ "$status" = 0 ]; then
            asus_core_recorded_pid >/dev/null
            status=$?
        fi
    fi
    [ "$status" = 1 ] || return 1
    rm -f "$RUN_DIR/core-process" "$PIDFILE"
}
