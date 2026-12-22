#!/bin/sh
# procd starts this only for an active orchestrator. exec preserves the core's
# process identity, and a fresh observation directory belongs to that lifetime.
PATH=/usr/sbin:/usr/bin:/sbin:/bin
export PATH
set -f
RUN_DIR=/var/run/nfqws2-native
ORCHESTRATOR_MEDIA_BINARY=/usr/libexec/nfqws2-orchestrator-media
ORCHESTRATOR_MEDIA_LUA=/usr/lib/nfqws2/orchestrator-media/observer.lua
ORCHESTRATOR_MEDIA_BUSYBOX=/bin/busybox
. /usr/lib/nfqws2/orchestrator-media/runtime.sh || exit 1
if [ "$#" = 1 ] && [ "$1" = --retire ]; then
    asus_orchestrator_media_stop
    exit 0
fi
ASUS_ORCHESTRATOR_BASE_ARGS=
ASUS_ORCHESTRATOR_REFERENCE_ARGS=
identity=
for argument; do
    case "$argument" in
        --lua-desync=community_orchestrator_reference) ASUS_ORCHESTRATOR_REFERENCE_ARGS=1;;
        --user=*|--uid=*) identity=$argument;;
    esac
done
if [ -n "$identity" ]; then asus_orchestrator_media_prepare "$identity" || :; fi

if [ -n "$ASUS_ORCHESTRATOR_BASE_ARGS" ]; then
    media_directory=$(asus_orchestrator_media_directory) || exec /usr/bin/nfqws2 "$@"
    core_pid=$$
    (
        # The core drops privileges during its own startup. Wait only for this
        # exact exec and process, then start the independent sampler.
        tries=0
        while [ "$tries" -lt 12 ] && kill -0 "$core_pid" 2>/dev/null; do
            if [ "$(readlink -f "/proc/$core_pid/exe" 2>/dev/null)" = "$(readlink -f /usr/bin/nfqws2 2>/dev/null)" ] &&
               awk '/^Uid:/{uid=$3}/^Gid:/{gid=$3}END{exit !(uid>0&&gid>0)}' "/proc/$core_pid/status" 2>/dev/null; then
                asus_orchestrator_media_start "$core_pid"
                exit 0
            fi
            tries=$((tries+1))
            sleep 1
        done
        # This supervisor owns only its initial directory. A later procd
        # start can already have replaced the pointer.
        [ "$(asus_orchestrator_media_directory 2>/dev/null)" != "$media_directory" ] || asus_orchestrator_media_stop
    ) </dev/null >/dev/null 2>&1 7>&- 8>&- 9>&- &
    exec /usr/bin/nfqws2 "$@" $ASUS_ORCHESTRATOR_BASE_ARGS
fi
exec /usr/bin/nfqws2 "$@"
