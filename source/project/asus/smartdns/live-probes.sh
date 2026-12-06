#!/bin/sh
# Fresh process and DNS proofs for the native SmartDNS guardian.

slc_nonce() {
    "$sd_bb" head -c 16 /dev/urandom | "$sd_bb" sha256sum | "$sd_bb" cut -c 1-16
}

slc_run_probe() {
    sd_protected "$sd_root/dns-probe" - -rwx------ && [ -x "$sd_root/dns-probe" ] || return 1
    "$sd_root/dns-probe" 127.0.0.1 "$1" "$2" "$3" "$4" 450 2>/dev/null 6>&- 7>&- 8>&- 9>&-
}

slc_check_dns() {
    local request=${1:-} port=${2:-} listener=${3:-} answer protocol nonce reply
    [ "$#" = 3 ] || return 1
    case "$request" in ''|*[!a-f0-9]*) return 1;; esac
    [ "${#request}" = 32 ] || return 1
    case "$port" in 6054) answer=192.0.2.54;; 6055) answer=192.0.2.55;; *) return 1;; esac
    [ "$listener" = 53 ] || [ "$listener" = "$port" ] || return 1
    for protocol in udp tcp; do
        nonce=$(slc_nonce) || return 1
        case "$nonce" in ''|*[!a-f0-9]*) return 1;; esac
        [ "${#nonce}" = 16 ] || return 1
        reply=$(slc_run_probe "$listener" "$nonce.nfqws2-$request.invalid" A "$protocol") || return 1
        [ "$reply" = "{\"ok\":true,\"rcode\":0,\"truncated\":false,\"answers\":[\"$answer\"],\"reason\":\"ready\"}" ] || return 1
    done
}

slr_frontend() {
    local config=/tmp/etc/dnsmasq.conf identity stamp digest
    identity=$(sd_primary_identity) && sd_config_declares_forwarding 1 "$config" || return 1
    stamp=$(slj_stat -c '%u %a %h %s %d %i %Y %Z' "$config") || return 1
    digest=$("$sd_bb" sha256sum < "$config") || return 1
    [ "$identity" = "$(sd_primary_identity)" ] &&
        [ "$stamp" = "$(slj_stat -c '%u %a %h %s %d %i %Y %Z' "$config")" ] &&
        sd_config_declares_forwarding 1 "$config" || return 1
    printf '%s %s %s\n' "$identity" "$stamp" "${digest%% *}"
}

slr_hup() {
    local pid=${1%% *}
    sd_pid "$pid" && [ "$pid" -gt 1 ] && [ "$(slr_frontend)" = "$1" ] && kill -HUP "$pid"
}
