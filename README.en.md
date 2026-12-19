<a id="nfqws2-asus-community"></a>

# NFQWS2 COMMUNITY

[Русский](README.md)

[Latest release](https://github.com/madworldpay/nfqws2-asus-community/releases/latest) · [Choose a package](DOWNLOADS.en.md) · [Guides](#project-guides) · [Telegram chat](https://t.me/nfqws2AsusCommunityChat) · [Donate](#project-support)

<details>
<summary>All project links</summary>

**Install** · [Choose a package](DOWNLOADS.en.md) · [Quick start](QUICKSTART.en.md) · [ASUS / Entware](INSTALL.en.md#asus-entware) · [Keenetic and Netcraze](INSTALL.en.md#keenetic) · [OpenWrt](OPENWRT.en.md) · [Changelog](CHANGELOG.md)

**Panel** · [Import](IMPORT.en.md) · [Strategies](PRESETS.en.md) · [Strategy tools](docs/LOCAL-STRATEGY-PICKER.en.md) · [Device profiles](docs/DEVICE-PROFILES.en.md) · [SmartDNS](SMARTDNS.en.md) · [MTProto](#telegram-proxy-guide) · [DPI Detector](DPI-DETECTOR.en.md)

**Guides** · [Compatibility](COMPATIBILITY.en.md) · [Updates](PACKAGE-UPDATES.en.md) · [Troubleshooting](DIAGNOSTICS.en.md) · [Screenshots](SCREENSHOTS.en.md#build150)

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

## Quick start

<a id="install-command"></a>

### Install or update with one command

Paste the whole block into the router’s SSH shell. Set up Entware first on ASUS, Keenetic and Netcraze. For Keenetic and Netcraze, use an external ext4 USB drive and enable OPKG → Kernel modules for Netfilter in the router’s own settings. OpenWrt uses its native package manager.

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

Build 150 offers five downloads. Choose one file for your firmware and architecture. OpenWrt 24.10, other OpenWrt 25.12 architectures, and big-endian MIPS Keenetic devices can use [Build 128](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build128).

[Manual downloads](DOWNLOADS.en.md) · [Panel update](PACKAGE-UPDATES.en.md#panel-update) · [SCP / WinSCP](PACKAGE-UPDATES.en.md#scp)

<a id="inside-the-panel"></a>

## Build 150 panel

Open the address printed by the installer. On Keenetic and Netcraze the path ends in `/nfqws-community/`. Start with the features you need. SmartDNS is optional.

[![Overview of the Build 130 panel](images/screenshots/build130-overview-light-en.png)](SCREENSHOTS.en.md#build130)

[New Build 150 screenshots](SCREENSHOTS.en.md#build150) · [Mobile screenshots](SCREENSHOTS.en.md#mobile) · [Release notes](source/documentation/release-notes.en.md)

<a id="panel-capabilities"></a>

### Strategy picker (beta)

Let the router check different ways to reach the sites you need. Compare ready-made strategies or ask the panel to create a new one. When the check finishes, save and apply your preferred result.

1. Open **Strategy picker (beta)** and choose the services you want to check.
2. Select **Start** and wait for the results.
3. Choose a result, test video playback or the features you need, and save your strategy.

### Orchestrator (beta)

If a selected site sometimes becomes unavailable, the orchestrator can try other ready-made strategies and remember a working one. This helps when your ISP's network conditions change.

Open **Orchestrator (beta)**, choose sites and select **Start**. Select **Stop** to return to the main settings.

Both features are available in the ASUS AArch64 beta package. [Strategy picker and orchestrator guide](docs/LOCAL-STRATEGY-PICKER.en.md).

### SmartDNS

Create groups of sites and assign suitable DNS servers to them. Check DNS answers, add a backup server and see the addresses returned for each site. On supported routers, SmartDNS can pass those addresses automatically to NFQWS2, reducing the need to update lists manually.

Open **SmartDNS**, add a group of sites and check the settings. Enable SmartDNS and, if needed, configure **Link DNS group to strategy**. [Guide](SMARTDNS.en.md).

### Assign a strategy to a device

1. Open **Devices** on ASUS with Entware or OpenWrt. Search by name, IP or MAC and select a device.
2. Pick a strategy. You can browse the catalog before selecting a device. Repeat for other devices or select **«Общая стратегия»** (Shared strategy) to restore the shared settings.
3. **«Применить»** saves your selection. To activate it immediately, choose **«Перезапустить NFQWS2»** (restart) or **«Запустить NFQWS2»** (start). Either action also saves your selection.

[Device profiles and limits](docs/DEVICE-PROFILES.en.md)

### Import and export

Use **Export to file** to download your saved strategy, lists, address exclusions and required resources in one JSON file. Use **Import strategies → From file → Apply** on the other router. SmartDNS is optional. Choose **Include SmartDNS settings** when exporting and **Import SmartDNS as a draft** on the receiving router. The current DNS service keeps running with its existing settings. [Transfer guide](IMPORT.en.md).

[Import guide](IMPORT.en.md) · [SmartDNS](SMARTDNS.en.md) · [Diagnostics](DIAGNOSTICS.en.md)

### Unavailable IPs on ASUS

A service may have several IPs. An unresponsive one can leave the app waiting. After two failures within a minute the router checks the address itself. A confirmed failure excludes it for 24 hours. A second confirmation within 30 days extends that to 7 days. Three successful checks in a row bring it back earlier. A service with only one IP has no alternative address.

This optional ASUS feature applies to selected devices. Plain UDP DNS answers drop an address only if another one is available. DNS over TCP, DoH and DoT are unchanged.

### Service restart

Next to Restart, open **Scheduled restart** to restart a running NFQWS2 service on a schedule. The router stays on. **Restart NFQWS2 after a crash** allows up to three attempts. A service you stopped manually stays off.

<a id="telegram-proxy-guide"></a>

### Telegram proxy

On an ASUS router with Entware, sign in to the panel with an administrator password, open **MTProto for Telegram** and choose **Install on this router**. The panel offers a connection link once Telegram replies through the new proxy. A separate Linux server can use the downloadable script. For Docker, choose the terminal command or the Portainer stack. Access from outside your home requires an externally reachable address and port.

Run the command on the selected device. For Portainer choose **Docker → Portainer**, then **Stacks → Add stack → Web editor → Deploy the stack**; choose **Docker → Terminal** for the script. Without Docker, use a free TCP port from 1024–65535 and run as root: ASUS requires Entware, while Linux requires systemd, Python 3.8+ and python3-venv. The installer does not open the firewall; configure port access separately. A link using the router’s local IP works within its network; CGNAT prevents direct incoming access through the provider’s address without an additional solution.

Save the link and configuration before closing the dialog: the panel does not retain the generated key. **Another secret** changes only the proposed installation text. Use the displayed diagnostic command for an installed proxy, and test messages and media in Telegram after installation.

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
| Update the application | [Updates](PACKAGE-UPDATES.en.md) |
| Troubleshoot a problem | [Diagnostics](DIAGNOSTICS.en.md) · [DPI Detector](DPI-DETECTOR.en.md) |
| Check compatibility | [ASUS / Entware](COMPATIBILITY.en.md) · [Keenetic and Netcraze](COMPATIBILITY.en.md#keenetic) · [OpenWrt](OPENWRT.en.md) |
| Share a result | [Contributing](CONTRIBUTING.en.md) |

[Русский](README.md)
