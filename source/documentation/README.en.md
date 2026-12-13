<a id="nfqws2-asus-community"></a>

See the [installation guide](INSTALL.en.md) and [release notes](release-notes.en.md) for Build 128. Older screenshots and release links below are from Build 114.


# NFQWS2 COMMUNITY

[Русский](README.md)

[Latest release](https://github.com/madworldpay/nfqws2-asus-community/releases/latest) · [Choose a package](DOWNLOADS.en.md) · [Guides](#project-guides) · [Telegram chat](https://t.me/nfqws2AsusCommunityChat) · [Donate](#project-support)

<details>
<summary>All project links</summary>

**Install** · [Choose a package](DOWNLOADS.en.md) · [Quick start](QUICKSTART.en.md) · [ASUS / Entware](INSTALL.en.md#asus-entware) · [Keenetic and Netcraze](INSTALL.en.md#keenetic) · [OpenWrt](OPENWRT.en.md) · [Changelog](CHANGELOG.md)

**Panel** · [Import](IMPORT.en.md) · [Strategies](PRESETS.en.md) · [Device profiles](docs/DEVICE-PROFILES.en.md) · [Strategy selection (beta)](docs/LOCAL-STRATEGY-PICKER.en.md) · [SmartDNS](SMARTDNS.en.md) · [MTProto](#telegram-proxy-guide) · [DPI Detector](DPI-DETECTOR.en.md)

**Guides** · [Compatibility](COMPATIBILITY.en.md) · [Updates](PACKAGE-UPDATES.en.md) · [Troubleshooting](DIAGNOSTICS.en.md) · [Screenshots](SCREENSHOTS.en.md#build114)

**Contact** · [Message Frank](https://t.me/Profy13) · [Report an issue](https://github.com/madworldpay/nfqws2-asus-community/issues)

**Donate** · [YooMoney](https://yoomoney.ru/to/4100119670967911) · [Boosty](https://boosty.to/madworldpay/donate) · [TRON (USDT)](#wallet-tron) · [Ethereum](#wallet-ethereum) · [Solana](#wallet-solana) · [Bitcoin](#wallet-bitcoin)

</details>

![NFQWS2 COMMUNITY](images/nfqws2-asus-community.png)

[![Latest release](https://img.shields.io/github/v/release/madworldpay/nfqws2-asus-community?label=release)](https://github.com/madworldpay/nfqws2-asus-community/releases/latest)
[![GitHub Stars](https://img.shields.io/github/stars/madworldpay/nfqws2-asus-community?style=flat&logo=github)](https://github.com/madworldpay/nfqws2-asus-community/stargazers)
[![License: MIT](https://img.shields.io/badge/license-MIT-orange)](LICENSE)
[![YooMoney](https://img.shields.io/badge/YooMoney-4100119670967911-8B3FFD)](https://yoomoney.ru/to/4100119670967911)
[![Boosty · support](https://img.shields.io/badge/Boosty-support-F15F2C)](https://boosty.to/madworldpay/donate)
[![CloudTips](https://img.shields.io/badge/CloudTips-2F65F8)](https://pay.cloudtips.ru/p/0fc92e97)
[![Crypto wallets](https://img.shields.io/badge/Crypto%20wallets-6D5BD0)](#crypto-wallets)

NFQWS2 COMMUNITY is a router web panel for ASUSWRT-Merlin, OpenWrt, Keenetic and Netcraze. It uses Entware on ASUS, Keenetic and Netcraze and native packages on OpenWrt. NFQWS2 processes traffic directly on the router without a VPN tunnel.

## What you get

| Feature | What you can do |
| --- | --- |
| [Import strategies](IMPORT.en.md) | Find ready-made presets from Zapret2 Magisk, Zemidala, Flowseal and nfqws-menu, or look up a provider profile. Search by name, author or note. Import your own JSON or Keenetic config. Preview settings and resources before applying them. |
| [Profiles by device](docs/DEVICE-PROFILES.en.md) | On ASUS with Entware and on OpenWrt, use a shared strategy or assign different profiles to phones, TV boxes and PCs. |
| [Strategy selection (beta)](docs/LOCAL-STRATEGY-PICKER.en.md) | Run several rounds, compare numbered results and refine selected strategies. |
| [SmartDNS](SMARTDNS.en.md) | Configure DNS for specific domains using the wizard on ASUS with Entware and on OpenWrt. On ARM64 Keenetic and Netcraze, the panel starts a local resolver that you select in the router DNS settings. |
| [DPI Detector](DPI-DETECTOR.en.md) | Check service availability before and after a change and download TXT reports. |
| [Telegram proxy](#telegram-proxy-guide) | Set up MTProto on ASUS with Entware, Linux or Docker. |

## Quick start

### ASUSWRT-Merlin / Entware

**If Entware is already working in `/opt`, continue with the installation command.**
On a fresh ASUSWRT-Merlin installation, prepare Entware first:

1. Connect a USB drive with a Linux filesystem — normally ext4; ext2/ext3 also work. Save any files you need before formatting the drive.
2. Enable SSH for the local network under **Administration → System**, then connect to the router using your ASUS administrator account.
3. Run `amtm` over SSH, choose `ep` and wait for Entware installation to finish.
4. Press `e`, then Enter, to leave `amtm` and return to the same SSH shell. Check Entware with `/opt/bin/opkg print-architecture`.

<a id="install-command"></a>

### Install with one command

Paste this block into the router’s SSH shell. The same command selects the package for ASUS with Entware, Keenetic or Netcraze with Entware, and native OpenWrt.

On Keenetic or Netcraze, enable the OPKG component, select the Entware drive and wait for Entware to finish installing. Open the Entware SSH shell as `root`. The installer checks the firmware and Entware architecture, installs the matching panel and engine, and prints the panel address. The panel uses the stock NFQWS2 service.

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

**If you need to install ASUS manually:** download the IPK for your architecture and transfer it using WinSCP/SCP
or the USB drive's Samba share. [Manual installation with File Explorer examples](MANUAL-INSTALL.en.md).

**Already have an older ASUS build?** Use the same SSH command to update. [What to do if the panel stops while checking settings](PACKAGE-UPDATES.en.md#installer-recovery).

### OpenWrt

Use the same command over SSH as `root`. The installer selects the native package for your firmware and architecture. [OpenWrt installation guide](OPENWRT.en.md).

### After installation

1. Open the panel address printed by the installer. On Keenetic and Netcraze, use `http://<router-address>:90/nfqws-community/`.
2. Select **Getting started** and choose the devices to process. On ASUS, follow the ARK check if it appears. [Setup guide](USAGE.en.md).
3. Open **Import strategies → Strategies**, choose a profile, and click **Apply**. Use **Start** or **Restart** separately. You can connect a SmartDNS profile on supported devices. [Import guide](IMPORT.en.md) · [SmartDNS guide](SMARTDNS.en.md).
4. Check the service on the device you use. For video, test playback and seeking. For voice, test a call. [Detector guide](DPI-DETECTOR.en.md).

On ASUS and OpenWrt, processing starts off on a fresh install. On Keenetic and Netcraze the panel connects to the existing NFQWS2 service.

On ASUS, sign in with the router administrator account. If the panel cannot read the ASUS system accounts, the initial fallback login is `root` with password `asus`. A separate panel password, if already set, is preserved on update.

<a id="inside-the-panel"></a>

## What the panel looks like

[![NFQWS2 Build 114 settings on ASUS in dark mode](images/screenshots/build114-panel-dark-en.png)](SCREENSHOTS.en.md#build114)

On wide screens, the sidebar contains the sections, build version and help. On narrow or short screens, sections use horizontal tabs. The bottom panel starts collapsed.

[Build 114 light mode and lists](SCREENSHOTS.en.md#build114) · [Mobile layouts and earlier builds](SCREENSHOTS.en.md#build99).

<a id="panel-capabilities"></a>

## Configuring traffic and devices

| Setting | Options |
| --- | --- |
| Which sites | **List** uses your domain list. **Auto** also learns domains on failed connections. **All** processes matching traffic except exclusions. |
| Which devices | All devices, only selected devices, or all except selected devices. On ASUS with Entware and on OpenWrt, use **Devices** to assign different strategies. |

The selected strategy sets the ports and protocols. Auto adds domains to a list. Use **Strategy selection (beta)** to search for a suitable strategy. [Panel settings](USAGE.en.md) · [Device profiles](docs/DEVICE-PROFILES.en.md).

### Compatibility and troubleshooting

A working profile depends on the network and service. On ASUS, ARK can prevent packets from reaching NFQWS2. On OpenWrt, check flow offloading. Verify the firmware, package architecture and kernel support for your router. [Compatibility](COMPATIBILITY.en.md) · [Diagnostics](DIAGNOSTICS.en.md).

### Service restart

Use **↻** to restart NFQWS2 or **⏱** to choose 4, 12, 24 hours or a custom interval from 1 to 168 hours. This can help devices with limited RAM. The timer restarts only a running service. **Recover the service** permits up to three recovery attempts after a crash, with 1, 5 and 15-minute delays; a manual start is then required. Both features default to off, and a manually stopped service stays stopped. OpenWrt requires a running system cron service.

### Unavailable IPs on ASUS

The **Unavailable IPs** tab helps reduce stalls when a service provides several addresses and some are unreachable. After independent confirmation, an address is excluded for **24 hours**, or **7 days** after a repeat incident. A single timeout or QUIC failure is insufficient. The feature defaults to on; **Remember unavailable addresses** lets you turn it off.

When an ordinary UDP DNS answer contains working alternatives, the unavailable address is removed. New TCP/UDP connections to its port **443** fail promptly. The list shows remaining time and check results, with actions to recheck, remove an entry or clear the list. Automatic checks restore an address after three successful checks, checking each IP no more often than every 15 minutes in rotation. A manual recheck queues a check. The list is stored in `/opt/etc/nfqws2/ip-health/bans.json`; use the panel to view or clear it.

Excluded devices are unaffected. Restrictions stop taking effect when the worker stops. **TCP DNS, DoH and DoT are not filtered; simultaneous multiple WAN connections are unsupported.** This feature is not yet available on native OpenWrt. A suitable NFQWS2 strategy is still needed.

<a id="telegram-proxy-guide"></a>

### Telegram proxy

On an ASUS router with Entware, sign in to the panel with an administrator password, open **MTProto for Telegram** and choose **Install on this router**. The panel offers a connection link once Telegram replies through the new proxy. A separate Linux server can use the downloadable script. For Docker, choose the terminal command or the Portainer stack. Access from outside your home requires an externally reachable address and port.

Run the command on the selected device. For Portainer choose **Docker → Portainer**, then **Stacks → Add stack → Web editor → Deploy the stack**; choose **Docker → Terminal** for the script. Without Docker, use a free TCP port from 1024–65535 and run as root: ASUS requires Entware, while Linux requires systemd, Python 3.8+ and python3-venv. The installer does not open the firewall; configure port access separately. A link using the router’s local IP works within its network; CGNAT prevents direct incoming access through the provider’s address without an additional solution.

Save the link and configuration before closing the dialog: the panel does not retain the generated key. **Another secret** changes only the proposed installation text. Use the displayed diagnostic command for an installed proxy, and test messages and media in Telegram after installation.

## Updating and getting help

Use **Check for updates** in the panel. If that path is unavailable, run the current installer over SSH or follow the manual package guide. Each release provides checksums and source archives. [Panel update, manual installation and SCP/WinSCP](PACKAGE-UPDATES.en.md).

Keenetic and Netcraze routers on the published Build 112 can update to Build 114 without internet access on the router. [Offline archive for all three Entware architectures](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build114/nfqws2-keenetic-netcraze-build114-offline.tar.gz) · [Manual installation](PACKAGE-UPDATES.en.md#manual-install).

To share a strategy or diagnostic report, open **Export / share**. Review the selected files before downloading a copy or sending it to the project. [Export guide](IMPORT.en.md).

For help, include the router platform, what you tried and the exact error. On supported ASUS and OpenWrt installations, the **Technical channel** provides temporary administrator access for agreed diagnostics. [Telegram community](https://t.me/nfqws2AsusCommunityChat) · [GitHub issues](https://github.com/madworldpay/nfqws2-asus-community/issues) · [Diagnostics](DIAGNOSTICS.en.md).

<a id="project-support"></a>

## Support the project

If you would like to support NFQWS2_ASUS development, any contribution is welcome.
Donations help pay for AI tokens used in development, and your support motivates
me to keep releasing updates. Thank you for using the project!

[![YooMoney](https://img.shields.io/badge/YooMoney-4100119670967911-8B3FFD)](https://yoomoney.ru/to/4100119670967911)
[![Boosty · support](https://img.shields.io/badge/Boosty-support-F15F2C)](https://boosty.to/madworldpay/donate)
· [Message Frank about other ways to donate](https://t.me/Profy13)

<a id="crypto-wallets"></a>

### Crypto wallets

| Network | Asset | Address |
| --- | --- | --- |
| <a id="wallet-tron"></a>TRON · TRC20 | USDT | `TUZf9Ap4Z47FZdmpavtPdqMTsxfSD2cELA` |
| <a id="wallet-ethereum"></a>Ethereum | ETH · USDT / USDC (ERC20) | `0xb2acf70b01394617e52e5d1e0b25256429fcb4da` |
| <a id="wallet-solana"></a>Solana | SOL · USDC | `92AfAH7YfobQC4RTDv1pSQY6og9DVDKhqcAWZ4RM6XsF` |
| <a id="wallet-bitcoin"></a>Bitcoin | BTC | `1C1VXdi5JaEiHYJaTPWXcHwxwxok1dBJwn` |

Use the network shown next to each address.

Feedback, working strategies and helping other community members are valuable too.

## Credits

Thanks to the authors of the projects behind this adaptation and its additional features:

- [NFQWS2 Keenetic](https://github.com/nfqws/nfqws2-keenetic) and [WebUI Keenetic](https://github.com/nfqws/nfqws-keenetic-web) — the foundations of the port and web interface.
- [zapret2 — bol-van](https://github.com/bol-van/zapret2) — the nfqws2 engine and Lua bypass mechanisms.
- [Anonym-tsk/zapret2](https://github.com/Anonym-tsk/zapret2/tree/tls-reasm-fastpath) — TLS fastpath changes adapted in the builds.
- [DPI Detector — Runnin4ik](https://github.com/Runnin4ik/dpi-detector) — an independent tool for connectivity and DNS diagnostics.
- [SmartDNS — pymumu](https://github.com/pymumu/smartdns) — the DNS resolver.
- [tg-ws-proxy — Flowseal](https://github.com/Flowseal/tg-ws-proxy) and [LordArrin's Docker build](https://github.com/LordArrin/tg-ws-proxy-docker) — the basis of the Telegram proxy installation.

Our bypass research also draws on materials and tools from
[blockcheckw](https://github.com/rcd27/blockcheckw),
[b4](https://github.com/DanielLavrushin/b4) and
[Flowseal/zapret-discord-youtube](https://github.com/Flowseal/zapret-discord-youtube).
These references do not mean that every feature of those projects is included in this package.

Our ASUS adaptation is distributed under [MIT](LICENSE). Third-party components
retain their licenses and attribution.
[Component attribution and licenses](UPSTREAM.en.md) · [Full notices](THIRD-PARTY-NOTICES.txt).

On supported ASUS and OpenWrt installations, the **Technical channel** at the
bottom of the panel provides temporary router access after prior arrangements
with the Administrator. Paste the link they provide and connect. A panel password is
required. You can disconnect at any time; access ends at expiry or reboot.
The channel lets the Administrator run commands as root. Its expiry is set by the invitation and reconnection does not extend it. Disconnecting ends access; completed configuration changes remain. This does not submit a request for permanent or 24/7 support.

<a id="project-guides"></a>

## Documentation

Start with your task; each guide contains its main steps on the page itself.

| Task | Guide |
| --- | --- |
| Install or remove | [Quick start](QUICKSTART.en.md) · [Installation and removal](INSTALL.en.md) |
| Choose a file for manual installation | [Packages](DOWNLOADS.en.md) · [IPK installation](MANUAL-INSTALL.en.md) |
| Configure the application | [Panel and devices](USAGE.en.md) · [Import and profile sharing](IMPORT.en.md) |
| Choose a ready-made strategy or DNS | [Profile catalog](PRESETS.en.md) · [SmartDNS](SMARTDNS.en.md) |
| Strategy selection (beta) | [Panel workflow and results](docs/LOCAL-STRATEGY-PICKER.en.md) |
| Update the application | [Updates](PACKAGE-UPDATES.en.md) |
| Troubleshoot a problem | [Diagnostics](DIAGNOSTICS.en.md) · [DPI Detector](DPI-DETECTOR.en.md) |
| Check compatibility | [ASUS / Entware](COMPATIBILITY.en.md) · [Keenetic and Netcraze](COMPATIBILITY.en.md#keenetic) · [OpenWrt](OPENWRT.en.md) |
| Share a result | [Contributing](CONTRIBUTING.en.md) |

[Русский](README.md)
