# Component origins

[Русский](UPSTREAM.md) · [Home](README.en.md) · [Build 162](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build162)

Build 162 uses [DPI Detector alpha.22](https://github.com/Runnin4ik/dpi-detector/releases/tag/v5.0.0-alpha.22). [How to read DNS results](DPI-DETECTOR.en.md#dns-results).

<a id="entware-web"></a>
## Keenetic and Netcraze web package

Fresh Keenetic and Netcraze installs in Build 162 use the [vendor web package 3.1.5](https://github.com/nfqws/nfqws-keenetic-web/releases/tag/v3.1.5). The installer checks the package SHA-256 and stops if the owner edited the existing web entry.

[Tested hardware](COMPATIBILITY.en.md) · [Build 162 source manifest](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/source/metadata/build162-source.json) · [Authors and licenses](THIRD-PARTY-NOTICES.txt)

Build 162 uses Keenetic/Netcraze community core `1.6.2+community158-1`, based on [nfqws2-keenetic v1.6.2](https://github.com/nfqws/nfqws2-keenetic/releases/tag/v1.6.2), commit `65bf522639ab2bf7e295cdbac47b59177ba92805`. The panel version is `1.6.2+b162-6`. The engine stays on the verified zapret2 1.0.9 and provider 1.5.4 Lua inputs. Source archive: `source/sources/provider162-source.tar.gz`. The upstream sources and compatibility inputs remain pinned in the source archive.

The beta strategy tools use the stock Zapret 2 execution-plan interface. We also reviewed the automatic strategy-selection ideas in [Zapret GUI 22.0.0.9](https://github.com/zapret-discordyoutube/zapretgui/releases/tag/22.0.0.9).


The [engine manifest](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/source/project/core/engine-release.json) records the exact Build 162 inputs.


Full notices: [THIRD-PARTY-NOTICES.txt](THIRD-PARTY-NOTICES.txt).
[Release status](DOWNLOADS.en.md).

## Component licenses

The MIT license in [LICENSE](LICENSE) applies to our adaptation code. Third-party components
retain their own licenses and copyright notices.

NFQWS2 Keenetic, WebUI Keenetic, zapret2, and DPI Detector retain their MIT notices.
BusyBox and the legacy kernel module use GPLv2; netfilter libraries use GPLv2/LGPLv2.1.
lighttpd uses BSD-3-Clause. LuaJIT, musl, Rust, and the interface dependencies
retain their own notices. SmartDNS uses GPLv3; versions for the different platforms are described below.
The full list of attributions and terms is preserved in [THIRD-PARTY-NOTICES.txt](THIRD-PARTY-NOTICES.txt).

## Origins and changes

This is an independent community adaptation for ASUS/Entware and OpenWrt, not an official
package from ASUS, Entware, or the authors of the original projects.

For new SmartDNS installations on ASUS and supported Keenetic/Netcraze targets, the installer selects official [Release48.5](https://github.com/smartdns/smartdns/releases/tag/Release48.5). An existing Release48.4 installation is preserved by a panel update. Optional ARM, AArch64 and MIPSel downloads are pinned in `source/project/support/smartdns-catalog.json`; stock provider installation/init scripts are not executed. SmartDNS retains GPLv3 and its upstream notices.

The **native OpenWrt package** uses the system PHP, uhttpd, and firewall4.
SmartDNS comes from official OpenWrt packages for the supported release. Enable the component separately
in the panel. See the exact inputs and SHA256 checksums in [smartdns-assets.json](https://github.com/madworldpay/nfqws2-asus-community/blob/main/source/project/openwrt/smartdns-assets.json).
The corresponding sources and recipe snapshots are included in the release archive:
[sources](https://github.com/madworldpay/nfqws2-asus-community/blob/main/source/metadata/openwrt-smartdns-sources.json),
[OpenWrt recipes](https://github.com/madworldpay/nfqws2-asus-community/blob/main/source/recipes/openwrt-smartdns/README.md).
The native package does not include the legacy ASUS kernel module or the private Entware runtime.

For the OpenWrt 25.12 Cortex-A53 candidate, we verified [SmartDNS 48.5-r1](https://downloads.openwrt.org/releases/25.12.6/packages/aarch64_cortex-a53/packages/smartdns-48.5-r1.apk) against the signed OpenWrt indexes. The version and revision stayed the same. Eight bytes in the build date and time changed in the executable. The candidate pins both new hashes. Startup, A and AAAA responses and restart passed on isolated emulated ARM64. Physical hardware verification is pending.

- `core/`: https://github.com/nfqws/nfqws2-keenetic — imported commit
  `afd9f6a8a1be6b7ca28afc722a1be81946c41c6b`, package v1.3.3; MIT, original attribution preserved.
- `webui/`: https://github.com/nfqws/nfqws-keenetic-web — imported commit
  `c225df3`; MIT, original attribution preserved. The interface has been adapted for ASUS.
- Build 162 uses zapret2 **1.0.9** at `7ed891086e276c9b749825d4d4b4d4e23180a593`.
  The engine manifest in `source/project/core/engine-release.json` pins the binaries,
  the matching Lua files and one provider patch by SHA-256.
- The current Keenetic/Netcraze core follows upstream v1.6.2 as described above. The pinned Lua inputs come from **nfqws2-keenetic v1.5.4**, commit `c879bccdbed30c9f482dda4d625c63bd8018961c`. New installations use the vendor web panel 3.1.4. [Provider source](https://github.com/nfqws/nfqws2-keenetic/tree/c879bccdbed30c9f482dda4d625c63bd8018961c). The MIT notices are included.
- lighttpd 1.4.85-1 and mod_cgi of the same version come from Entware armv7sf-k3.2/aarch64-k3.10
  (BSD-3-Clause). They are installed at private paths, without the standard S80lighttpd.
  Sources: https://github.com/lighttpd/lighttpd1.4/tree/lighttpd-1.4.85
  Entware recipe: https://github.com/Entware/entware-packages/tree/ba369d808393304d947df07b4c8d193b19de1513/net/lighttpd
  mod_rewrite and mod_setenv are built into this binary.
- For Entware `armv7sf-k2.6`, private BusyBox
  1.36.1-1b and lighttpd/mod_cgi 1.4.71-1 have been added to the ARMv7 package. Sources:
  https://busybox.net/downloads/busybox-1.36.1.tar.bz2 and
  https://download.lighttpd.net/lighttpd/releases-1.4.x/lighttpd-1.4.71.tar.xz
  Historical BusyBox recipe, config, and patches:
  https://github.com/Entware/Entware/tree/cb2ce7f6f062ed4342a686aa68d895d16ba91f64/package/utils/busybox
  https://github.com/Entware/Entware/blob/cb2ce7f6f062ed4342a686aa68d895d16ba91f64/configs/armv7-2.6.config
  lighttpd recipe:
  https://github.com/Entware/entware-packages/tree/473cdf322ba2ad0a50079ce85e110fcb3770943e/net/lighttpd
  The BusyBox sources, configurations, patches, and Entware recipes are included
  in the release source archive.
- Exact URLs and SHA256 checksums of binary inputs are recorded in `asus/assets.json`.
  The build refuses to use a file with a mismatched checksum.
- BusyBox 1.38.0-5 from Entware (GPL-2.0) is used as a private shell
  and set of utilities for this service only. Global Entware symlinks are unchanged.
  This removes the dependency on the limited ASUS shell and the first-installation error
  in the standard BusyBox, whose preinst already requires `/opt/bin/busybox`.
  BusyBox sources: https://busybox.net/downloads/busybox-1.38.0.tar.bz2
  Entware build: https://github.com/Entware/Entware/tree/e5da3bb34ba6df7426aeccc82ba68555a913fe36/package/utils/busybox
- Frontend dependency license notices are added to the combined package
  from the modules installed according to `yarn.lock`.

ASUS changes: a separate service, NFQUEUE rules, WAN and client selection,
model and kernel capability checks, recovery through cru, a separate
web server, ASUS authentication, disabled Keenetic updates, and IPK packaging.
The UI/API domain check has been removed from the ASUS version. IPv6 is available as a separate
option, disabled by default; the arguments preserve upstream IPv4/IPv6 binding.
The built-in Lua scripts are included in the package; custom ASUS adapters are supplied separately.
The way the ARMv7 binary is supplied is detailed above.
The project owner's personal names and contact details are not added to the metadata.

For the exact RT-AC87U / Merlin 384.13_10 combination, the ARMv7 package contains an additional
`nfnetlink_queue.ko` from Linux 2.6.36 GPLv2. The `nfnetlink_queue.c` source is
unchanged: [Merlin commit 26e1f3f17a2f29ba7cb9013c67142f8a8c8adfd7](https://github.com/Asuswrt-Merlin/asuswrt-merlin.ng/tree/26e1f3f17a2f29ba7cb9013c67142f8a8c8adfd7/release/src-rt-6.x.4708/linux/linux-2.6.36).
The project preserves the source, COPYING, configuration, Module.symvers, flags,
and reproduction recipe in `asus/legacy/rt-ac87u-384.13_10/`.
The loader checks the model, firmware release, architecture, and stock files;
vermagic/MODVERSIONS checks have not been weakened. This module is not in the AArch64 package.

ASUS browser favicon: https://www.asus.com/favicon.ico (PNG supplied by ASUS; ASUS trademark belongs to ASUSTeK, no endorsement implied).

DPI Detector: https://github.com/Runnin4ik/dpi-detector, MIT. Optional binaries are pinned to v5.0.0-alpha.22 / 92b83fd2e326bc4bc3c1e7532410dcc906073eff. The original notice is in support/dpi-detector-MIT.txt; the catalog of URLs, SHA256 checksums, and sizes is in support/dpi-catalog.json. For `armv7-2.6`, the ARM package contains a compatible ARMv5TE soft-float build of the same unchanged sources; the algorithms have not been changed. The file is supplied as non-executable data and activated after consent, with SHA256, ELF, and version checks. For `armv7-3.2` and AArch64, the official downloadable files are preserved; postinst does not run DPI. Recipe and tools: `asus/dpi/legacy/README.md` and `build.py`.

Engine 1.0.9 and matching Lua are supplied on all supported platforms. The engine manifest records the provider patch. Saved configurations must still pass engine validation.

## Libraries and additional notices

The engine recipe includes LuaJIT/OpenResty, musl, zlib, and netfilter libraries:
libmnl1.0.5 (LGPLv2.1), libnfnetlink1.0.2, and libnetfilter_queue1.0.5 (GPLv2).
For the compatible DPI build, notices have been added for 173 source Rust dependencies,
the Rust1.98.1 standard library, and musl from Zig0.13.0.
433 frontend notice files are preserved unchanged in the IPK.

The complete LICENSE and THIRD-PARTY-NOTICES are included in the IPK. The provider’s official 1.3.3 engines for all seven families use static zlib 1.4; its pinned source archive and provenance checks are documented in `source/recipes/nfqws2/README.md` and `source/metadata/engine-provenance.json`. The older zlib 1.3.2 archive is retained only for legacy source test fixtures. The musl 1.2.5 and GCC 15.2.0 Runtime Library Exception notices are retained.

The release source archive contains the ASUS code, component sources, configurations,
patches, and recipes. The exact build was reproduced for the 87U module; a full rebuild of all
external libraries is not claimed. [Download the sources](DOWNLOADS.en.md).

[Project documentation](README.en.md#documentation).

## Entware source snapshots

Modern ARM Entware packages use BusyBox **1.38.0-5**, lighttpd/mod_cgi **1.4.85-1**, and PHP sockets **8.4.27-1**. Legacy armv7-2.6 pins are retained separately. The exact upstream archives, Entware recipes, configurations and hashes are described in the [Entware recipes](https://github.com/madworldpay/nfqws2-asus-community/blob/main/source/recipes/entware-build111/README.md). MTProto inputs: [dependency selection](https://github.com/madworldpay/nfqws2-asus-community/blob/main/source/project/docs/MTPROTO-DEPENDENCIES.md).
