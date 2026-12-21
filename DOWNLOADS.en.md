# Downloads · Build 152

Choose one of the five files for your router’s firmware and architecture.
OpenWrt 24.10 uses IPKs and 25.12 uses APKs. The only [OpenWrt target](OPENWRT.en.md#devices-and-package-compatibility) in Build 152 is 25.12 for `aarch64_cortex-a53`. Use [Build 128](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build128) for all other supported OpenWrt targets and for Keenetic / Netcraze with `mips-3.4` (big-endian).

[Install or update with one command](README.en.md#install-command) · [Manual install](PACKAGE-UPDATES.en.md#manual-install) · [SCP / WinSCP](PACKAGE-UPDATES.en.md#scp)

<a id="keenetic"></a>

| Platform and architecture | Download one file |
| --- | --- |
| ASUS · AArch64 · Entware `aarch64-3.10` | [nfqws2-asus_1.3.2-asus6+b152_aarch64-3.10.ipk](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build152/nfqws2-asus_1.3.2-asus6%2Bb152_aarch64-3.10.ipk) |
| ASUS · ARMv7 · Entware `armv7-2.6` / `armv7-3.2` | [nfqws2-asus_1.3.2-asus6+b152_armv7.ipk](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build152/nfqws2-asus_1.3.2-asus6%2Bb152_armv7.ipk) |
| OpenWrt 25.12 · `aarch64_cortex-a53` | [nfqws2-native_1.3.2-r152_aarch64_cortex-a53.apk](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build152/nfqws2-native_1.3.2-r152_aarch64_cortex-a53.apk) |
| Keenetic / Netcraze · `aarch64-3.10` | [nfqws2-keenetic-netcraze-build152-offline_aarch64-3.10.tar.gz](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build152/nfqws2-keenetic-netcraze-build152-offline_aarch64-3.10.tar.gz) |
| Keenetic / Netcraze · `mipsel-3.4` | [nfqws2-keenetic-netcraze-build152-offline_mipsel-3.4.tar.gz](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build152/nfqws2-keenetic-netcraze-build152-offline_mipsel-3.4.tar.gz) |

On Entware run `/opt/bin/opkg print-architecture`. On OpenWrt check the release and `DISTRIB_ARCH` in `/etc/openwrt_release`. For manual installs, compare the SHA-256 against `SHA256SUMS` from the same release.

Keenetic Extra KN-1711 uses `mipsel-3.4`. Each archive updates the published Build 150 over Entware SSH and includes rollback files. Keep the existing ext4 USB drive. The archive contains the complete pair. Use the universal command for a new installation.
