# NFQWS2 COMMUNITY · Build 164

## Install or update with one SSH command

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

## Build 164 highlights

[Strategy mode](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.en.md#updates) The picker keeps the selected mode. The panel shows the active mode after a strategy change.

[Duplicate list references](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.en.md#import) Import removes repeated references to the same file in the same role within a rule.

[ASUS RT-AX86U Pro](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.en.md#asus) Fixed model and Stubby DNS detection and the support channel permission check on read-only firmware.

[Picker profiles](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.en.md#profiles) When the remote catalog is older or unavailable, the panel uses bundled profiles.

[DPI Detector](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.en.md#detector) Saved reports are accessible in small browser windows.

[Catalog](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.en.md#catalog) 254 presets. Since Build 163, zapretdiscordyoutube/magisk-zapret2 has 0 additions and 2 updates. Every other author has 0 additions and 0 updates. The separate library has 679 rules, including 51 additions.

If you use an affected game preset, save your edits and [import it again](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.en.md#catalog).

## Update options

- [Update in the panel](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/PACKAGE-UPDATES.en.md#panel-update)
- [Install manually](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/PACKAGE-UPDATES.en.md#scp)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
