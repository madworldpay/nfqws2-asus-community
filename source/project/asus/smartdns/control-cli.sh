#!/bin/sh
[ "$#" = 1 ] || {
    printf '%s\n' 'Usage: nfqws2-smartdns-control status|rollback|resume' >&2
    exit 2
}
control=/opt/lib/nfqws2-asus/smartdns/control.sh
case "$1" in
    status|rollback) exec /bin/sh "$control" "$1";;
    resume)
        result=$(/bin/sh "$control" boot-resume)
        status=$?
        if [ -n "$result" ]; then
            printf '%s\n' "$result"
        elif [ "$status" = 0 ]; then
            printf '%s\n' '{"state":"idle","code":"no_saved_profile"}'
        fi
        exit "$status";;
    *) exit 2;;
esac
