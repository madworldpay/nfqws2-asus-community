# Compatibility

[Русский](COMPATIBILITY.md) · [Home](README.en.md) · [Build 163](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build163)

[Files for all five targets](DOWNLOADS.en.md) · [Build 162 to 163 upgrade checks](CANDIDATE.en.md#checks)

[Download the matching package](DOWNLOADS.en.md) · [Installation and updates](QUICKSTART.en.md)

<a id="tested-devices"></a>
<a id="tested-asus-devices"></a>

## Hardware results for Build 161

The table covers Build 161. See [current build checks](CANDIDATE.en.md#checks).

| Router | Tested firmware | Architecture and package | SmartDNS |
| --- | --- | --- | --- |
| ASUS ROG Rapture GT-BE19000AI | Asuswrt-Merlin 3006.102.9_0 | IPK · `aarch64-3.10` | Isolated UDP/TCP checks passed. Router DNS settings preserved |
| ASUS RT-AC87U | Asuswrt-Merlin 384.13_10 | IPK · `armv7-2.6` | Isolated mode verified, router DNS integration limited by the kernel |
| Netcraze Ultra NC-1812 | NetcrazeOS 5.2 Alpha 9 (5.02.A.9.0-0) | Offline archive · `aarch64-3.10` | UDP and TCP queries, TTL and restoration verified |
| Keenetic Extra KN-1711 | KeeneticOS 4.3.11 (4.03.C.11.0-0) | Offline archive · `mipsel-3.4` | UDP and TCP queries, TTL and restoration verified |

On each router, we used the panel to update from Build 160 to 161, checked the installed files, settings and lists, and ran DPI Detector 5.0.0-alpha.22. We tested SmartDNS on a separate port and checked that cached responses expired. Each router kept its previous NFQWS2 service state.

### ASUS RT-AC87U notes

The tested Merlin kernel version is `2.6.36.4brcmarm`. NFQUEUE requires an additional compatible module for this combination. Module loading and packet delivery to the queue were verified. Use the standard ASUS ARMv7 package with a working Entware storage drive. Isolated SmartDNS operation was verified over UDP and TCP. Managed SmartDNS integration with router DNS is limited on this kernel.

This router has 256 MiB of RAM. Available memory depends on lists, the selected strategy and running services. The panel checkup shows the current resource status.

### Community report

| Router | Firmware | Confirmed result |
| --- | --- | --- |
| ASUS RT-AC68U | Asuswrt-Merlin 386.14.2 | NFQWS operation confirmed in a user report. The Entware architecture and separate Build 156 feature tests were not reported. |

<a id="rt-ax86u-pro"></a>

## ASUS RT-AX86U Pro

Use the [ASUS AArch64 IPK](DOWNLOADS.en.md) with Entware `aarch64-3.10`. The firmware reports this model as `RT-AX86U_PRO`.

On Asuswrt-Merlin 3006.102.10_0 (Linux 4.19.183), we verified the panel, both NFQUEUE queues and DPI Detector on Build 162. A local Build 164 test on the same router verified the upgrade from 162, settings retention, the technical channel and DNS detection with Stubby enabled. SmartDNS answered UDP and TCP queries on a separate local port.

In the published Build 163, an unrecognized Stubby configuration can stop the strategy picker after the first measurement. A read-only firmware filesystem can also trigger a technical channel permission error. The fixes are in the test build.

## Other devices and firmware

The two ASUS IPKs for Asuswrt-Merlin target `armv7-2.6` / `armv7-3.2` and `aarch64-3.10`.
For other firmware versions and models, check the Entware package architecture, NFQUEUE availability and actual packet delivery to the queue. ASUS integration uses firmware data, and SmartDNS integration uses a Merlin JFFS script. A regular installation preserves ARK settings. The service reports an error if the kernel rejects the required rules.

If you have tested another model, [share your results](CONTRIBUTING.en.md). Include the model, firmware, Entware or OpenWrt architecture and panel build number. Service availability and speed depend on the connection, strategy and DNS.

<a id="keenetic"></a>

## Keenetic and Netcraze

Two Entware architectures are supported. Enable OPKG → Kernel modules for Netfilter in the router's own settings. Install Entware on external ext4 USB storage.

| Entware architecture | Verified model | Package |
| --- | --- | --- |
| `aarch64-3.10` | Netcraze Ultra NC-1812 | [Build 163 offline archive](DOWNLOADS.en.md#keenetic) |
| `mipsel-3.4` | Keenetic Extra KN-1711 | [Build 163 offline archive](DOWNLOADS.en.md#keenetic) |

Run `/opt/bin/opkg print-architecture` to check your architecture. For installation, use the [shared command](QUICKSTART.en.md#install-command). For an offline update, download a single archive for your architecture. It includes the engine, panel and rollback files.

**Telegram proxy.** On Netcraze a separate test instance received a Telegram reply while the existing proxy kept running. The Keenetic Extra connection test used an emulator. [Choose a port and update MTProto](CANDIDATE.en.md#mtproto).

## OpenWrt

For **OpenWrt 25.12** with `DISTRIB_ARCH=aarch64_cortex-a53`, we checked APK replacement 162 → 163 → 162 → 163 in isolation with package scripts disabled. We tested the update scripts separately. We did not test a physical OpenWrt device.

Check the OpenWrt series and `DISTRIB_ARCH` in `/etc/openwrt_release`.
[OpenWrt installation guide](OPENWRT.en.md#devices-and-package-compatibility).

## Strategy picker and orchestrator

Both beta features are included in packages for all five supported Build 163 targets. The strategy picker requires an installed DPI Detector. See the [strategy picker](README.en.md#strategy-picker-beta) and [orchestrator](README.en.md#orchestrator-beta) guides.

[Project documentation](README.en.md#documentation).
