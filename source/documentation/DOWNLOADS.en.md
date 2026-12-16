# Downloads · Build 130

Build 130 offers five downloads. Choose one file for your firmware and architecture. Other OpenWrt targets and big-endian MIPS Keenetic devices can use [Build 128](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build128).

[Install or update with one command](README.en.md#install-command) · [Manual install](PACKAGE-UPDATES.en.md#manual-install) · [SCP / WinSCP](PACKAGE-UPDATES.en.md#scp)

<a id="keenetic"></a>

| Platform and architecture | Download one file |
| --- | --- |
| ASUS · AArch64 · Entware `aarch64-3.10` | [nfqws2-asus_1.3.2-asus6+b130_aarch64-3.10.ipk](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build130/nfqws2-asus_1.3.2-asus6%2Bb130_aarch64-3.10.ipk) |
| ASUS · ARMv7 · Entware `armv7-2.6` / `armv7-3.2` | [nfqws2-asus_1.3.2-asus6+b130_armv7.ipk](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build130/nfqws2-asus_1.3.2-asus6%2Bb130_armv7.ipk) |
| OpenWrt 25.12 · `aarch64_cortex-a53` | [nfqws2-native_1.3.2-r130_aarch64_cortex-a53.apk](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build130/nfqws2-native_1.3.2-r130_aarch64_cortex-a53.apk) |
| Keenetic / Netcraze · `aarch64-3.10` | [nfqws2-keenetic-netcraze-build130-offline_aarch64-3.10.tar.gz](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build130/nfqws2-keenetic-netcraze-build130-offline_aarch64-3.10.tar.gz) |
| Keenetic / Netcraze · `mipsel-3.4` | [nfqws2-keenetic-netcraze-build130-offline_mipsel-3.4.tar.gz](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build130/nfqws2-keenetic-netcraze-build130-offline_mipsel-3.4.tar.gz) |

On Entware run `/opt/bin/opkg print-architecture`. On OpenWrt check the release and `DISTRIB_ARCH` in `/etc/openwrt_release`. OpenWrt 24.10 requires a compatible IPK. For manual installs, compare the SHA-256 against `SHA256SUMS` from the same release.

Keenetic Extra KN-1711 uses `mipsel-3.4`. Each archive updates the published Build 128 over Entware SSH and includes rollback files. Keep the existing ext4 USB drive. The archive contains the complete pair. Use the universal command for a new installation.
