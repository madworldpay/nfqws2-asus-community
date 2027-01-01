# Downloads · Build 164

[Русский](DOWNLOADS.md) · [Home](README.en.md) · [Build 164](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build164)

[Install or update with one command](README.en.md#install-command) · [Panel update](PACKAGE-UPDATES.en.md#panel-update) · [Manual install](PACKAGE-UPDATES.en.md#manual-install) · [SCP / WinSCP](PACKAGE-UPDATES.en.md#scp)

Choose one of the five files for your router’s firmware and architecture.

For a new Keenetic or Netcraze installation, use the [Quick start command](QUICKSTART.en.md). The archives below upgrade Build 163 to 164 and include the rollback files. [How to select the archive](PACKAGE-UPDATES.en.md#keenetic-163-to-164).

<a id="keenetic"></a>

| Platform and architecture | Download one file |
| --- | --- |
| ASUS · AArch64 · Entware `aarch64-3.10` | [Download IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_aarch64-3.10.ipk) |
| ASUS · ARMv7 · Entware `armv7-2.6` / `armv7-3.2` | [Download IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_armv7.ipk) |
| OpenWrt 25.12 · `aarch64_cortex-a53` | [Download APK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-native_1.3.2-r164_aarch64_cortex-a53.apk) |
| Keenetic / Netcraze · `aarch64-3.10` | [Download archive](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-keenetic-netcraze-build164-offline_aarch64-3.10.tar.gz) |
| Keenetic / Netcraze · `mipsel-3.4` | [Download archive](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-keenetic-netcraze-build164-offline_mipsel-3.4.tar.gz) |

On Entware run `/opt/bin/opkg print-architecture`. On OpenWrt check the release and `DISTRIB_ARCH` in `/etc/openwrt_release`. For manual installs, compare the SHA-256 against `SHA256SUMS` from the same release.

For Keenetic Extra KN-1711, choose `mipsel-3.4`. Keep your current ext4 Entware USB drive connected. [Release guide](CANDIDATE.en.md).

<a id="verify-download"></a>

## Verify the download on your computer

Save [SHA256SUMS](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/SHA256SUMS) and your package in one folder. From that folder run one of these commands. Replace `FILE` with the full filename. Match all 64 characters against the corresponding entry in the list. If they differ, download the file again before installing.

| System | Command |
| --- | --- |
| Windows PowerShell | `Get-FileHash -Algorithm SHA256 -LiteralPath ".\FILE"` |
| Linux | `sha256sum "./FILE"` |
| macOS | `shasum -a 256 "./FILE"` |
