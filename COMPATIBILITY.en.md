# Compatibility

<a id="tested-devices"></a>

## Tested ASUS devices

| Model | Firmware | Entware | Notes |
|---|---|---|---|
| GT-BE19000AI | Merlin 3006.102.9_0 | `aarch64-3.10` | ARK check and preparation with a backup |
| RT-AC87U | Merlin 384.13_10 | `armv7-2.6` | Working USB drive; additional module for this exact combination |
| RT-AC68U | Asuswrt-Merlin 386.14.2 | Not stated in the report | NFQWS operation confirmed by a community user |

On the GT-BE19000AI and RT-AC87U, installation and updates, the WebUI, importing with restoration of the original profile,
IPv4 traffic processing, and DNS checks have been tested. Managed SmartDNS connection and restoration were tested on GT-BE19000AI. On RT-AC87U with kernel 2.6.36.4, isolated SmartDNS checks are available and managed router DNS integration is limited.
DPI Detector network checks have been run. On the GT-BE19000AI, switching
Amnezia on and off alongside SmartDNS was also tested. Results for a particular service and speed
depend on the connection, DNS, strategy, and traffic path; check them from your own device.

RT-AC68U / Merlin 386.14.2 was added from a user report dated 2026-11-01.
The report confirms NFQWS operation on this combination; it does not describe
separate update, SmartDNS, ARK, IPv6, or technical-channel checks.

The beta strategy picker and orchestrator are included in Build 153 on ASUS AArch64 and ARMv7, OpenWrt 25.12 `aarch64_cortex-a53`, and Keenetic/Netcraze `aarch64-3.10` and `mipsel-3.4`. The picker requires an installed DPI Detector. RT-AC87U on Asuswrt-Merlin 384.13_10 uses the common ASUS ARMv7 package.

## Other devices and firmware

The two ASUS IPKs for Asuswrt-Merlin target `armv7-2.6` / `armv7-3.2` and `aarch64-3.10`.
The table above lists the checks performed, rather than every potentially compatible
model. For another combination, the Entware package architecture, NFQUEUE support, and actual
delivery of packets to the queue matter.

Firmware integration uses ASUS data, and SmartDNS integration uses a Merlin
JFFS script. When testing other firmware, these parts also need to be checked or adapted.
If you tested another device, [share your results](CONTRIBUTING.en.md).
Include the router model, firmware version and panel build number.

The RT-AC87U was tested with 256 MiB of RAM. This is the device's capacity, not a general minimum:
memory use depends on lists, the strategy, and DNS. USB does not increase RAM.
The checkup shows the current resource status and component availability.

A regular installation does not change ARK. If the kernel rejects the required rules,
the service reports an error; a running process alone does not prove that bypass works.

<a id="keenetic"></a>

## Keenetic and Netcraze

Enable OPKG → Kernel modules for Netfilter in the router’s own settings. NFQWS2 needs this component to receive packets.

Run `/opt/bin/opkg print-architecture` to check your Entware architecture.
For a first installation, use the [shared command](QUICKSTART.en.md#install-command).
For an offline update, download a single `.tar.gz` archive for your architecture.
It includes the engine, panel and rollback files.

| Entware architecture | Family | Offline archive |
| --- | --- | --- |
| `aarch64-3.10` | ARM64 | [Build 153](DOWNLOADS.en.md#keenetic) |
| `mipsel-3.4` | Little-endian MIPS, including Keenetic Extra KN-1711 | [Build 153](DOWNLOADS.en.md#keenetic) |
| `mips-3.4` | Big-endian MIPS | [Build 128](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/DOWNLOADS.en.md#keenetic) |

## OpenWrt

Build 153 only offers an APK for OpenWrt **25.12** with `DISTRIB_ARCH=aarch64_cortex-a53`.
For OpenWrt 24.10 and other supported 25.12 architectures, use [Build 128](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build128).

Earlier hardware tests on the RT-AC87U used the `arm_cortex-a9` IPK on OpenWrt 24.10.
Check the OpenWrt series and `DISTRIB_ARCH` in `/etc/openwrt_release`.
[Table of architectures, models, and testing status](OPENWRT.en.md#devices-and-package-compatibility).

[Project documentation](README.en.md#documentation).
