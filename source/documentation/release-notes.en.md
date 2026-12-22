# NFQWS2 COMMUNITY · Build 156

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

- [YouTube checks](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/docs/LOCAL-STRATEGY-PICKER.en.md#youtube-check) — The API and video delivery server are checked to find strategies better suited to playback.
- [Two passes by default](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/docs/LOCAL-STRATEGY-PICKER.en.md#search-runs) — The second develops promising choices from the first, saving time on repeated searches.
- [Stable strategy search](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/docs/LOCAL-STRATEGY-PICKER.en.md#picker-continuity) — A brief panel connection error no longer interrupts the search, preserving progress.
- [Orchestrator and video](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/docs/LOCAL-STRATEGY-PICKER.en.md#media-delivery) — On compatible routers, tracking video transfers helps avoid premature strategy switches.
- [OpenWrt update fix](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#openwrt-153-update) — Fixed the Build 153 update lock for a more reliable upgrade path.
- [Keenetic and Netcraze update fix](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#keenetic-153-to-156) — Fixed package preparation and orchestrator startup after upgrading, reducing the need for manual recovery.
- Bug fixes.

The catalog contains 255 strategies. Since Build 153, 0 were added and 0 updated across all authors.

## Update options

- [Panel update](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#panel-update)
- [Manual installation](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#scp)
- [Choose a package](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/DOWNLOADS.en.md)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
