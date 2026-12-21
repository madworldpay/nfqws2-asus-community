# NFQWS2 COMMUNITY · Build 152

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

- **Bug fixes.** SmartDNS now displays the current DNS correctly when a profile is active, including after switching ports. Cancelling the strategy generator now allows slow routers to finish restoring the original strategy.

255 strategies in the catalog. Added 0, updated 0 since Build 151 (all authors).

## Update options

- [Panel update](https://github.com/madworldpay/nfqws2-asus-community/blob/build152/PACKAGE-UPDATES.en.md#panel-update)
- [Manual installation](https://github.com/madworldpay/nfqws2-asus-community/blob/build152/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build152/PACKAGE-UPDATES.en.md#scp)
- [Choose a package](https://github.com/madworldpay/nfqws2-asus-community/blob/build152/DOWNLOADS.en.md)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
