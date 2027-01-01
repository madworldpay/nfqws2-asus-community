<a id="nfqws2-asus-community"></a>

# NFQWS2 COMMUNITY

[Русский](README.md) · [Telegram community chat](https://t.me/nfqws2AsusCommunityChat) · [All guides](#project-guides) · [Support the project](#project-support)

<img align="right" width="120" src="images/nfqws2-asus-community.png" alt="NFQWS2 COMMUNITY">

**DPI bypass on your home router.** Use one web panel to choose a strategy for your ISP, give your TV and phone different settings, and check DNS and video delivery. NFQWS2 runs on the router without a VPN tunnel.

[![Latest release](https://img.shields.io/github/v/release/madworldpay/nfqws2-asus-community?label=release)](https://github.com/madworldpay/nfqws2-asus-community/releases/latest)
[![GitHub Stars](https://img.shields.io/github/stars/madworldpay/nfqws2-asus-community?style=flat&logo=github)](https://github.com/madworldpay/nfqws2-asus-community/stargazers)
[![License: MIT](https://img.shields.io/badge/license-MIT-orange)](LICENSE)

**[Install via SSH](#install-command)** · [Update in the panel](PACKAGE-UPDATES.en.md#panel-update) · [Downloads](DOWNLOADS.en.md) · [Screenshots](SCREENSHOTS.en.md#build160) · [Troubleshooting](DIAGNOSTICS.en.md#report-158)

<br clear="all">

## Build 164 highlights

**ASUS RT-AX86U Pro** with Asuswrt-Merlin is now supported. The firmware identifies it as `RT-AX86U_PRO`. For Entware `aarch64-3.10`, choose **ASUS AArch64**. We [tested the upgrade from 162 to a preview of 164](COMPATIBILITY.en.md#rt-ax86u-pro) on this model. [Release details](BUILD164.en.md#asus).

- The [strategy picker](BUILD164.en.md#updates) keeps your Auto, List or All setting. The panel shows the active mode after a strategy change. If the online catalog is outdated or unavailable, the picker [uses bundled profiles](BUILD164.en.md#profiles).
- [Import](BUILD164.en.md#import) removes duplicate references to a list within a rule and keeps references that serve different purposes. If your configuration already contains duplicates, back it up and import the strategy again.
- In [DPI Detector](BUILD164.en.md#detector), you can now scroll to saved reports even in a small browser window.

[Build 164 overview](BUILD164.en.md#overview) · [Catalog changes](BUILD164.en.md#catalog) · [GitHub release](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build164) · [Release history](CHANGELOG.md#build164)

<a id="routers"></a>

## Build 164 compatibility

For a first installation on Keenetic or Netcraze, use the [SSH command](#install-command). The two archives below upgrade Build 163.

| Router or platform | Architecture | Download |
| --- | --- | --- |
| [**ASUS RT-AX86U Pro**](COMPATIBILITY.en.md#rt-ax86u-pro) | `aarch64-3.10` | [ASUS AArch64 · IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_aarch64-3.10.ipk) |
| ASUS ROG Rapture GT-BE19000AI | `aarch64-3.10` | [ASUS AArch64 · IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_aarch64-3.10.ipk) |
| [ASUS RT-AC87U](COMPATIBILITY.en.md#rt-ac87u) | `armv7-2.6` | [ASUS ARMv7 · IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_armv7.ipk) |
| [OpenWrt 25.12](OPENWRT.en.md) | `aarch64_cortex-a53` | [OpenWrt · APK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-native_1.3.2-r164_aarch64_cortex-a53.apk) |
| [Netcraze Ultra NC-1812](COMPATIBILITY.en.md#keenetic) | `aarch64-3.10` | [Archive · 163 → 164](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-keenetic-netcraze-build164-offline_aarch64-3.10.tar.gz) |
| [Keenetic Extra KN-1711](COMPATIBILITY.en.md#keenetic) | `mipsel-3.4` | [Archive · 163 → 164](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-keenetic-netcraze-build164-offline_mipsel-3.4.tar.gz) |

For other models, [check the firmware and architecture](COMPATIBILITY.en.md). The ASUS ARMv7 package also supports Entware `armv7-3.2`. ASUS and Netcraze can share an architecture but need different packages.

**[How to choose a package](DOWNLOADS.en.md)** · [Hardware and lab results](COMPATIBILITY.en.md#build164-checks) · [Upgrade and rollback tests](CANDIDATE.en.md#checks)

## Quick start

<a id="install-command"></a>

### Install or update with one command

- **ASUS** — [set up Entware](INSTALL.en.md#asus-entware) first.
- **Keenetic and Netcraze** — install Entware on an external ext4 USB drive and enable OPKG → Kernel modules for Netfilter in the router’s own settings. [Guide](INSTALL.en.md#keenetic).
- **OpenWrt 25.12** · the native APK for `aarch64_cortex-a53` works without Entware. [Check your platform](OPENWRT.en.md).

Paste the entire block into the router’s SSH shell. The installer detects the platform and selects the package.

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

For [first sign-in](QUICKSTART.en.md#first-login), open the address printed by the installer. On Keenetic and Netcraze, use the **Entware** administrator account.

### Already installed?

In the panel, select **Check for updates → Prepare package → Install update**. Sign back in and check the Build number in the header. If the dialog timed out, check the last operation before trying again.

On ASUS and OpenWrt with panel 158 or later, you can update in per-device mode. When upgrading from 156, [follow the prompt in the older panel](PACKAGE-UPDATES.en.md#device-mode).

**[Panel offline during an update or stuck at 57%?](PACKAGE-UPDATES.en.md#panel-reconnect)** Keep the tab open and wait a few minutes. Do not start a second installation. If the panel responds but shows an old screen, reload without the cache. Check the last operation before running the installer again.

Use the command above if the panel was already unavailable and no installation is running. [Update guide](PACKAGE-UPDATES.en.md#panel-update) · [Manual installation](PACKAGE-UPDATES.en.md#manual-install) · [SCP / WinSCP](PACKAGE-UPDATES.en.md#scp).

<a id="inside-the-panel"></a>

## Getting started with the panel

1. Open the address printed by the installer. On Keenetic and Netcraze the path ends in `/nfqws-community/`.
2. Follow the panel's getting-started steps, open the strategy catalog and choose a suitable strategy.
3. Save your changes, start NFQWS2 and check the sites you use on your phone, computer or TV.

[Using the panel](USAGE.en.md) · [All screenshots](SCREENSHOTS.en.md)

<a id="panel-capabilities"></a>

## Features

### Active strategy and automation

The strategy name in the header helps you find the current preset in Import. The new Automation section lets you choose a reserve VPN, schedule checks and enable automatic application of verified improvements.

[Active strategy](docs/STRATEGY-AUTOMATION.en.md#active-strategy) · [Navigation](docs/STRATEGY-AUTOMATION.en.md#navigation) · [Reserve VPN](docs/STRATEGY-AUTOMATION.en.md#reserve-vpn) · [Automatic check](docs/STRATEGY-AUTOMATION.en.md#automatic-check) · [Auto-apply](docs/STRATEGY-AUTOMATION.en.md#auto-apply)

### 254 ready-made strategies

The package includes general and ISP-specific strategies, including Zemidala, Flowseal, nfqws-menu and Zapret2 Magisk presets. Once installed, the catalog works offline. [The separate library contains 679 rules](BUILD164.en.md#catalog).

Open **Import strategies → Strategies**, find a suitable strategy, select **Apply**, then start or restart NFQWS2. You can restore the stock strategy in the panel settings.

[Strategy catalog](PRESETS.en.md) · [How to choose and apply a strategy](IMPORT.en.md#zapret2)

### Strategy picker (beta)

Find a strategy that works with your connection. The built-in generator assembles new variants from compatible combinations. You can also ask the router to compare ready-made strategies. Install DPI Detector from the panel if it is not already installed.

1. Open **Strategy picker (beta)** and choose to compare ready-made strategies or create a new strategy.
2. Select the services you need, start the picker and let all checks finish.
3. Choose a result, test video playback or the features you need, and give the player time to buffer.
4. Apply or save a working strategy. You can also use promising results for another round.

The picker restores the starting strategy when it finishes. You choose which result to keep.

The generator uses two runs by default. When YouTube is selected, it also checks the API and a video delivery server for your connection. [How to check YouTube](docs/LOCAL-STRATEGY-PICKER.en.md#youtube-check) · [Number of runs](docs/LOCAL-STRATEGY-PICKER.en.md#search-runs) · [Keeping the picker open](docs/LOCAL-STRATEGY-PICKER.en.md#picker-continuity).

### Orchestrator (beta)

Helps when selected sites fail repeatedly. Apply your main strategy, and the orchestrator can try other ready-made chains for new connections and remember successful ones.

1. Open **Orchestrator (beta)**.
2. Under **Edit sites and strategies**, choose the sites. Start with automatic candidate selection.
3. Select **Start** and use your sites as usual. The orchestrator keeps running in the background. Select **Stop** to restore your main strategy.

The picker and orchestrator are included in all five Build 164 packages in the compatibility table. Both are experimental, and results depend on the ISP and device. [Detailed guide](docs/LOCAL-STRATEGY-PICKER.en.md).

The orchestrator can use continued transfer on long video connections as additional evidence, where the router supports it. [Video playback checks](docs/LOCAL-STRATEGY-PICKER.en.md#media-delivery). The [two-minute check](BUILD160.en.md#playback) shows whether data reached the device. Only the player knows how much playable video remains in its buffer.

| Strategy picker · 156 screenshot | Orchestrator · 156 screenshot (Russian UI) |
| --- | --- |
| [![Picker settings](images/screenshots/build156-picker-en.png)](images/screenshots/build156-picker-en.png) | [![Orchestrator settings](images/screenshots/build156-orchestrator-ru.png)](images/screenshots/build156-orchestrator-ru.png) |

### SmartDNS

Choose DNS servers for selected sites and for other queries, including encrypted DNS (DoH and DoT). This helps obtain the addresses you need and use DNS together with NFQWS2.

1. Open **SmartDNS**, add servers and create a DNS category for the sites you need.
2. Check the DNS answers, add a backup server if needed, and enable SmartDNS.
3. On supported routers, link the DNS group to the strategy. New addresses are added automatically, and expired addresses are removed.

SmartDNS is optional. ASUS and OpenWrt provide a DNS setup wizard. On Keenetic and Netcraze with Entware, select SmartDNS in the router's DNS settings separately. [Setup, verification and restoring your previous DNS](SMARTDNS.en.md).

### Assign a strategy to a device

For example, you can choose separate strategies for your TV, computer or phone. Available on ASUS with Entware and OpenWrt.

1. In **Devices**, find your device by name, IP or MAC.
2. Choose a strategy or select **Shared strategy** to return to the main settings.
3. Select **Apply**. The NFQWS2 start and restart buttons also save and activate your choice.

[Device profiles and limits](docs/DEVICE-PROFILES.en.md)

### Import and export

Transfer your strategy between ASUS, OpenWrt, Keenetic and Netcraze in one JSON file. It includes lists, explicit address exclusions and the strategy's required resources.

- On the source router, save your changes and select **Export to file**.
- On the other router, open **Import strategies → From file**, choose the JSON, select **Apply** and restart NFQWS2.
- SmartDNS can be transferred if needed. Select **Include SmartDNS settings** when exporting and **Import SmartDNS as a draft** when importing. Connect the DNS profile separately when ready.

[Strategy transfer guide](IMPORT.en.md)

### DPI Detector

Check site accessibility and DNS on your own connection. The **DPI Detector** button opens the original diagnostic terminal and a separate service check. Download TXT results for comparing strategies.

[How to run checks and read the results](DPI-DETECTOR.en.md)

### Unavailable IPs on ASUS

A service may have several IPs. An unresponsive one can leave the app waiting. After two failures within a minute the router checks the address itself. A confirmed failure excludes it for 24 hours. A second confirmation within 30 days extends that to 7 days. Three successful checks in a row bring it back earlier. A service with only one IP has no alternative address.

This optional ASUS feature applies to selected devices. Plain UDP DNS answers drop an address only if another one is available. DNS over TCP, DoH and DoT are unchanged.

### Service restart

Next to Restart, open **Scheduled restart** to restart a running NFQWS2 service on a schedule. The router stays on. **Restart NFQWS2 after a crash** allows up to three attempts. A service you stopped manually stays off.

<a id="telegram-proxy-guide"></a>

### Telegram proxy

On ASUS, Keenetic and Netcraze with Entware, sign in as an administrator. Open **Telegram proxy → Without Docker → Entware**. Choose an unused TCP port of 1024 or higher and select **Install on this router**. When Telegram replies, follow the connection link. [Keep the port when updating](CANDIDATE.en.md#mtproto) · [Setup screen](SCREENSHOTS.en.md#telegram).

<details>
<summary>Detailed MTProto installation</summary>

Run the command on the selected device. For Portainer choose **Docker → Portainer**, then **Stacks → Add stack → Web editor → Deploy the stack**; choose **Docker → Terminal** for the script. For a manual installation without Docker, use a free TCP port from 1024–65535 and run as root: ASUS, Keenetic and Netcraze require Entware, while Linux requires systemd, Python 3.8+ and python3-venv. The installer does not open the firewall; configure port access separately. A link using the router’s local IP works within its network; CGNAT prevents direct incoming access through the provider’s address without an additional solution.

Keep the connection link private. Use **Update** for a proxy managed by the panel. Keep a separate copy of the generated script for a manual installation. Test sending messages and loading media in Telegram.

</details>

<a id="project-guides"></a>

## Documentation

[Project milestones](BUILD160.en.md#overview) · [Check DNS](DPI-DETECTOR.en.md#dns-results) · [Find a strategy](docs/LOCAL-STRATEGY-PICKER.en.md)

| Task | Guide |
| --- | --- |
| Install or remove | [Quick start](QUICKSTART.en.md) · [Installation and removal](INSTALL.en.md) |
| Download a package and install manually | [Packages](DOWNLOADS.en.md) · [Manual installation](MANUAL-INSTALL.en.md) |
| Configure the application and devices | [Using the panel](USAGE.en.md) · [Device profiles](docs/DEVICE-PROFILES.en.md) |
| Configure automation and reserve VPN | [Active strategy and automation](docs/STRATEGY-AUTOMATION.en.md) |
| Find or transfer a strategy | [Strategy catalog](PRESETS.en.md) · [Strategy tools](docs/LOCAL-STRATEGY-PICKER.en.md) · [Import and export](IMPORT.en.md) |
| Configure DNS | [SmartDNS](SMARTDNS.en.md) |
| Update the application | [Updates](PACKAGE-UPDATES.en.md) |
| Install a Telegram proxy | [Entware installation and updates](CANDIDATE.en.md#mtproto) · [Panel view](SCREENSHOTS.en.md#telegram) |
| Troubleshoot a problem | [Diagnostics](DIAGNOSTICS.en.md) · [DPI Detector](DPI-DETECTOR.en.md) |
| Check compatibility | [ASUS / Entware](COMPATIBILITY.en.md) · [Keenetic and Netcraze](COMPATIBILITY.en.md#keenetic) · [OpenWrt](OPENWRT.en.md) |
| Check an update and recover settings | [Test coverage](CANDIDATE.en.md#checks) · [Update with device profiles](PACKAGE-UPDATES.en.md#device-mode) · [Error codes](CANDIDATE.en.md#diagnostics) |
| See the interface and release history | [Screenshots](SCREENSHOTS.en.md) · [Changelog](CHANGELOG.md) · [Release notes](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build164) |
| Help the project | [Contributing](CONTRIBUTING.en.md) |

Discuss settings with other users in the [community chat](https://t.me/nfqws2AsusCommunityChat). For bug reports, use [GitHub Issues](https://github.com/madworldpay/nfqws2-asus-community/issues). [Message Frank](https://t.me/Profy13).

<a id="project-support"></a>

## Support the project

If you would like to support NFQWS2 COMMUNITY development, any contribution is welcome.
Donations help pay for AI tokens used in development, and your support motivates
me to keep releasing updates. Thank you for using the project!

[![YooMoney](https://img.shields.io/badge/YooMoney-4100119670967911-8B3FFD)](https://yoomoney.ru/to/4100119670967911)
[![Boosty · support](https://img.shields.io/badge/Boosty-support-F15F2C)](https://boosty.to/madworldpay/donate)
[![CloudTips](https://img.shields.io/badge/CloudTips-2F65F8)](https://pay.cloudtips.ru/p/0fc92e97)
[![Crypto wallets](https://img.shields.io/badge/Crypto%20wallets-6D5BD0)](#crypto-wallets)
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
- [SmartDNS — pymumu](https://github.com/smartdns/smartdns) — the DNS resolver.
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

[Русский](README.md)
