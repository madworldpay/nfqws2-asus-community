# NFQWS2 COMMUNITY · Build 160

## Install or update with one command

Paste the whole block into the router’s SSH shell. Set up Entware first on ASUS, Keenetic and Netcraze. Use external ext4 USB storage on Keenetic and Netcraze and enable OPKG → Kernel modules for Netfilter in the router's own settings. OpenWrt uses its native package manager.

```sh
(
  umask 077
  nfqws_dir=/tmp/nfqws2-install.$$
  mkdir "$nfqws_dir" || exit 1
  trap 'rm -rf "$nfqws_dir"' 0
  nfqws_url=https://raw.githubusercontent.com/madworldpay/nfqws2-asus-community/main/install.sh
  if [ -x /opt/bin/opkg ]; then
    PATH=/opt/bin:$PATH
    if ! command -v curl >/dev/null && ! command -v uclient-fetch >/dev/null; then
      /opt/bin/opkg update && /opt/bin/opkg install curl ca-bundle || exit 1
    fi
  fi
  { curl -fL --proto '=https' --proto-redir '=https' --connect-timeout 10 --max-time 60 "$nfqws_url" -o "$nfqws_dir/install.sh" ||
    uclient-fetch -T 20 -O "$nfqws_dir/install.sh" "$nfqws_url"; } &&
  sh "$nfqws_dir/install.sh"
)
```

## What’s new

**Build 160 · 254 strategies and 628 individual rules.**

[October 20 – December 30](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.en.md#overview) · Five platform packages, on-router strategy selection and DNS diagnostics. We plan to add more strategies in 2027.

- [Video check](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.en.md#playback) — see when transfers to a device pause and resume over two minutes.
- [Build feedback](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.en.md#feedback) — rate the installed version or report a problem.
- [Frank and the tree](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.en.md#sidebar) — the lights show the service is running. The star signals an update.
- [DPI Detector 5.0.0-alpha.22](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.en.md#detector) — retries a DNS query if the first reply is lost.

Catalog since Build 159 · 0 additions and 0 updates per author. No removals.

## Update options

- [Update in the panel](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/PACKAGE-UPDATES.en.md#panel-update)
- [Install manually](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/PACKAGE-UPDATES.en.md#scp)

[New Year message from the author (in Russian)](https://t.me/nfqws2AsusCommunityChat/4/1940)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
