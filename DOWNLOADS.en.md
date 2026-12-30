# Downloads · Build 160

[Русский](DOWNLOADS.md) · [Home](README.en.md) · [Build 160](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build160)

[Panel update](PACKAGE-UPDATES.en.md#panel-update) · [Transfer via SCP or WinSCP](PACKAGE-UPDATES.en.md#scp) · [Release guide](CANDIDATE.en.md)

Choose one of the five files for your router’s firmware and architecture.

[Install or update with one command](README.en.md#install-command) · [Manual install](PACKAGE-UPDATES.en.md#manual-install) · [SCP / WinSCP](PACKAGE-UPDATES.en.md#scp)

<a id="keenetic"></a>

| Platform and architecture | Download one file |
| --- | --- |
| ASUS · AArch64 · Entware `aarch64-3.10` | [Download IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build160/nfqws2-asus_1.3.2-asus6%2Bb160_aarch64-3.10.ipk) |
| ASUS · ARMv7 · Entware `armv7-2.6` / `armv7-3.2` | [Download IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build160/nfqws2-asus_1.3.2-asus6%2Bb160_armv7.ipk) |
| OpenWrt 25.12 · `aarch64_cortex-a53` | [Download APK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build160/nfqws2-native_1.3.2-r160_aarch64_cortex-a53.apk) |
| Keenetic / Netcraze · `aarch64-3.10` | [Download archive](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build160/nfqws2-keenetic-netcraze-build160-offline_aarch64-3.10.tar.gz) |
| Keenetic / Netcraze · `mipsel-3.4` | [Download archive](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build160/nfqws2-keenetic-netcraze-build160-offline_mipsel-3.4.tar.gz) |

On Entware run `/opt/bin/opkg print-architecture`. On OpenWrt check the release and `DISTRIB_ARCH` in `/etc/openwrt_release`. For manual installs, compare the SHA-256 against `SHA256SUMS` from the same release.

Keenetic Extra KN-1711 uses `mipsel-3.4`. Each archive updates the published Build 159 over Entware SSH and includes rollback files. Keep the existing ext4 USB drive. The archive contains the complete pair. Use the universal command for a new installation.

<a id="verify-download"></a>

## Verify the download on your computer

Save [SHA256SUMS](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build160/SHA256SUMS) and your package in one folder. From that folder run one of these commands. Replace `FILE` with the full filename. Match all 64 characters against the corresponding entry in the list. If they differ, download the file again before installing.

| System | Command |
| --- | --- |
| Windows PowerShell | `Get-FileHash -Algorithm SHA256 -LiteralPath ".\FILE"` |
| Linux | `sha256sum "./FILE"` |
| macOS | `shasum -a 256 "./FILE"` |
