#!/bin/sh
# Run from a verified, privately extracted release bundle on Entware.
set -eu
umask 077
PATH=/opt/bin:/opt/sbin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH

fail() { case "$1" in \[install_*\]*) ;; *) set -- "[install_unknown]" "$@";; esac; printf '%s\n' "$*" >&2; exit 1; }
[ "$#" -eq 0 ] || fail '[install_usage] Используйте sh ./keenetic-offline-install.sh без параметров.'
[ "$(id -u)" = 0 ] || fail '[install_root] Откройте SSH Entware от имени root.'
BB=/opt/bin/busybox
PHP=/opt/bin/php-cgi
[ -x "$BB" ] && [ -x "$PHP" ] || fail '[install_entware] Для офлайн-обновления нужен Entware с установленной панелью.'

protected() (
    stamp=$("$BB" stat -t "$1") || exit 1
    case "$stamp" in "$1 "*) stamp=${stamp#"$1 "} ;; *) exit 1;; esac
    set -f
    set -- $stamp
    [ "$#" -ge 8 ] && [ "$4" = 0 ] || exit 1
    case "$3" in ''|*[!0-9a-fA-F]*) exit 1;; esac
    [ "$((0x$3 & 0022))" = 0 ]
)
case "$0" in */*) location=${0%/*} ;; *) location=. ;; esac
CDPATH= cd -P -- "$location" || fail '[install_offline_files] Каталог офлайн-набора недоступен.'
bundle=$(pwd -P)
protected . || fail '[install_offline_files] Распакуйте офлайн-набор в каталог root без прав записи для других пользователей.'
for script in ./install.sh ./keenetic-offline-apply.php; do
    [ -f "$script" ] && [ ! -L "$script" ] && protected "$script" || fail '[install_offline_files] Файлы офлайн-набора отсутствуют или имеют небезопасные права.'
done

# The working directory pins the bundle while the regular staged reader checks
# its signed metadata and IPKs. Execute PHP from a private system directory.
base=$(CDPATH= cd -P /tmp && pwd -P)
work=$(mktemp -d "$base/nfqws-keenetic-offline.XXXXXXXX") || fail '[install_temp] Не удалось создать временный каталог.'
trap 'rm -f -- "$work/apply.php"; rmdir -- "$work"' EXIT
trap 'exit 130' INT
trap 'exit 143' HUP TERM
cp ./keenetic-offline-apply.php "$work/apply.php" && chmod 0600 "$work/apply.php" || exit 1

run_php() {
    set -- -d register_argc_argv=1 -d max_execution_time=0 -d max_input_time=-1 -q -f "$work/apply.php" -- "$@" "$bundle"
    if [ -f /opt/lib/php8/openssl.so ] && [ ! -L /opt/lib/php8/openssl.so ]; then
        set -- -d extension=/opt/lib/php8/openssl.so "$@"
    fi
    env -u REQUEST_METHOD -u QUERY_STRING -u CONTENT_TYPE -u CONTENT_LENGTH -u SCRIPT_FILENAME \
        "$PHP" -n "$@"
}

# An existing operation is resumed without rewriting its signed input or
# querying the opkg versions in the middle of a package-manager transaction.
if run_php probe; then :
else
    status=$?
    [ "$status" = 3 ] || exit "$status"
    "$BB" sh ./install.sh --stage-panel-update "$bundle" || fail '[install_offline_files] Не удалось подготовить подписанный офлайн-набор.'
fi
run_php install
