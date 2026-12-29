# NFQWS2 COMMUNITY · Build 159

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

- [Resume an update after SmartDNS setup stopped on ASUS](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/SMARTDNS.en.md#dns-recovery)
- [See where a profile uses a file](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/IMPORT.en.md#profile-files)
- [Keenetic and Netcraze installer checks for web package 3.1.5](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/UPSTREAM.en.md#entware-web)

The catalog contains 254 strategies. Compared with Build 158, each author has 0 additions, 0 updates and 0 removals.

[Test coverage](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/CANDIDATE.en.md#checks)

## Update options

- [Update in the panel](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/PACKAGE-UPDATES.en.md#panel-update)
- [Install manually](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/PACKAGE-UPDATES.en.md#scp)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
