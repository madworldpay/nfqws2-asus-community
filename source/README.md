# Build 114 source distribution

This tree contains the Build 114 community project, installer, upstream source archives, build recipes and license notices for ASUS/Entware, native OpenWrt, Keenetic and Netcraze. Current user instructions are in the root of the exact [build114 tag](https://github.com/madworldpay/nfqws2-asus-community/tree/build114).

- `project/`: community code, static resources, tests, exact input manifests and licenses; no local caches or installed dependencies.
- `installer/`: the Build 114 universal installer, Keenetic staging action and offline installer.
- `sources/`: upstream source distributions and the exact verified engine input archive. Historical sources are retained for legacy targets and attribution; current engine selection is `project/core/engine-release.json`.
- `recipes/`: engine/module/DPI recipes and the Build 111 Entware source/config snapshot.
- `metadata/`: provenance and file hashes. `engine-provenance-provider133-historical.json` records historical provider binaries, not the current engine.
- `documentation/`: localized release documentation snapshot.

Run `sha256sum -c SHA256SUMS` from this directory. The deterministic release source archive preserves modes and contents, normalizes ownership and timestamps, sorts members and omits the gzip filename/time header. It excludes Git state, node_modules, caches, private signing keys, router configuration and operational receipts.

For Keenetic builds see [BUILD-KEENETIC.md](BUILD-KEENETIC.md). For Entware dependencies see [recipes/entware-build111/README.md](recipes/entware-build111/README.md). Each component retains its license; the project MIT license does not replace third-party terms.

For the legacy kernel module, join `sources/linux-merlin-26e1f3f1-kernel-sdk.tar.gz.part-*` in filename order before running the recipe in `recipes/legacy-module/`. The expected complete archive hash is in `metadata/kernel-archive-parts.json`.

The embedded `project/UPSTREAM.md` and `project/THIRD-PARTY-NOTICES.txt` are kept byte-identical to the package build inputs for reproduction. Build 114 uses the pinned Build 112 dependencies listed in `metadata/build112-selection.json`. Build 114 source provenance and frontend output hashes are recorded in `metadata/build114-source.json`, the current root UPSTREAM documents and the documentation snapshot; historical statements inside retained build inputs do not override these manifests.
