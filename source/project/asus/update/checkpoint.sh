#!/opt/libexec/nfqws2-asus/busybox sh
umask 077
exec /opt/bin/php-cgi -n -d display_errors=0 -d register_argc_argv=1 -q -f /opt/lib/nfqws2-asus/update/checkpoint.php -- "$@"
