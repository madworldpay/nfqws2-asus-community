#!/bin/sh
# Exercise the exact functions shipped to the routers without a live firewall.
set -eu
project=$(CDPATH= cd -- "$(dirname "$0")" && pwd)
root=$(mktemp -d)
trap 'rm -rf "$root"' EXIT
service=$1
hook=$2
test -x "$service" && test -x "$hook"
sh -n "$service"
sh -n "$hook"
sed -n '/^community_jumps_ready() {/,/^firewall_stop() (/p' "$service" | sed '$d' > "$root/entry"
. "$root/entry"
IPT_GROUP_PRE=pre
IPT_GROUP_NAT=nat
IPT_GROUP_POST=post
IPT_GROUP_OUT=out
# Functions run in subshells. Record attempts where the parent can see them.
events=$root/events
say() { echo "$*" >>"$events"; }
seen() { grep -c "^$1$" "$events" || :; }
reset() {
 : > "$events"
 remaining=0
 missing=
 RAW_SOCKET_UID=
 reject=
 IPV6_ENABLED=1
 saved=771
}
is_running() {
 PID_SAVED=$saved
 if [ "$scenario" = stopped ];then return 1;fi
 if [ "$scenario" = replaced ] && [ "$(seen wait)" -gt 0 ];then PID_SAVED=991;fi
 return 0
}
sleep() { test "$1" = 1; say wait; }
load_running_config() { say loaded; test "$scenario" != config_failed; }
_firewall_start() { say "$1"; test "$reject" != "$1"; }
_firewall_stop() { say "skip-$1"; }
iptables() { verify iptables "$@"; }
ip6tables() { verify ip6tables "$@"; }
verify() {
 test "$2" = -w && test "$3" = -t && test "$5" = -C && test "$7" = -j || return 2
 say "$1-$4-$6-$8"
 if [ "$1" = ip6tables ] && [ "$4" = nat ]; then return 42; fi
 if [ "$scenario" = joint ] && [ "$1" = iptables ] && [ "$(seen ip6tables)" -eq 1 ] && [ "$(seen iptables)" -eq 1 ];then return 1;fi
 if [ "$missing" = "$4-$6-$8" ] && [ "$(seen "$1")" -le "$remaining" ];then return 1;fi
 return 0
}
stop() { say stopped-service; }
expect() { test "$(seen "$1")" -eq "$2" || { echo "Wrong count $1, expected $2" >&2;exit 1; }; }
scenario=clean
reset
start_firewall
expect iptables 1; expect ip6tables 1; expect wait 0
expect ip6tables-nat-POSTROUTING-nat 0;expect iptables-mangle-OUTPUT-out 0
for point in mangle-INPUT-pre mangle-FORWARD-pre mangle-POSTROUTING-post nat-POSTROUTING-nat mangle-OUTPUT-out;do
 reset;missing="$point";remaining=1;RAW_SOCKET_UID=100
 firewall_iptables 771
 expect iptables 2;expect wait 1
done
reset;missing=mangle-INPUT-pre;remaining=4;firewall_ip6tables 771
expect ip6tables 5;expect wait 4
reset;missing=mangle-INPUT-pre;remaining=6
if firewall_iptables 771;then exit 1;fi
expect iptables 5;expect wait 4
reset;scenario=joint;start_firewall;expect iptables 2;expect ip6tables 1;expect wait 0
reset;scenario=replaced;missing=mangle-INPUT-pre;remaining=7;firewall_iptables 771;expect iptables 1;expect wait 1
reset;scenario=stopped;firewall_iptables 771;expect iptables 0;expect loaded 0
reset;scenario=clean;IPV6_ENABLED=0;firewall_ip6tables 771;expect skip-ip6tables 1;expect ip6tables 0
reset;reject=iptables
if start_firewall 2>/dev/null;then exit 1;fi
expect iptables 5;expect stopped-service 1;expect wait 4
reset;scenario=config_failed
if firewall_iptables 771;then exit 1;fi
expect loaded 5;expect iptables 0;expect wait 4
# Run only the event dispatcher with a fake service; real netfilter commands are never called.
sed -n '/^# The service owns/,$p' "$hook" | sed "s@/opt/etc/init.d/S51nfqws2@$root/dispatch@g" > "$root/callback"
printf '%s\n' '#!/bin/sh' 'echo "$1 $2" >> "$events";exit 17' > "$root/dispatch"
chmod 700 "$root/dispatch"
export events
for type in iptables ip6tables;do
 reset
 rc=0; PID=771 type="$type" /bin/sh "$root/callback" || rc=$?
 test "$rc" = 17
 expect "firewall_$type 771" 1
done
reset
PID=771 type=unsupported /bin/sh "$root/callback"
test ! -s "$events"
echo "Firewall confirmation passed (17 cases)"
