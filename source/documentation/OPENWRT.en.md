# OpenWrt: installation and compatibility

**Build 151** only provides an [APK for OpenWrt 25.12](DOWNLOADS.en.md) with `DISTRIB_ARCH=aarch64_cortex-a53`.
Use [Build 128](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build128) for the other 25.12 architectures in the table and all listed 24.10 targets.
OpenWrt 24.10 requires an IPK even on `aarch64_cortex-a53`.

The native `nfqws2-native` package uses OpenWrt's `procd`, `netifd` and
`firewall4` / `nftables`. It does not require Entware. It includes our shared
panel with strategies, device selection, local JSON and catalog strategies,
import undo, SmartDNS, diagnostics and updates.

## Install

**Use the same installation command as ASUS/Entware:** [shared command](README.en.md#install-command). Connect over SSH as `root`; Entware is not required.

The installer detects the OpenWrt release series and exact package architecture,
selects an IPK for OpenWrt 24.10 or APK for OpenWrt 25.12, and verifies the release
signature and SHA256. Missing prerequisites come from your configured signed
OpenWrt repositories. If they require replacing existing system packages,
the installer explains the issue; update those packages through OpenWrt first.

Processing stays off after a first install. Updates preserve settings and the
previous service state. After a failure, services are restored only after verifying that the previous installation is unchanged. Full automatic package rollback is unavailable; a partly replaced installation may require separate recovery. Closing SSH after background installation starts does not cancel it. Keep the reported log directory before rebooting.

To check a downloaded installer without installing the package, run
`sh install.sh --check`. If the required PHP runtime is absent, this mode lists
its prerequisites and stops without installing them.

### Choose a package manually

Check the router's exact release and architecture:

```sh
cat /etc/openwrt_release
```

For a manual update, choose the package for both your OpenWrt series and exact `DISTRIB_ARCH`. Compare its SHA-256 with the entry in the same release. Use `opkg` for the IPK on 24.10 or `apk` for the APK on 25.12. [Manual commands](PACKAGE-UPDATES.en.md#manual-install).

### How to transfer the downloaded package

Copy the IPK or APK into `/tmp` on the router using SCP or WinSCP. For APK updates, verify the signature with the installed panel’s public key. For a first installation, use the [shared command](README.en.md#install-command). [SCP and WinSCP instructions](PACKAGE-UPDATES.en.md#scp).

If Samba/ksmbd is already configured on OpenWrt, open the USB share in File Explorer,
for example as `\\192.168.1.1\USB`, and copy the file normally.
On Linux and macOS, use `smb://192.168.1.1/USB`. Find the router's local path in
**LuCI → System → Mount Points** and the share settings.
If the USB drive is mounted at `/mnt/usb`, run this command in the router’s SSH shell to copy the Build 151 APK. The destination filename matches the manual update instructions.

```sh
cp "/mnt/usb/nfqws2-native_1.3.2-r151_aarch64_cortex-a53.apk" /tmp/nfqws2-native.apk
```

`USB`, `/mnt/usb` and the filename are examples; the share must point to
the drive containing your copied package. A file transfer does not install anything.

## Set up the panel

1. Open the address printed by the installer, `http://router-IP:90`. The default login uses the OpenWrt `root` account. A separate panel password can be set through **Change password**.
2. Keep automatic WAN discovery or choose an OpenWrt logical interface such as `wan` or `wan6`. PPPoE devices are resolved through `netifd`.
3. Select devices and a strategy. In **Only listed devices**, `192.168.1.20` and `192.168.1.30`, one per line, select two devices. `192.168.1.0/24` selects that entire subnet. Reserve individual device addresses in **LuCI → Network → DHCP and DNS → Static leases**.
4. Open **Import strategies** and choose a catalog strategy or select **From file** to load your own JSON. In Build 151, review your selection and click **Apply**. The panel adapts supported file paths to OpenWrt and keeps this router’s WAN settings and device selection.
5. For domain-specific DNS, open SmartDNS, prepare a profile, test the connection and confirm it. The original `dnsmasq` configuration is retained; without confirmation, the previous DNS is restored.
6. Start NFQWS2. Check increasing packet counters, then test websites, video playback and voice from a selected client.

The panel listens on the chosen local network and leaves LuCI configuration
in place. NFQWS2 settings live in `/etc/nfqws2/`; panel settings live in
`/etc/nfqws2-web/` and `/etc/config/nfqws2-web`. Hardware acceleration and
software flow offloading can bypass NFQUEUE; the panel checks for this and
explains the necessary action.

In Build 151, save your changes and select **Export to file** to download the JSON.
To include SmartDNS, open the arrow next to the button and select **Include SmartDNS settings** before exporting.
On the other router, you can [import those settings as a draft](IMPORT.en.md) without changing the active DNS settings.

## Devices and package compatibility

The decisive values are **OpenWrt series and `DISTRIB_ARCH`**, rather than a brand
or CPU marketing name. Revisions of the same model may use different architectures.
Examples below come from the official OpenWrt device profiles. Firmware support,
Wi-Fi and port functionality depend on OpenWrt's support for the actual device.

| `DISTRIB_ARCH` | Family / examples | Our application verification |
| --- | --- | --- |
| `arm_cortex-a9` | Broadcom ARMv7: ASUS RT-AC87U, RT-AC68U, RT-AC88U | **Previously tested on an RT-AC87U with OpenWrt 24.10 (IPK)**. Compatibility with other models is theoretical. |
| `arm_cortex-a7_neon-vfpv4` | Qualcomm IPQ40xx: ASUS RT-AC58U, RT-ACRH17, Lyra | **Theoretical compatibility** |
| `arm_cortex-a15_neon-vfpv4` | Qualcomm IPQ806x: ASUS OnHub SRT-AC1900 | **Theoretical compatibility** |
| `aarch64_cortex-a53` | ARM64: ASUS RT-AX59U, TUF-AX4200, TUF-AX6000; devices with the same OpenWrt architecture | **Theoretical compatibility** |
| `mips_24kc` | Big-endian MIPS: ASUS RT-AC59U, ZenWiFi CD6 | **Theoretical compatibility** |
| `mipsel_24kc` | Little-endian MIPS: ASUS RT-AC65P, RT-AX53U; MediaTek/Ralink | **Theoretical compatibility** |
| `mipsel_74kc` | MIPSel: ASUS RT-N16, RT-N66U, RT-AC53U | **Theoretical compatibility** |
| `mips64_octeonplus` | Cavium/Marvell Octeon | **Theoretical compatibility** |
| `i386_pentium4` | 32-bit x86 devices using this package architecture | **Theoretical compatibility** |
| `x86_64` | 64-bit PCs, mini PCs and virtual machines running OpenWrt | **Theoretical compatibility** |

Build 128 provides a separate IPK (24.10) and APK (25.12) for each row. The panel is shared;
engines are selected by ABI, word size, endianness and instruction set.
Build checks and isolated runtime tests do not replace testing on a specific
router. Optional tools have their own compatibility: an unavailable DPI Detector
binary does not imply that NFQWS2 itself is unsupported.

Installation requires repositories matching your OpenWrt release, `firewall4`,
kernel NFQUEUE support, and storage for the application, prerequisites and
installation staging. The installer checks space against the actual selected
package. USB or overlay expansion does not increase RAM.

Official information: [OpenWrt device catalog](https://openwrt.org/toh/start),
[firmware profiles](https://downloads.openwrt.org/releases/25.12.6/targets/).

## Commands and removal

```sh
/etc/init.d/nfqws2-native start
/etc/init.d/nfqws2-native stop
/etc/init.d/nfqws2-native status
/etc/init.d/nfqws2-native-web restart
```

`opkg remove nfqws2-native` (24.10) or `apk del nfqws2-native` (25.12) stops our
services and removes their rules while retaining user settings. It removes the
application; the OpenWrt firmware remains installed.
Native integration source: [source/project/openwrt](source/project/openwrt/).

[Project documentation](README.en.md#documentation).
