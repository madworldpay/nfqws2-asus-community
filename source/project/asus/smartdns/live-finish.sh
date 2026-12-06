#!/bin/sh
# Invoked after the native tick has released its locks.
set -f
umask 077
[ "$#" = 2 ] || exit 2
. /jffs/nfqws2-asus-smartdns/native-common.sh || exit 2
sd_protected "$sd_updates/apply.lock" - -rw------- &&
    sd_config_file "$sd_updates/apply.lock" &&
    sd_protected "$sd_opt/smartdns/config.lock" - -rw------- &&
    sd_config_file "$sd_opt/smartdns/config.lock" || exit 2
exec 8<"$sd_updates/apply.lock" 9<"$sd_opt/smartdns/config.lock" || exit 2
/usr/bin/flock -s -n 8 && /usr/bin/flock -n 9 || exit 3
unset REQUEST_METHOD QUERY_STRING CONTENT_TYPE CONTENT_LENGTH SCRIPT_FILENAME
exec /opt/bin/php-cgi -n -d register_argc_argv=1 -q -f /opt/lib/nfqws2-asus/smartdns/live-finish.php -- "$@"
