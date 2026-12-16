# NFQWS2 Community · Build 130

## Install or update with one command

Paste the whole block into the router’s SSH shell. Set up Entware first on ASUS, Keenetic and Netcraze. Use external ext4 USB storage on Keenetic and Netcraze. OpenWrt uses its native package manager.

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

## What changed and why

- Use **Export to file** to download your saved strategy, lists and required resources in one JSON file. Use **Import strategies → From file → Apply** on the other router.
- SmartDNS is optional. Choose **Include SmartDNS settings** when exporting and **Import SmartDNS as a draft** on the receiving router. The current DNS service keeps running with its existing settings.
- The updater distinguishes an expired check from a failed installation to prevent an unnecessary second attempt. On ASUS, larger file inventories can be verified for rollback. On Keenetic and Netcraze the updater preserves existing configuration sidecars.
- **Sign-in.** Background status checks keep the sign-in form intact, even when entering a password takes more than 30 seconds.
- **ASUS.** ASUS checks NFQUEUE support before starting the service. When the firmware includes a firewall target but lacks the queue backend, the check explains why the service cannot receive packets.
- **Devices.** Pick a TV, phone or another client and assign a strategy. You can browse the catalog first. A single action saves the choice and starts or restarts NFQWS2. Available on ASUS with Entware and OpenWrt.
- **Navigation.** The light theme has softer backgrounds and stronger hover outlines. Unavailable IPs and Event log have swapped places. On phones the side menu groups the actions.
- **Diagnostics.** SmartDNS and other optional features are labelled accordingly. The ARK check hides the inactive internal switch. Unavailable IPs explains why an address was excluded, for how long and when it returns.
- **ASUS updates.** The new installer waits up to 12 seconds if a SmartDNS check holds the update lock. This prevents a brief check from stopping an update before installation. The Build 128 button still runs the older updater. SmartDNS recovery now validates all 23 modules in one pass and checks the forwarding directories together. This reduces CPU load when the panel polls frequently.
- **OpenWrt.** The package lists the tools needed to configure the network. The panel listens locally while the LAN starts and no longer tries to parse an empty response.
- **Components.** The zapret2 1.0.9 engine ships with matching Lua libraries. Keenetic and Netcraze use the 1.5.4 components. New installations include the vendor web panel 3.1.4.

The catalog contains **255 strategies**. Since Build 128, **nfqws2-asus-community** has added **Дом.ру v2** and updated **Ростелеком · Дальний Восток** to revision 5. That is one addition and one update. All other authors have zero additions and updates. Only the descriptions changed for 28 other strategies.

The original DOM.RU profile is still available. The Far East profile includes additional SmartDNS rules for Telegram and WhatsApp. Import preserves your local AUTO list. Individual rules no longer appear in import or search.

When you import a strategy from Build 128, the panel checks references to built-in Lua libraries and uses compatible versions from Build 130. The original JSON and custom scripts stay unchanged.

## Update methods

Build 130 offers five downloads. Choose one file for your firmware and architecture. Other OpenWrt targets and big-endian MIPS Keenetic devices can use [Build 128](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build128).

- [Update in the panel](https://github.com/madworldpay/nfqws2-asus-community/blob/build130/PACKAGE-UPDATES.en.md#panel-update)
- [Install manually](https://github.com/madworldpay/nfqws2-asus-community/blob/build130/PACKAGE-UPDATES.en.md#manual-install)
- [Transfer with SCP or WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build130/PACKAGE-UPDATES.en.md#scp)
- [Choose a download](https://github.com/madworldpay/nfqws2-asus-community/blob/build130/DOWNLOADS.en.md)

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
