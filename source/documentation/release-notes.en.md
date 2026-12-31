# NFQWS2 COMMUNITY · Build 162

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

**ASUS · Still seeing 57%?** The NFQWS2 panel goes offline while files are replaced. Wait a few minutes. Avoid rebooting the router or running the installer again. If the panel opens but still shows the old screen, reload without the cache or clear the browser cache. Check the build number and the last operation result. [Step-by-step guide](https://github.com/madworldpay/nfqws2-asus-community/blob/main/PACKAGE-UPDATES.en.md#panel-reconnect)

## Fixes

- **[Device profiles on ASUS](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.en.md#profiles)**<br>
  After a firewall reload, a device could still appear in its group while the group’s strategy stopped working. At startup or during its next check, NFQWS2 rebuilds its own rules if only empty, unreferenced chains remain. It skips chains in use and any chain it cannot identify as its own.

- **[SmartDNS on ASUS](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.en.md#smartdns)**<br>
  SmartDNS could fail to start after a reboot if a configuration file allowed extra write access. For a confirmed profile, the panel checks the owner and compares the contents with the backup. If they match, it saves a copy, removes excess write permissions and checks DNS again. The file contents stay intact.

- **[Profile startup on ASUS and OpenWrt](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.en.md#selection)**<br>
  If the active preset changes during startup, the engine checks the replacement again. A damaged preset will not start. If you were selecting a new preset, reopen it and confirm the current version.

- **[SSH updates](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.en.md#updates)**<br>
  If preparation took longer than 15 seconds, an open panel could mistakenly report an interrupted update. The panel now checks whether the installer is still working. Wait for the first command to finish.

- **[Catalog](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.en.md#catalog)**<br>
  254 strategies and 628 individual rules. Each author has 0 additions and 0 updates since Build 161. You can keep your existing imports.

## Update options

- [Update in the panel](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/PACKAGE-UPDATES.en.md#panel-update)
- [Install manually](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/PACKAGE-UPDATES.en.md#scp)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
