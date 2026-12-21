#!/opt/libexec/nfqws2-asus/busybox sh
umask 077
bb=/opt/libexec/nfqws2-asus/busybox
PATH=/opt/bin:/opt/sbin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH
unset REQUEST_METHOD QUERY_STRING CONTENT_TYPE CONTENT_LENGTH SCRIPT_FILENAME
[ "$("$bb" id -u)" = 0 ] || exit 1
case "$1" in
    tick)
        state=/opt/etc/nfqws-asus-web/strategy-automation
        [ -f "$state/active.json" ] || [ -f "$state/job.json" ] || exit 0
        ;;
    clear-vpn)
        [ -f /opt/etc/nfqws-asus-web/strategy-reserve-vpn/active.json ] || exit 0
        ;;
    *) exit 2 ;;
esac
cd / || exit 1
exec /opt/bin/php-cgi -q -d register_argc_argv=1 -d memory_limit=96M -f /opt/lib/nfqws2-asus/strategy-automation-cli.php -- "$1"
