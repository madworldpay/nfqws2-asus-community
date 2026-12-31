# NFQWS2 COMMUNITY · Build 163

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

[Build rating](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/BUILD163.en.md#feedback) · Both ratings now work in password-free panels. Problem reports can include a comment. Fixed a 503 error when submitting a vote on ASUS routers where /opt is a firmware symlink.


## Fixes

[Update progress](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/BUILD163.en.md#updates) · If the panel temporarily disconnects, the dialog keeps the last confirmed step and shows the wait time. An upgrade from 162 still uses the old dialog. If it stays at 57%, do not start a second update.

[DPI Detector update](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/BUILD163.en.md#detector) · The panel offers to update a managed alpha.21 installation. It verifies the new file and starts alpha.22 to check its version before switching. An interrupted download leaves the existing copy in place.

[Catalog](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/BUILD163.en.md#catalog) · 254 strategies and 628 individual rules. Each author has zero additions and zero updates since Build 162.

## Update options

- [Update in the panel](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/PACKAGE-UPDATES.en.md#panel-update)
- [Install manually](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/PACKAGE-UPDATES.en.md#scp)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
