# NFQWS2 COMMUNITY · Build 153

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

- [Active strategy in the header](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.en.md#active-strategy) — select its name to find it in Import or save it to a file.
- [Shared navigation](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.en.md#navigation) — the tabs and top controls remain available while you use tools.
- [Reserve VPN](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.en.md#reserve-vpn) — use an existing connection for confirmed unreachable site addresses.
- [Automatic strategy checks](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.en.md#automatic-check) — schedule checks with an adjustable interval, 30 days by default.
- [Automatically apply improvements](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.en.md#auto-apply) — optional application with verification and rollback.
- [Rostelecom · Far East](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.en.md#catalog-update) — updated provider strategy.
- Bug fixes.

255 strategies in the catalog. Added 0, updated 1 since Build 152 (`nfqws2-asus-community`).

## Update options

- [Panel update](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/PACKAGE-UPDATES.en.md#panel-update)
- [Manual installation](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/PACKAGE-UPDATES.en.md#scp)
- [Choose a package](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/DOWNLOADS.en.md)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
