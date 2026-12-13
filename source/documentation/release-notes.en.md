# NFQWS2 Community · Build 128

## Install or update with one command

Paste this entire block into the router’s SSH shell. The installer selects and verifies the package for ASUS with Entware, OpenWrt, Keenetic or Netcraze. Set up Entware first on ASUS, Keenetic and Netcraze.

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

## What's new

- **Panel layout.** On desktops, the panel keeps its Build 127 layout. On phones, the side menu leaves more room for settings. You can now support the project via CloudTips in the support menu.
- **Strategy import.** Apply a ready-made strategy in one click, then resume browsing with your search and position intact. The panel shows when settings are saved and when the service restarts so you know when to check the result. Upload your own files in the same dialog. Import was fixed for 31 Community strategies on Keenetic and Netcraze so you can apply them directly from the catalog.
- **SmartDNS.** Applying a strategy keeps your chosen DNS profile. On ASUS and OpenWrt, if the panel manages DNS, it restores the previous DNS after three failed checks so the router can resume looking up site addresses. ASUS recovery after a reboot, update or interrupted removal has also been fixed. SmartDNS backups are kept so settings can be restored.
- **Updates and rollback.** The panel shows whether installation succeeded and whether settings were kept. On ASUS, you can restore the previous version from the panel if a rollback copy is available. On ASUS AArch64, you can switch the versions of NFQWS2 and SmartDNS independently when you only need to change one. Fixed two causes of MTProto update failures on ASUS: older Entware lacked a function the updater needed, and some firmware does not expose network namespaces. Updates keep the port, secret and settings so existing connection links stay the same.
- **Router Check.** The NFQWS2 and SmartDNS status, router load and check time are on one screen so you can see which services are running and how recent the information is.
- **Address checks.** Ping works on BusyBox versions that accept only whole-second intervals.
- **Router packages.** OpenWrt 25.12 gets SmartDNS 48.5-r1 across ten architectures, and OpenWrt 24.10 uses 1.2023.43-r1. The Keenetic and Netcraze service has been updated. The installer picks a compatible package so users can install it on their router without identifying its architecture first.
- **Entware on Keenetic and Netcraze.** Use an external USB drive formatted as ext4. Keep using your current drive for routine updates. If the installer reports incompatible permissions on Entware system directories, prepare a separate ext4 USB drive for the migration and keep the old one for rollback. [Keenetic and Netcraze installation guide](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/INSTALL.en.md#keenetic).

## Strategy catalog

The package includes 254 strategies and 683 individual rules. Compared with Build 114, 7 Zemidala strategies were added, 0 were updated and 0 were removed. The new strategies are bundled so you can select them even when GitHub is unreachable. Thanks to Zemidala for the strategies!

## Other ways to install or update

- [Update from Build 114 using the panel’s standard Update button](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/PACKAGE-UPDATES.en.md#panel-update). On Keenetic and Netcraze, follow the guide to prepare the signed packages first.
- [Install the package manually](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/PACKAGE-UPDATES.en.md#manual-install).
- [Transfer the package using SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/PACKAGE-UPDATES.en.md#scp).
- [Choose the package for your router](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/DOWNLOADS.en.md).

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
