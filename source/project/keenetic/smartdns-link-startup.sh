# Optional SmartDNS extension. The stock configuration and firewall remain the
# source of the main arguments. Older companions have no link worker.
community_link_cli() (
  local cli=/opt/lib/nfqws2-asus/smartdns/link-cli.php
  [ -f "$cli" ] && [ ! -L "$cli" ] || exit 1
  unset REQUEST_METHOD QUERY_STRING CONTENT_TYPE CONTENT_LENGTH SCRIPT_FILENAME
  exec /opt/bin/php-cgi -n -d register_argc_argv=1 -q -f "$cli" -- "$@" 7>&- 8>&- 9>&-
)

community_link_retire() {
  local token
  token=$(community_link_cli token) || return 0
  case "$token" in ''|*[!0-9a-f]*) return 0;; esac
  [ "${#token}" = 32 ] || return 0
  community_link_cli retire "$token" || :
}

community_link_prepare() {
  local hash token args
  COMMUNITY_LINK_ARGS=
  COMMUNITY_LINK_TOKEN=
  [ -f /opt/lib/nfqws2-asus/smartdns/link-cli.php ] || return 0
  hash=$(/opt/bin/busybox sha256sum < "$CONFFILE") || return 0
  hash=${hash%% *}
  [ "$hash" = "$COMMUNITY_CONFIG_HASH" ] || return 0
  args=$(community_link_cli prepare "$hash") || return 0
  [ -n "$args" ] || return 0
  token=$(community_link_cli token) || return 0
  case "$token" in ''|*[!0-9a-f]*) return 0;; esac
  [ "${#token}" = 32 ] || return 0
  COMMUNITY_LINK_ARGS=$args
  COMMUNITY_LINK_TOKEN=$token
  # The private lists exist, but no address is granted before the core starts.
  if ! (set -f; "$NFQWS_BIN" --dry-run "$1" $(_startup_args)) >/dev/null 2>&1 ||
     [ "$(/opt/bin/busybox sha256sum < "$CONFFILE" | /opt/bin/busybox cut -d ' ' -f 1)" != "$hash" ]; then
    community_link_cli retire "$token" || :
    COMMUNITY_LINK_ARGS=
    COMMUNITY_LINK_TOKEN=
  fi
}

community_link_start() {
  local pid
  [ -n "${COMMUNITY_LINK_TOKEN:-}" ] || return 0
  pid=$(cat "$PIDFILE" 2>/dev/null) || pid=
  case "$pid" in
    ''|*[!0-9]*) community_link_retire ;;
    *) /opt/lib/nfqws2-asus/smartdns/link-supervisor.sh "$COMMUNITY_LINK_TOKEN" "$pid" </dev/null >/dev/null 2>&1 7>&- 8>&- 9>&- & ;;
  esac
}
