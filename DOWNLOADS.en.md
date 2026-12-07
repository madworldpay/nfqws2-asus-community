# Downloads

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

The panel uses the `nfqws2-keenetic` service. It requires Entware and the stock `nfqws-keenetic-web` web interface version `3.0.24` or later.

For an offline update from the published panel `1.5.2+b112-5`, download [`nfqws2-keenetic-netcraze-build114-offline.tar.gz`](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build114/nfqws2-keenetic-netcraze-build114-offline.tar.gz). The installer selects the correct Entware architecture from the bundled IPKs. [Manual installation](PACKAGE-UPDATES.en.md#manual-install)

To install or move from an earlier revision, run the [universal installer](README.en.md#install-command) over SSH. It verifies the packages and installs the matching pair. Run `opkg print-architecture` to find your architecture. If an entry ends in `_kn`, use the corresponding base architecture.

Choose the panel (`nfqws2-keenetic-community_` prefix) and service (`nfqws2-keenetic_` prefix) from the same signed pair. Available Entware architectures are `aarch64-3.10`, `mips-3.4`, and `mipsel-3.4`. [Latest release files](https://github.com/madworldpay/nfqws2-asus-community/releases/latest#assets).

Keenetic specifies MIPSEL for the KN-1711. [Keenetic instructions for the KN-1711](https://support.keenetic.com/carrier/kn-1711/en/20980-installing-the-entware-repository-on-a-usb-drive.html).

After installing, open `http://<router-address>:90/nfqws-community/`.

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
[Sources in the repository](source/).

[Project documentation](README.en.md#project-guides).
