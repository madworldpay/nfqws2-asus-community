# Optional, read-only media observation for an active Community orchestrator.
ORCHESTRATOR_MEDIA_BINARY=${ORCHESTRATOR_MEDIA_BINARY:-/opt/libexec/nfqws2-asus/orchestrator-media}
ORCHESTRATOR_MEDIA_LUA=${ORCHESTRATOR_MEDIA_LUA:-/opt/lib/nfqws2-asus/orchestrator-media/observer.lua}
ORCHESTRATOR_MEDIA_BUSYBOX=${ORCHESTRATOR_MEDIA_BUSYBOX:-/opt/libexec/nfqws2-asus/busybox}

asus_orchestrator_media_parent() {
    local parent resolved
    for parent in /var/run /run /tmp/run; do
        [ -d "$parent" ] || continue
        resolved=$(readlink -f "$parent") || continue
        case "$resolved" in
            /var/run|/run) ;;
            /tmp/run)
                # The native /var link is safe only while the shared tmp
                # directory has root ownership and the sticky bit.
                [ "$(LC_ALL=C ls -dn /tmp | awk 'NR==1 {print $1":"$3}')" = drwxrwxrwt:0 ] || continue;;
            *) continue;;
        esac
        [ ! -L "$resolved" ] &&
          [ "$(LC_ALL=C ls -dn "$resolved" | awk 'NR==1 {print $1":"$3}')" = drwxr-xr-x:0 ] || continue
        printf '%s\n' "$resolved"
        return 0
    done
    return 1
}

asus_orchestrator_media_control() {
    local create=${1:-no} directory parent
    if [ -n "${ORCHESTRATOR_MEDIA_CONTROL:-}" ]; then
        directory=$ORCHESTRATOR_MEDIA_CONTROL
    elif [ -n "${RUN_DIR:-}" ]; then
        directory=$RUN_DIR
    else
        parent=$(asus_orchestrator_media_parent) || return 1
        directory=$parent/nfqws2-orchestrator-media-control
    fi
    if [ "$create" = yes ] && [ ! -e "$directory" ] && [ ! -L "$directory" ]; then
        mkdir -m 0700 "$directory" || return 1
    fi
    [ -d "$directory" ] && [ ! -L "$directory" ] &&
      [ "$(LC_ALL=C ls -dn "$directory" | awk 'NR==1 {print $1":"$3}')" = drwx------:0 ] || return 1
    printf '%s\n' "$directory"
}

asus_orchestrator_media_directory() {
    local control pointer directory
    control=$(asus_orchestrator_media_control) || return 1
    pointer=$control/orchestrator-media-directory
    [ -f "$pointer" ] && [ ! -L "$pointer" ] || return 1
    directory=$(cat "$pointer") || return 1
    case "$directory" in
      /var/run/nfqws2-orchestrator-media.[A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9]|\
      /run/nfqws2-orchestrator-media.[A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9]|\
      /tmp/run/nfqws2-orchestrator-media.[A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9][A-Za-z0-9]) ;;
      *) return 1;;
    esac
    [ -d "$directory" ] && [ ! -L "$directory" ] || return 1
    LC_ALL=C ls -dn "$directory" | awk 'NR==1 && $1=="drwx--x---" && $3==0 && $4>0 {ok=1} END{exit !ok}' || return 1
    printf '%s\n' "$directory"
}

asus_orchestrator_media_worker_running() {
    local directory=$1 pid
    [ -f "$directory/worker.pid" ] && [ ! -L "$directory/worker.pid" ] || return 1
    pid=$(cat "$directory/worker.pid" 2>/dev/null) || return 1
    case "$pid" in ''|*[!0-9]*) return 1;; esac
    [ "$pid" -gt 1 ] && kill -0 "$pid" 2>/dev/null &&
      [ "$(readlink "/proc/$pid/exe" 2>/dev/null)" = "$(readlink -f "$ORCHESTRATOR_MEDIA_BINARY" 2>/dev/null)" ] &&
      tr '\000' '\n' < "/proc/$pid/cmdline" | grep -Fxq -- "$directory"
}

