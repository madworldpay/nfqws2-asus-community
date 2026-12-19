# NFQWS2 COMMUNITY · Build 150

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

## What's new

- **Strategy picker (beta, ASUS AArch64).** Compare ready-made strategies or generate new ones. Select sites, start the check, wait for the results and save your preferred strategy.
- **Orchestrator (beta, ASUS AArch64).** On repeated failures, it tries alternative strategies for a selected site and remembers a working result. Choose sites and start. Stop to return to the main settings.
- **SmartDNS.** Group sites, check DNS servers and add a backup. On supported routers SmartDNS can pass site addresses to NFQWS2 and update them automatically.
- **Strategy transfer.** Export the active strategy, lists, address exclusions and required files to one JSON file. Import it on another router. SmartDNS is optional.
- **Bug fixes.** Service startup, updates and diagnostics improved on different platforms. RT-AC87U with Merlin 384.13_10 uses the ASUS ARMv7 package.

The catalog contains 255 strategies. Since Build 130, 0 strategies have been added and 0 updated, across all authors.

Happy New Year in advance! Thank you to everyone using, testing and supporting the project.

[Strategy tools guide](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/docs/LOCAL-STRATEGY-PICKER.en.md) · [SmartDNS guide](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/SMARTDNS.en.md)

## Update options

- [Panel update](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/PACKAGE-UPDATES.en.md#panel-update)
- [Manual installation](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/PACKAGE-UPDATES.en.md#scp)
- [Choose a package](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/DOWNLOADS.en.md)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
