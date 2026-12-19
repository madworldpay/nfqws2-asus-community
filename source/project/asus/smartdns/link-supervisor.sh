#!/opt/libexec/nfqws2-asus/busybox sh
# Separate lifetime from the query worker. Clear the guarded file generation
# whenever the worker exits, including when it is killed during a query.
set -f
cli=/opt/lib/nfqws2-asus/smartdns/link-cli.php
php=/opt/bin/php-cgi
bb=/opt/libexec/nfqws2-asus/busybox
unset REQUEST_METHOD QUERY_STRING CONTENT_TYPE CONTENT_LENGTH SCRIPT_FILENAME
token=$1 pid=$2 child=
case "$token" in ''|*[!0-9a-f]*) exit 2;; esac
case "$pid" in ''|*[!0-9]*) exit 2;; esac
[ "${#token}" = 32 ] && [ "$pid" -gt 1 ] || exit 2
run() { "$php" -n -d register_argc_argv=1 -q -f "$cli" -- "$@"; }
starttime() { "$bb" sed 's/^.*) //' "/proc/$pid/stat" 2>/dev/null | "$bb" awk '{print $20}'; }
original=$(starttime)
[ -n "$original" ] || exit 1
cleanup() {
    trap - EXIT
    if [ -n "$child" ]; then kill "$child" 2>/dev/null || :; wait "$child" 2>/dev/null || :; fi
    run retire "$token" >/dev/null 2>&1 || :
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
while [ "$(starttime)" = "$original" ] && [ "$(run token)" = "$token" ]; do
    "$php" -n -d register_argc_argv=1 -q -f "$cli" -- watch "$token" "$pid" &
    child=$!
    wait "$child" || :
    child=
    run clear "$token" >/dev/null 2>&1 || :
    "$bb" sleep 3
done
