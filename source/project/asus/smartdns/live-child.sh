#!/bin/sh
# A private direct child of the native guardian. No command interpreter
# arguments, paths or inherited mutable settings are read from the mailbox.
set -f
umask 077
[ "$#" = 8 ] || exit 2
. /jffs/nfqws2-asus-smartdns/native-common.sh || exit 2
sd_protected "$sd_root/live-runtime.sh" - -rwx------ || exit 2
. "$sd_root/live-runtime.sh" || exit 2
sdr_live_exec "$@"
