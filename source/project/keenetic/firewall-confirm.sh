# KeeneticOS may rebuild a table after a successful insert. Confirm our entry
# points only. A successful response from the last append is insufficient.
community_jumps_ready() {
  "$1" -w -t mangle -C INPUT -j "$IPT_GROUP_PRE" 2>/dev/null &&
    "$1" -w -t mangle -C FORWARD -j "$IPT_GROUP_PRE" 2>/dev/null &&
    "$1" -w -t mangle -C POSTROUTING -j "$IPT_GROUP_POST" 2>/dev/null &&
    { [ -z "$RAW_SOCKET_UID" ] || "$1" -w -t mangle -C OUTPUT -j "$IPT_GROUP_OUT" 2>/dev/null; } &&
    { [ "$1" != iptables ] || "$1" -w -t nat -C POSTROUTING -j "$IPT_GROUP_NAT" 2>/dev/null; }
}

community_apply_tables() (
  # Only an NDM callback supplies the original PID. Never revive a stopped service.
  if [ -n "${2:-}" ]; then
    is_running && [ "$PID_SAVED" = "$2" ] || return 0
  fi
  load_running_config || return 1
  if [ "$1" = ip6tables ] && [ "${IPV6_ENABLED:-0}" -eq 0 ]; then
    _firewall_stop ip6tables
  else
    _firewall_start "$1" && community_jumps_ready "$1"
  fi
)

community_sync_tables() {
  local pass
  for pass in 1 2 3 4 5; do
    community_apply_tables "$@" && return 0
    [ "$pass" -lt 5 ] || return 1
    sleep 1
  done
}

firewall_iptables() {
  community_sync_tables iptables "${1:-}"
}

firewall_ip6tables() {
  community_sync_tables ip6tables "${1:-}"
}
