# Compatibility

[Русский](COMPATIBILITY.md) · [Home](README.en.md) · [Build 159](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build159)

[Files for all five targets](DOWNLOADS.en.md) · [Tests from Build 158](CANDIDATE.en.md#checks)

[Download the matching package](DOWNLOADS.en.md) · [Installation and updates](QUICKSTART.en.md)

<a id="tested-devices"></a>
<a id="tested-asus-devices"></a>

## Verified on physical routers

Build 159 has been installed and verified on all four routers below. The table shows the specific models, firmware versions and architectures used in testing.

| Router | Tested firmware | Architecture and package | SmartDNS |
| --- | --- | --- | --- |
| ASUS ROG Rapture GT-BE19000AI | Asuswrt-Merlin 3006.102.9_0 | IPK · `aarch64-3.10` | Isolated UDP/TCP checks passed. Router DNS settings preserved |
| ASUS RT-AC87U | Asuswrt-Merlin 384.13_10 | IPK · `armv7-2.6` | Isolated mode verified, router DNS integration limited by the kernel |
| Netcraze Ultra NC-1812 | NetcrazeOS 5.2 Alpha 9 (5.02.A.9.0-0) | Offline archive · `aarch64-3.10` | UDP and TCP queries, TTL and restoration verified |
| Keenetic Extra KN-1711 | KeeneticOS 4.3.11 (4.03.C.11.0-0) | Offline archive · `mipsel-3.4` | UDP and TCP queries, TTL and restoration verified |

All four devices passed the standard panel update, preservation of user settings and lists, DPI Detector network checks, orchestrator startup and restoration of the previous mode. Strategy picker preparation was verified on all four routers. A full live-traffic generator run was also completed on the GT-BE19000AI.

Import and restoration of the original profile were verified on both ASUS routers. Switching Amnezia on and off alongside SmartDNS was additionally verified on the GT-BE19000AI.

### ASUS RT-AC87U notes

The tested Merlin kernel version is `2.6.36.4brcmarm`. NFQUEUE requires an additional compatible module for this combination. Module loading and packet delivery to the queue were verified. Use the standard ASUS ARMv7 package with a working Entware storage drive. Isolated SmartDNS operation was verified over UDP and TCP. Managed SmartDNS integration with router DNS is limited on this kernel.

This router has 256 MiB of RAM. Available memory depends on lists, the selected strategy and running services. The panel checkup shows the current resource status.

### Community report

| Router | Firmware | Confirmed result |
| --- | --- | --- |
| ASUS RT-AC68U | Asuswrt-Merlin 386.14.2 | NFQWS operation confirmed in a user report. The Entware architecture and separate Build 156 feature tests were not reported. |

## Other devices and firmware

The two ASUS IPKs for Asuswrt-Merlin target `armv7-2.6` / `armv7-3.2` and `aarch64-3.10`.
For other firmware versions and models, check the Entware package architecture, NFQUEUE availability and actual packet delivery to the queue. ASUS integration uses firmware data, and SmartDNS integration uses a Merlin JFFS script. A regular installation preserves ARK settings. The service reports an error if the kernel rejects the required rules.

If you have tested another model, [share your results](CONTRIBUTING.en.md). Include the model, firmware, Entware or OpenWrt architecture and panel build number. Service availability and speed depend on the connection, strategy and DNS.

<a id="keenetic"></a>

## Keenetic and Netcraze

Two Entware architectures are supported. Enable OPKG → Kernel modules for Netfilter in the router's own settings. Install Entware on external ext4 USB storage.

| Entware architecture | Verified model | Package |
| --- | --- | --- |
| `aarch64-3.10` | Netcraze Ultra NC-1812 | [Build 159 offline archive](DOWNLOADS.en.md#keenetic) |
| `mipsel-3.4` | Keenetic Extra KN-1711 | [Build 159 offline archive](DOWNLOADS.en.md#keenetic) |

Run `/opt/bin/opkg print-architecture` to check your architecture. For installation, use the [shared command](QUICKSTART.en.md#install-command). For an offline update, download a single archive for your architecture. It includes the engine, panel and rollback files.

**Telegram proxy.** On Netcraze a separate test instance received a Telegram reply while the existing proxy kept running. The Keenetic Extra connection test used an emulator. [Choose a port and update MTProto](CANDIDATE.en.md#mtproto).

## OpenWrt

Build 159 includes a native APK for **OpenWrt 25.12**, `DISTRIB_ARCH=aarch64_cortex-a53`. In an isolated ARM64 environment, APK replaced Build 158 with Build 159, restored 158 and installed 159 again. We checked package files and settings with APK scripts disabled. The update scripts were tested separately. Physical OpenWrt verification is pending.

Check the OpenWrt series and `DISTRIB_ARCH` in `/etc/openwrt_release`.
[OpenWrt installation guide](OPENWRT.en.md#devices-and-package-compatibility).

## Strategy picker and orchestrator

Both beta features are included in packages for all five supported Build 159 targets. The strategy picker requires an installed DPI Detector. See the [strategy picker](README.en.md#strategy-picker-beta) and [orchestrator](README.en.md#orchestrator-beta) guides.

[Project documentation](README.en.md#documentation).
