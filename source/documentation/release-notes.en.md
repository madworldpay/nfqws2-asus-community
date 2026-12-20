# NFQWS2 COMMUNITY · Build 151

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

- **Strategy picker (beta).** All five packages can now compare ready-made strategies and generate a new one. Install DPI Detector, open Strategy picker, choose sites and start. After checking, save or apply your preferred result.
- **Orchestrator (beta).** Now included in every Build 151 package. Choose sites and start the orchestrator. It keeps running in the background and tries alternative ready-made strategies on repeated failures. Select Stop to restore the main strategy.
- **Bug fixes.** Both features now work with the ASUS ARMv7, OpenWrt, Keenetic and Netcraze integrations. Fixed orchestrator startup on slower ASUS routers and after upgrading older Keenetic and Netcraze releases. Fixed DPI Detector installation on older ASUS ARMv7 routers.

The catalog contains 255 strategies. Since Build 150, 0 were added and 0 updated across all authors.

[Strategy picker and orchestrator guide](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/docs/LOCAL-STRATEGY-PICKER.en.md)

## Update options

- [Panel update](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/PACKAGE-UPDATES.en.md#panel-update)
- [Manual installation](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/PACKAGE-UPDATES.en.md#scp)
- [Choose a package](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/DOWNLOADS.en.md)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
