# OpenWrt: installation and compatibility

[Русский](OPENWRT.md) · [Home](README.en.md) · [Build 163](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build163)

[Build 163 package](DOWNLOADS.en.md) · [Updating with profiles](PACKAGE-UPDATES.en.md#device-mode) · [Verify the installed APK](PACKAGE-UPDATES.en.md#openwrt-package-state)

For **Build 163**, use the [APK for OpenWrt 25.12](DOWNLOADS.en.md) with `DISTRIB_ARCH=aarch64_cortex-a53`.

The native `nfqws2-native` package uses OpenWrt's `procd`, `netifd` and
`firewall4` / `nftables`. It does not require Entware. It includes our shared
panel with strategies, device selection, local JSON and catalog strategies,
import undo, SmartDNS, diagnostics and updates.

## Install

**Use the same installation command as ASUS/Entware:** [shared command](README.en.md#install-command). Connect over SSH as `root`; Entware is not required.

The installer detects the OpenWrt release series and exact package architecture,
downloads the APK and verifies the release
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

For a manual update, download the APK for your router and compare its SHA-256 with the entry in the same release. Use the existing release-signing key and `apk`. [Manual installation commands](PACKAGE-UPDATES.en.md#manual-install).

### How to transfer the downloaded package

Copy the APK into `/tmp` on the router using SCP or WinSCP. For APK updates, verify the signature with the installed panel’s public key. For a first installation, use the [shared command](README.en.md#install-command). [SCP and WinSCP instructions](PACKAGE-UPDATES.en.md#scp).

If Samba/ksmbd is already configured on OpenWrt, open the USB share in File Explorer,
for example as `\\192.168.1.1\USB`, and copy the file normally.
On Linux and macOS, use `smb://192.168.1.1/USB`. Find the router's local path in
**LuCI → System → Mount Points** and the share settings.
If the USB drive is mounted at `/mnt/usb`, run this command in the router’s SSH shell to copy the Build 163 APK. The destination filename matches the manual update instructions.

```sh
cp "/mnt/usb/nfqws2-native_1.3.2-r163_aarch64_cortex-a53.apk" /tmp/nfqws2-native.apk
```

`USB`, `/mnt/usb` and the filename are examples; the share must point to
the drive containing your copied package. A file transfer does not install anything.

## Set up the panel

1. Open the address printed by the installer, `http://router-IP:90`. The default login uses the OpenWrt `root` account. A separate panel password can be set through **Change password**.
2. Keep automatic WAN discovery or choose an OpenWrt logical interface such as `wan` or `wan6`. PPPoE devices are resolved through `netifd`.
3. Select devices and a strategy. In **Only listed devices**, `192.168.1.20` and `192.168.1.30`, one per line, select two devices. `192.168.1.0/24` selects that entire subnet. Reserve individual device addresses in **LuCI → Network → DHCP and DNS → Static leases**.
4. Open **Import strategies** and choose a catalog strategy or select **From file** to load your own JSON. In Build 163, review your selection and click **Apply**. The panel adapts supported file paths to OpenWrt and keeps this router’s WAN settings and device selection.
5. For domain-specific DNS, open SmartDNS, prepare a profile, test the connection and confirm it. The original `dnsmasq` configuration is retained; without confirmation, the previous DNS is restored.
6. Start NFQWS2. Check increasing packet counters, then test websites, video playback and voice from a selected client.

The panel listens on the chosen local network and leaves LuCI configuration
in place. NFQWS2 settings live in `/etc/nfqws2/`; panel settings live in
`/etc/nfqws2-web/` and `/etc/config/nfqws2-web`. Hardware acceleration and
software flow offloading can bypass NFQUEUE; the panel checks for this and
explains the necessary action.

In Build 163, save your changes and select **Export to file** to download the JSON.
To include SmartDNS, open the arrow next to the button and select **Include SmartDNS settings** before exporting.
On the other router, you can [import those settings as a draft](IMPORT.en.md) without changing the active DNS settings.

## Devices and package compatibility

Use the firmware release and `DISTRIB_ARCH` in `/etc/openwrt_release` to choose a package.

| Current release | Architecture | Package |
| --- | --- | --- |
| OpenWrt 25.12 | `aarch64_cortex-a53` | [APK](DOWNLOADS.en.md) |

Installation requires the repositories for your OpenWrt release, `firewall4`, kernel NFQUEUE support, and sufficient storage. Hardware and utility support vary with the device.

If you see `install_dependencies` or `dependency_change`, check which firmware the repository targets. Queue modules must match the installed kernel. Two builds with the same kernel version number can have different identifiers after `~` in the `kernel` package version.

Check the device target, architecture and availability of both modules without installing packages.

```sh
cat /etc/openwrt_release
apk list --installed kernel
apk add --simulate kmod-nft-queue kmod-nfnetlink-queue
```

If APK reports a kernel conflict or cannot find a module, match the repositories to your firmware release and target. For a custom image, ask its maintainer for matching modules. If both modules are installed, check the operation log for other missing dependencies.

## Commands and removal

```sh
/etc/init.d/nfqws2-native start
/etc/init.d/nfqws2-native stop
/etc/init.d/nfqws2-native status
/etc/init.d/nfqws2-native-web restart
```

`apk del nfqws2-native` stops our
services and removes their rules while retaining user settings. It removes the
application; the OpenWrt firmware remains installed.
Native integration source: [source/project/openwrt](https://github.com/madworldpay/nfqws2-asus-community/tree/main/source/project/openwrt).

[Project documentation](README.en.md#documentation).
