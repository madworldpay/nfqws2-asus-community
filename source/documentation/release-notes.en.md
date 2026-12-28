# NFQWS2 COMMUNITY · Build 158

[English guide](https://github.com/madworldpay/nfqws2-asus-community/blob/main/CANDIDATE.en.md) · [Инструкция на русском](https://github.com/madworldpay/nfqws2-asus-community/blob/main/CANDIDATE.md) · [Build 158 screenshots](https://github.com/madworldpay/nfqws2-asus-community/blob/main/SCREENSHOTS.en.md#build158)

**Before upgrading from 156**, back up your settings. If the installed panel requires Common mode, [switch only when prompted](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PACKAGE-UPDATES.en.md#device-mode). We tested the panel update from public Build 156 on four routers. If the dialog times out on Extra, reopen the panel and check the version before retrying. The OpenWrt APK was tested in an isolated ARM64 environment. [Test details](https://github.com/madworldpay/nfqws2-asus-community/blob/main/CANDIDATE.en.md#checks).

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

- [Recover missing rules on Keenetic and Netcraze](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#keenetic-rule-recovery)
- [Keep device profiles during an update](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#devices)
- [Find out what is blocking an import](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#profile-import)
- [Check what the export includes](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#export)
- [Check OpenWrt packages before an update](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#openwrt)
- [Install MTProto on Entware](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#mtproto)
- [Sign in and manage password protection](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#access)
- [Set up SmartDNS](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#dns)
- [Prepare ARK again with a saved backup](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#ark-check)
- [Copy an error code for support](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#diagnostics)
- [Updated provider catalog](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md#catalog)

Import now offers one [Дом.ру v2 strategy](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PRESETS.en.md#provider-strategies) with revised YouTube and Instagram rules. There are 254 strategies. Compared with Build 156, nfqws2-asus-community added 0, updated 1 and removed 1. Other authors’ entries are unchanged.

## Update options

- [Update in the panel](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PACKAGE-UPDATES.en.md#panel-update)
- [Install manually](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PACKAGE-UPDATES.en.md#scp)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