asus_orchestrator_media_stop() {
    local directory control
    control=$(asus_orchestrator_media_control) || return 0
    directory=$(asus_orchestrator_media_directory) || directory=
    rm -f "$control/orchestrator-media-directory"
    [ -n "$directory" ] || return 0
    touch "$directory/stop" || return 0
    if ! asus_orchestrator_media_worker_running "$directory"; then
        chmod 000 "$directory/requests" 2>/dev/null || :
        rm -f "$directory/requests/flows.tsv" "$directory/requests/flows.tmp" \
              "$directory/snapshot.tsv" "$directory/worker.pid" "$directory/stop"
        rmdir "$directory/requests" "$directory" 2>/dev/null || :
    fi
    return 0
}

asus_orchestrator_media_ids() {
    local identity=$1 user uid gid
    case "$identity" in
        --uid=*:*)
            user=${identity#--uid=}
            uid=${user%%:*};gid=${user#*:};;
        --user=*)
            user=${identity#--user=}
            uid=$("$ORCHESTRATOR_MEDIA_BUSYBOX" id -u "$user" 2>/dev/null) || return 1
            gid=$("$ORCHESTRATOR_MEDIA_BUSYBOX" id -g "$user" 2>/dev/null) || return 1;;
        *) return 1;;
    esac
    case "$uid" in ''|0|*[!0-9]*) return 1;; esac
    case "$gid" in ''|0|*[!0-9]*) return 1;; esac
    [ "$uid" -le 2147483647 ] && [ "$gid" -le 2147483647 ] || return 1
    printf '%s:%s\n' "$uid" "$gid"
}

asus_orchestrator_media_prepare() {
    [ -x "$ORCHESTRATOR_MEDIA_BINARY" ] && [ ! -L "$ORCHESTRATOR_MEDIA_BINARY" ] &&
      [ -f "$ORCHESTRATOR_MEDIA_LUA" ] && [ ! -L "$ORCHESTRATOR_MEDIA_LUA" ] &&
      [ -n "${ASUS_ORCHESTRATOR_REFERENCE_ARGS:-}" ] || return 0
    # Some old firmware kernels lack conntrack netlink or a compatible
    # executable ABI. Keep the existing observer usable in that case.
    "$ORCHESTRATOR_MEDIA_BINARY" --available </dev/null >/dev/null 2>&1 || return 0
    local directory parent control identity
    identity=$(asus_orchestrator_media_ids "${1:---user=nobody}") || return 0
    parent=$(asus_orchestrator_media_parent) || return 0
    control=$(asus_orchestrator_media_control yes) || return 0
    asus_orchestrator_media_stop
    directory=$("$ORCHESTRATOR_MEDIA_BUSYBOX" mktemp -d "$parent/nfqws2-orchestrator-media.XXXXXX") || return 0
    if chown "0:${identity#*:}" "$directory" && chmod 0710 "$directory" &&
       mkdir "$directory/requests" && chown "$identity" "$directory/requests" &&
       chmod 0700 "$directory/requests" &&
       printf '%s\n' "$directory" > "$control/orchestrator-media-directory"; then
        ASUS_ORCHESTRATOR_BASE_ARGS="$ASUS_ORCHESTRATOR_BASE_ARGS --lua-init=@$ORCHESTRATOR_MEDIA_LUA --lua-init=community_orchestrator_media_enable([[$directory]])"
    else
        rmdir "$directory/requests" "$directory" 2>/dev/null || :
        rm -f "$control/orchestrator-media-directory"
    fi
    return 0
}

asus_orchestrator_media_start() {
    local directory pid start
    directory=$(asus_orchestrator_media_directory) || return 0
    [ ! -e "$directory/stop" ] && ! asus_orchestrator_media_worker_running "$directory" || return 0
    pid=${1:-}
    if [ -z "$pid" ]; then pid=$(cat "$PIDFILE" 2>/dev/null) || return 0; fi
    case "$pid" in ''|*[!0-9]*) return 0;; esac
    [ "$pid" -gt 1 ] || return 0
    tr '\000' '\n' < "/proc/$pid/cmdline" | grep -Fxq -- "--lua-init=community_orchestrator_media_enable([[$directory]])" || { asus_orchestrator_media_stop; return 0; }
    start=$(sed 's/^.*) //' "/proc/$pid/stat" 2>/dev/null | awk '{print $20}') || return 0
    case "$start" in ''|*[!0-9]*) return 0;; esac
    "$ORCHESTRATOR_MEDIA_BINARY" "$directory" "$pid" "$start" \
        </dev/null >/dev/null 2>&1 7>&- 8>&- 9>&- &
    printf '%s\n' "$!" > "$directory/worker.pid" || :
    return 0
}
