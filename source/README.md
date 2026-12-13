# Build 128 source distribution

This distribution includes the community project, universal installer, upstream source archives, build recipes and license notices for ASUS/Entware, native OpenWrt, Keenetic and Netcraze. See the [localized installation guide](documentation/INSTALL.md) and [release notes](documentation/release-notes.md) for this candidate.

- `project/` contains the build source, tests, static resources, exact input manifests and licenses.
- `installer/` contains the universal installer and the Keenetic staging and offline installation tools.
- `sources/` contains upstream source archives and verified engine inputs. Historical sources are retained for attribution and legacy targets.
- `recipes/` contains build recipes and historical vendor source and configuration snapshots. `metadata/build128-source.json` identifies the current inputs and frontend outputs.

Run `sha256sum -c SHA256SUMS` from this directory. The archive uses deterministic file order, permissions, ownership and timestamps. Seven engine targets remain pinned by `project/core/engine-release.json`. The separate [Keenetic build instructions](BUILD-KEENETIC.md) describe the v1.5.3 provider inputs and signed offline pair format.

Package assembly consumes six hash-pinned prebuilt ASUS helper inputs identified in `metadata/build128-source.json` and `project/asus/release-features.json`. Corresponding native helper sources were unavailable in this source snapshot. The assembly instructions therefore cover package reproduction from the supplied inputs.

Join `sources/linux-merlin-26e1f3f1-kernel-sdk.tar.gz.part-*` in filename order before running the [legacy kernel module recipe](recipes/legacy-module/README.md). The complete archive hash is in `metadata/kernel-archive-parts.json`.
