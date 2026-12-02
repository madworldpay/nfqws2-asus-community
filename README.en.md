<a id="nfqws2-asus-community"></a>

# NFQWS2 COMMUNITY

[Русский](README.md)

[Build 111 for ASUS, OpenWrt, Keenetic and Netcraze](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build111) · [Choose a package](DOWNLOADS.en.md) · [Guides](#project-guides) · [Telegram chat](https://t.me/nfqws2AsusCommunityChat) · [Donate](#project-support)

<details>
<summary>All project links</summary>

**Install** · [Choose a package](DOWNLOADS.en.md) · [Quick start](QUICKSTART.en.md) · [ASUS / Entware](INSTALL.en.md#asus-entware) · [Keenetic and Netcraze](INSTALL.en.md#keenetic) · [OpenWrt](OPENWRT.en.md) · [Changelog](CHANGELOG.md)

**Panel** · [Import](IMPORT.en.md) · [Strategies](PRESETS.en.md) · [Device profiles](docs/DEVICE-PROFILES.en.md) · [Generator (beta)](docs/LOCAL-STRATEGY-PICKER.en.md) · [SmartDNS](SMARTDNS.en.md) · [MTProto](#telegram-proxy-guide) · [DPI Detector](DPI-DETECTOR.en.md)

**Guides** · [Compatibility](COMPATIBILITY.en.md) · [Updates](PACKAGE-UPDATES.en.md) · [Troubleshooting](DIAGNOSTICS.en.md) · [Screenshots](SCREENSHOTS.en.md#zapret2)

**Contact** · [Message Frank](https://t.me/Profy13) · [Report an issue](https://github.com/madworldpay/nfqws2-asus-community/issues)

**Donate** · [YooMoney](https://yoomoney.ru/to/4100119670967911) · [Boosty](https://boosty.to/madworldpay/donate) · [TRON (USDT)](#wallet-tron) · [Ethereum](#wallet-ethereum) · [Solana](#wallet-solana) · [Bitcoin](#wallet-bitcoin)

</details>

![NFQWS2 COMMUNITY](images/nfqws2-asus-community.png)

[![ASUS build](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2Fmadworldpay%2Fnfqws2-asus-community%2Fmain%2Fupdates%2Fv2%2Fasus-build.json&query=%24.build&label=ASUS&prefix=Build%20&color=79b548)](DOWNLOADS.en.md)
[![GitHub Stars](https://img.shields.io/github/stars/madworldpay/nfqws2-asus-community?style=flat&logo=github)](https://github.com/madworldpay/nfqws2-asus-community/stargazers)
[![License: MIT](https://img.shields.io/badge/license-MIT-orange)](LICENSE)

**Set up access to YouTube, Instagram and Discord without a VPN — directly on your router.**

Open **Import strategies → Strategies** to browse **220 complete strategies**: 133 under **Ready-made strategies** and 87 under **By provider**. The collection includes 98 Zapret2 Magisk presets and 83 Zemidala strategies. Build 111 adds Flowseal’s **YouTube WS** and **YouTube WS2** from 2.0.0-rc2, updates ALT14 and 25 nfqws-menu profiles, and adds `general`. Search by name, author or personal note. Markers beside the scrollbar jump to a source. [How to import](IMPORT.en.md#zapret2).

You can also import your own JSON file or paste NFQWS2 settings from Keenetic. Choose the home devices whose traffic the router should process.

Test video playback, seeking and voice calls separately.

The panel runs on your existing firmware. It uses Entware on ASUS routers running Asuswrt-Merlin and on Keenetic and Netcraze routers. OpenWrt uses native packages.

**Keenetic and Netcraze.** The community panel uses the stock `nfqws2-keenetic` service. On your LAN, open `http://<router-address>:90/nfqws-community/`. The panel and zapret2 1.0.8 engine are available for ARM64, MIPS and MIPSEL. [Installation](INSTALL.en.md#keenetic) · [Package architectures](DOWNLOADS.en.md#keenetic). From Build 110, [stage the signed packages](PACKAGE-UPDATES.en.md#panel-update), then complete both panel update steps.

**Free · RU / EN**

**Strategy generator (beta).** Choose 2–10 runs and compare the numbered results in 1–6 columns, with an automatic layout option. After the router restores the original settings, you can select one strategy to apply or up to five eligible strategies to refine. [How to use the generator](docs/LOCAL-STRATEGY-PICKER.en.md).

**Different strategies for different devices.** Common remains the default. Devices lets you select a separate strategy for an Android TV box, phone or PC, order priorities and review assignments before applying. [Setup guide](docs/DEVICE-PROFILES.en.md) · [real screenshots](SCREENSHOTS.en.md#build99-device-profiles). The device profiles page currently uses Russian labels.

**The built-in DPI Detector helps check the result.** Repeat the same tests before and after changing a strategy, save TXT to your PC or phone and check the actual services. [How to use it](DPI-DETECTOR.en.md) · [large real comparison screenshots](docs/DETECTOR-COMPARISON.en.md).

**SmartDNS alongside XrayUI.** [Check shared DNS hooks and permissions](SMARTDNS.en.md#using-smartdns-with-xrayui) if SmartDNS refuses to connect.

## What you get

| Benefit | How it helps at home |
| --- | --- |
| **Import a complete profile** | A provider profile or general strategy from the signed catalog, your JSON and its declared lists/blobs; review contents and dependencies before applying |
| **Keenetic converter** | Paste NFQWS2 text from Keenetic: paths are adapted and missing files are shown before saving |
| **Preview and undo** | See “before / after” before importing; undo the last import, while a trial DNS connection rolls back without confirmation |
| **Access to services without a VPN** | Find a DPI bypass for YouTube, Instagram, Discord and other services while keeping a direct connection without a VPN tunnel |
| **Browser-based management** | Start, stop, devices, strategies and logs in one panel; everyday setup does not require editing configuration files over SSH |
| **Router-level setup** | Process traffic from your whole home network or only selected devices |
| **Device profiles** | Separate strategies, local discovery, manual IP/MAC and ordered priorities; [guide](docs/DEVICE-PROFILES.en.md) |
| **DNS for specific sites** | SmartDNS assigns separate DoT/DoH servers or fixed IP addresses to sites |
| **Diagnostics and updates in the panel** | Packet and error checks, signed updates; on ASUS, services stop before the backup and installation, then return to their previous state |
| **DPI Detector in the panel** | The original menu with phone controls, TXT downloads and separate Facebook, YouTube and Discord control-URL checks; original Detector support depends on the architecture |
| **Less waiting for unavailable addresses on ASUS** | A confirmed unavailable IP is temporarily excluded, helping applications move to working alternatives when the site provides them |

Compared with installing the engine manually, this package already integrates
**NFQWS2, WebUI, Lua, service management and configuration tools**. Traffic processing
methods come from upstream [NFQWS2 / zapret2](https://github.com/bol-van/zapret2);
this package adds router integration and convenient management.

**SmartDNS and DPI Detector are installed separately using panel buttons**, when needed.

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

**OpenWrt uses the same command above.** Connect over SSH as `root`; Entware is not required.

**Choose a file manually:** [native OpenWrt packages and installation](OPENWRT.en.md#choose-a-package-manually).

The installer detects the platform, selects and verifies its package, preserving settings
during updates. The installer prints the panel address when finished.

**Updating older ASUS and OpenWrt builds.** To install the current release and
receive subsequent updates through the panel, rerun the command for your
platform above once. Settings, lists, login credentials and the chosen service
state are preserved. After the transition, use the panel's usual update buttons.

### After installation

**ASUS panel login:** use your router administrator username and password.
If the panel cannot read the ASUS system credentials, it automatically enables the
fallback login: **username `root`, password `asus`**.
A separate panel password set earlier is preserved during updates; use that password.
Use **Change password** to set your own panel password.

1. Open the panel address shown by the installer and select **Getting started**. On ASUS, follow the panel's ARK check. If ARK is absent, no preparation is needed.
2. Select devices. Import a cloud profile or your own JSON, review the preview and save the selected contents. For NFQWS2 text from Keenetic, use **Import profile → Paste Keenetic strategy**.
3. If needed, connect DNS through the SmartDNS wizard and confirm the result.
4. If traffic processing is off and your settings are ready, start NFQWS2. Test websites, video and voice from a selected device.

**DPI Detector matters when checking a strategy.** The **DPI Detector** button at the top opens installation, the original menu and help. Repeat tests **1–3** before and after changing a strategy under the same conditions to find remaining DNS, TLS or QUIC problems. The OK percentage covers only the tested targets; errors alone do not prove DPI blocking. Also check video playback, seeking and other required features on your device. Press **S** to save the result, then download TXT directly from the Detector window. [Read and compare reports](DPI-DETECTOR.en.md). The [NFQWS2 Keenetic chat](https://t.me/nfqws) can help with selecting Keenetic strategies.

On ASUS and OpenWrt, processing stays off after a first install until you configure it. On Keenetic and Netcraze, the panel connects to the existing NFQWS2 service. If it is already running, you can test access from a device right away.

<a id="inside-the-panel"></a>

[A comparison example and how to test your profile](docs/DETECTOR-COMPARISON.en.md): the default and personal strategies on one DOM.RU connection, with NFQWS2 running in both runs; limitations and interpreting Detector results. It is not a profile recommendation for other providers or regions.

### Import: a profile and all required files

In **Import strategies → Strategies**, choose a ready-made strategy or provider profile. Open **View details** to see its settings, lists and packet templates. You can also load your own JSON or paste a Keenetic strategy. DNS settings follow the selected profile and your choices in the preview.

The catalog includes custom profiles **DOM.RU · Тульская область**, **Билайн · Москва**, **Ростелеком · Дальний Восток**, and general strategies. Descriptions include short Detector results and measurement conditions; [how to choose profiles and compare before/after results](PRESETS.en.md#profiles-with-detector-results).

Since Build 92, the **Add-ons** section below the base strategy offers optional domain collections from a separate signed catalog with a fixed GitHub fallback. Checkboxes start off. **Riot** adds web domains to the selected base strategy; game UDP and voice functionality are not asserted. The combined preview shows added domains, rules and affected blocks; incompatible combinations receive an explanation. Changing the base strategy clears the add-on selection. [Using add-ons](IMPORT.en.md#add-ons).

Since Build 88, compatible **general profiles** offer **Add bypass for torrent tracker websites**, unchecked by default. It adds a separate rule for the HTTPS websites **nnmclub.to, rutracker.org, rutor.info and tapochek.net** on TCP 443 only; the sites and rule are shown in the preview. It does not promise peer/DHT or all BitTorrent traffic. Unsupported settings or incompatible files cause the addition to be rejected. With the checkbox off, the original profile is imported.

## What the panel looks like

Settings, strategies and service controls share one panel. Header buttons use a consistent height and wrap to fit the window. The phone header is more compact; language, theme and links have moved to the collapsible lower panel. It starts collapsed, with expansion remembered separately for narrow and wide windows. Settings and the lower panel remain accessible in portrait and landscape. Short screens and mobile desktop mode allow page scrolling; the expanded lower panel has its own scrolling. Browser zoom is allowed.

The [Build 100 gallery](SCREENSHOTS.en.md#build100) shows preset notes, the generator comparison table and MTProto installation. The [Build 99 gallery](SCREENSHOTS.en.md#build99-device-profiles) includes the desktop and mobile panel, device profiles and the Detector menu. Device cards are explicitly labelled as an unsaved example. Build 96/85 screens and historical Detector runs retain their original versions and dates; Russian-only captures are identified.

[![NFQWS2 main panel in Build 99](images/screenshots/build99-panel-overview-en.jpg)](images/screenshots/build99-panel-overview-en.jpg)

[![More screenshots](images/more-screenshots-en.svg)](SCREENSHOTS.en.md#panel-screenshots)

## Which sites and devices to process

The common configuration has **two independent choices**: which sites to process and which devices they come from. Separate strategies are configured in Devices, described below.

| “Mode” | Meaning |
| --- | --- |
| **List** | Process domains in your `user.list` |
| **Auto** | Your list plus domains added automatically to `auto.list` when connection problems are detected; exclusions are respected |
| **All** | Process all traffic matching the settings, except domains in `exclude.list` |

**Auto adds domains to the list; it does not automatically find a working strategy.**
Mode supplies domain lists to the main TCP and QUIC blocks. Separate UDP blocks, the custom strategy and IP-list processing use their own filters and are not automatically restricted by this choice. The selected ports and protocols still apply.

| “Process traffic” | Devices covered |
| --- | --- |
| **All devices** | All clients whose traffic passes through the configured router |
| **Only listed devices** | For example, only the Android TV box and phone whose local IP addresses you added |
| **All except listed devices** | All other clients; added IP addresses are excluded from processing |

**Example:** `List` + **Only listed devices** + the Android TV box’s IP address —
the Android TV box gets DPI processing for listed domains; other devices use the network without NFQWS2 processing.

You can enter individual IP addresses or a subnet. Separate addresses with spaces;
reserve IP addresses in DHCP for selected devices. IPv6 is enabled and selected separately.
This selection applies to NFQWS2; SmartDNS is configured separately.

## Different strategies for different devices

Keep **Common** when one strategy is sufficient. Otherwise open **Devices**, add a device from local observations or by IP/MAC and select a strategy. Cards are checked from top to bottom; drag them or use ↑/↓. Devices without a separate assignment use the common strategy; existing exclusions still apply.

The library accepts a copy of the current strategy, a complete JSON export with resources, or a signed catalog profile. **Preview → Save draft → Apply saved mode** are separate actions. DNS remains shared, and extra strategies require router memory. Before updating the package from an active per-device mode, apply Common first. The device profiles page currently uses Russian labels; the guide maps the controls.

[Steps and limits](docs/DEVICE-PROFILES.en.md) · [Library, cards and preview screenshots](SCREENSHOTS.en.md#build99-device-profiles)

## What about VPN?

**This package does not include a VPN client, VPN server or subscription.**
NFQWS2 applies DPI bypass methods to traffic; it does not create a VPN tunnel
or change your public IP address by itself. It is not an anonymization tool.

Configure a VPN separately through your firmware or another application.
VPN capabilities depend on your firmware and chosen client.

## Limitations and known issues

- **There is no single strategy for every provider and service.** You may need another profile, domain list or DNS; opening a website does not confirm that video playback, seeking or voice works.
- **On some ASUS models, the ARK module interferes with traffic processing.** NFQWS2 may be running while no packets reach the queue. The panel provides a check and preparation with a backup; you may need to disable related ASUS functions and reboot manually.
- **OpenWrt traffic acceleration can bypass NFQUEUE.** Follow the panel's guidance on hardware/software flow offloading.
- **A verified model and a matching architecture are different things.** ASUS/Entware has been tested on GT-BE19000AI and RT-AC87U with the stated firmware; a community user also confirmed NFQWS operation on RT-AC68U / Merlin 386.14.2. Native OpenWrt has been tested on RT-AC87U with OpenWrt 24.10. Other combinations depend on package architecture, kernel capabilities and hardware verification status.
- **IPv4/IPv6, HTTPS, QUIC, video and voice need separate checks.** An increasing queue counter confirms packet delivery; test the actual service and speed from your device.

<a id="panel-capabilities"></a>

## More capabilities

<details>
<summary><strong>All panel sections and technical capabilities</strong></summary>

| Feature | What you can do |
| --- | --- |
| **Per-device strategies** | Common or separate strategies; local discovery, manual IP/MAC, priorities and a library. Saving and applying are separate; DNS remains shared — [guide](docs/DEVICE-PROFILES.en.md) |
| Strategies and devices | Select WAN, process all or selected devices, configure IPv6 separately |
| Strategy editor | Highlighting, quote checks, visual line wrapping and restoring default strategies |
| Local JSON and cloud presets | Provider profiles and global strategies; all JSON contents are initially selected, and unwanted parts can be deselected |
| Strategy from Keenetic | Paste NFQWS2 text, adapt paths and check missing files before saving — [guide](IMPORT.en.md#a-strategy-from-keenetic) |
| Packet templates (blobs) | Choose another template without replacing the strategy or upload a `.bin` from your device — [guide](USAGE.en.md#packet-templates-blobs) |
| Import preview and undo | Compare “before / after”, transfer required files and undo the last import |
| SmartDNS | Up to **32 DNS servers**, **256 domain → DNS bindings** and **64 fixed answers**; DoT/DoH and custom servers |
| Diagnostics and DPI Detector | Checkup, packet delivery checks and logs; the original terminal, TXT downloads, Service checks with request context and removal through More with separate confirmation |
| Profile sharing | Export individual blocks, lists, blobs and DNS; review and edit the copy to be sent |
| Updates | Signature and SHA256 checks, retained settings; package backups and automatic rollback after a caught failure on ASUS |
| Unavailable IPs (ASUS) | Address list with expiry, recheck and removal; ordinary UDP DNS filtering and fast failure on port 443 |
| Restart and recovery | A ↻ button, a 4/12/24-hour or custom timer, and optional recovery after a crash |
| ARK check (ASUS) | Module checks, preparation with a backup and restoration of changed settings — [guide](DIAGNOSTICS.en.md) |
| MTProto for Telegram | Docker, Entware or Linux installation; generated link, secret, script and Portainer stack — [guide](#telegram-proxy) |
| Technical channel | Temporary Administrator access by invitation, expiry and disconnect — [guide](DIAGNOSTICS.en.md#technical-channel) |

The package includes NFQWS2, WebUI, embedded Lua and service utilities.
**SmartDNS and DPI Detector are installed separately using panel buttons**, when needed.
**Getting started** guides you through setup, and **?** explains fields and actions.

</details>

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

## Updates and profile catalog

**The ASUS/Entware updater** stops services before creating a backup and installing the package. After verification, it restores their previous state; a stopped NFQWS2 stays stopped. On failure, it verifies the old installation before restoring services, or rolls back if package replacement has begun. Power loss and a direct opkg command require separate checks — [update and recovery details](PACKAGE-UPDATES.en.md).

The update window shows the current phase and phase progress, preserving the failure reason and log if it fails. **Copy error** includes versions, phase and codes. Edited settings, Lua, blobs and existing user copies are retained; SmartDNS uses its last confirmed profile for restoration.

Since Build 87, snapshot preparation accounts for file count and USB write latency. If a Build 85/86 worker cancels with `timed_out`, rerun the usual installer command above once to use the corrected standalone worker. Package removal and reboot are unnecessary.

The strategy catalog is hosted on ASUS. User-submitted profiles and diagnostics
are received on ASUS and delivered to the project's Gmail inbox; releases
are downloaded from GitHub. These functions do not require a VPS.

Use the current package to import and submit profiles. Strategies already
applied keep working; you can also open your own JSON through
**From computer (JSON)**.

## Share working strategies

If you get good results for YouTube, Instagram, Discord or another service,
**share your profile through “Export / share”**. These reports help improve strategies
and expand the cloud catalog for different providers and regions.

Select the strategy, required lists/blobs and DNS, enter your provider and test result,
then open the preview. **Download JSON** saves a copy for you;
**Send to developer** submits it to the project. JSON download needs no submission channel; hover over or tap **Preview** to see missing fields. If delivery confirmation is lost, a fresh preview prepares another attempt, which may create a duplicate. Participation is voluntary; submitting a profile
does not publish it in the catalog automatically.

## Verification and support

- Before changing DNS, the wizard checks the profile, offers a trial connection and restores the previous DNS without confirmation.
- Import preview shows what will change. Before sending, you can review the exact contents and edit copies; this leaves your active settings unchanged.
- Each release includes SHA256 checksums and a corresponding source archive.
- Test services from a phone or PC: an increasing queue counter confirms packet delivery, while video playback, seeking and voice require testing the application itself.

If something fails, collect diagnostics through **Export / share**
and describe the steps that led to the error.
Use [Issues](https://github.com/madworldpay/nfqws2-asus-community/issues)
for a reproducible bug report. You can send settings and diagnostics to the developer
after reviewing them in the panel preview.

An independent community port. Packages are free, and participation is voluntary.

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

The **Technical channel** at the bottom of the panel provides temporary router
access for diagnostics or configuration after prior arrangements with the
Administrator. Paste the link they provide and connect. A panel password is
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
| Strategy generator | [Strategy selection: panel workflow and results](docs/LOCAL-STRATEGY-PICKER.en.md) |
| Update the application | [Updates](PACKAGE-UPDATES.en.md) |
| Troubleshoot a problem | [Diagnostics](DIAGNOSTICS.en.md) · [DPI Detector](DPI-DETECTOR.en.md) |
| Check compatibility | [ASUS / Entware](COMPATIBILITY.en.md) · [Keenetic and Netcraze](COMPATIBILITY.en.md#keenetic) · [OpenWrt](OPENWRT.en.md) |
| Share a result | [Contributing](CONTRIBUTING.en.md) |

[Русский](README.md)
