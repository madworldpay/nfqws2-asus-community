# Downloads

See the [installation guide](INSTALL.en.md) and [Build 128 release notes](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build128).

**[Latest release](https://github.com/madworldpay/nfqws2-asus-community/releases/latest)**

[Install with one command](QUICKSTART.en.md#install-command). Use the table if you prefer to choose the file manually.

| Installation environment | Which package to choose |
| --- | --- |
| ASUSWRT / Merlin with Entware already installed | `nfqws2-asus_…_armv7.ipk` or `nfqws2-asus_…_aarch64-3.10.ipk`, according to the Entware architecture |
| Keenetic or Netcraze with Entware | [Choose packages](#keenetic) for your installed Entware architecture |
| OpenWrt 24.10 | `nfqws2-native_VERSION_ARCHITECTURE.ipk`, matching the exact `DISTRIB_ARCH` |
| OpenWrt 25.12 | `nfqws2-native_VERSION_ARCHITECTURE.apk`, matching the exact `DISTRIB_ARCH`; the signature is checked by the native OpenWrt installer |

The native file's extension identifies the OpenWrt series, and its name contains the architecture;
check both against `cat /etc/openwrt_release`. The ASUS model alone does not determine the package:
different firmware can run on the same model.

<a id="keenetic"></a>

## Keenetic and Netcraze

Run the [universal installer](README.en.md#install-command) over Entware SSH for installation and updates with Internet access. The installer selects the files for your router.

To update Build 114 to Build 128 without Internet access, download one archive for your Entware architecture. The router needs the published Build 114 pair, including its matching NFQWS2 core and working Entware dependencies. Run `opkg print-architecture` to check it. For an entry ending in `_kn`, use the corresponding base architecture.

| Entware architecture | Build 128 offline archive |
| --- | --- |
| `aarch64-3.10` | [Download](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build128/nfqws2-keenetic-netcraze-build128-offline_aarch64-3.10.tar.gz) |
| `mips-3.4` | [Download](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build128/nfqws2-keenetic-netcraze-build128-offline_mips-3.4.tar.gz) |
| `mipsel-3.4` | [Download](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build128/nfqws2-keenetic-netcraze-build128-offline_mipsel-3.4.tar.gz) |

Keenetic Extra KN-1711 uses MIPSEL. Follow the [offline update steps](PACKAGE-UPDATES.en.md#manual-install) once the archive is on the router. Open the panel at `http://<router-address>:90/nfqws-community/` after installation.

## ASUS and OpenWrt

For **ASUS/Entware**, choose an IPK according to the Entware architecture:

| Entware architecture | Filename suffix |
|---|---|
| `armv7-2.6` / `armv7-3.2` | `_armv7.ipk` |
| `aarch64-3.10` | `_aarch64-3.10.ipk` |

Packages include NFQWS2 and the panel in Russian and English. On ASUS, you can install SmartDNS separately using the panel. OpenWrt packages include SmartDNS, which you can enable in the panel.

Verify checksums against the `SHA256SUMS` file from the same release as your package. [Release files](https://github.com/madworldpay/nfqws2-asus-community/releases/latest#assets).
The source archive ending in `_source.tar.gz` is available alongside the IPK files in each
release. For your installed version, choose the sources from the same release.
[Sources in the repository](source/README.md).

[Project documentation](README.en.md#project-guides).
