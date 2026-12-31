# NFQWS2 Community source

For the exact Build 162 sources, use the [release tag](https://github.com/madworldpay/nfqws2-asus-community/tree/build162/source). The main branch may contain later changes. Its checksums cover the current files. Download [release packages](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build162) together with the SHA256SUMS file from the same release.

This distribution includes the community project, universal installer, upstream source archives, build recipes and license notices for ASUS/Entware, native OpenWrt, Keenetic and Netcraze. See the [localized installation guide](documentation/INSTALL.md) and [release notes](documentation/release-notes.md) for this release.

- `project/` contains the build source, tests, static resources, exact input manifests and licenses.
- `installer/` contains the universal installer and the Keenetic staging and offline installation tools.
- `sources/` contains upstream source archives and verified engine inputs. Historical sources are retained for attribution and legacy targets.
- `recipes/` contains build recipes and historical vendor source and configuration snapshots. `metadata/build162-source.json` identifies the current inputs and frontend outputs.

Run `sha256sum -c SHA256SUMS` from this directory. The archive uses deterministic file order, permissions, ownership and timestamps. Seven engine targets remain pinned by `project/core/engine-release.json`. The separate [Keenetic build instructions](BUILD-KEENETIC.md) describe the v1.6.2 provider inputs and signed offline pair format.

Package assembly consumes six hash-pinned prebuilt ASUS helper inputs identified in `metadata/build162-source.json` and `project/asus/release-features.json`. Corresponding native helper sources were unavailable in this source snapshot. The assembly instructions therefore cover package reproduction from the supplied inputs.

Join `sources/linux-merlin-26e1f3f1-kernel-sdk.tar.gz.part-*` in filename order before running the [legacy kernel module recipe](recipes/legacy-module/README.md). The complete archive hash is in `metadata/kernel-archive-parts.json`.

The current web provider source is in `sources/web315-source.tar.gz`. Build 162 targets ASUS AArch64 and ARMv7, OpenWrt 25.12 aarch64_cortex-a53 APK, and Entware aarch64-3.10 and mipsel-3.4 on Keenetic and Netcraze. Use the `--strategy-tools-beta` option of `project/asus/build.py`, `project/openwrt/build.py` and `project/keenetic/build.py` for all five selected targets. Earlier inputs and instructions are retained as historical references.

The optional media observer source is under `project/asus/orchestrator-media/`. AArch64 and MIPS use the pinned Go compiler from its manifest. The ARMv7 observer is built with a Linux 2.6/uClibc-compatible ARM compiler, as recorded in `bin/manifest.json`. The [media observer build inputs](recipes/media-observer/README.md) include source references, license texts and a relinkable ARM object.
