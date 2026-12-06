# Build 112 · Keenetic and Netcraze

The Build 112 pair is core `1.5.2+community112-1` and panel `1.5.2+b112-5`. The older compatibility bridge is panel `1.3.3+b111-3` over core `1.3.3+community108-1`. The engine is zapret2 1.0.8, independently pinned in `project/core/engine-release.json`.

The [source input notes](recipes/keenetic-build112/README.md) identify the exact platform-specific file inventory for these packages.

Use Python 3, a Vite 7-compatible Node.js and the project-pinned Yarn. Download the original provider 1.5.2 IPK for each of `aarch64-3.10`, `mips-3.4`, `mipsel-3.4`, and `nfqws-keenetic-web_3.0.24_all_entware.ipk`, from their official GitHub releases into `vendor/`. Exact hashes are checked by `project/keenetic/build.py`. Copy `sources/zapret2-1.0.8-verified-build110.tar.gz` into `vendor/` unchanged. The builder also requires the signed profile catalog snapshot and its existing public verification key from the project.

```sh
cd project/webui/web
node .yarn/releases/yarn-4.12.0.cjs install --immutable
node .yarn/releases/yarn-4.12.0.cjs vite build --base=/nfqws-community/
cd ../..
python3 -B keenetic/build.py --cache ../vendor --dist webui/web/dist --output ../packages
```

For the bridge, place the three exact normalized old `nfqws2-keenetic_1.3.3+community108-1_ARCH.ipk` inputs from Build 110 in `vendor/` and pass `--bridge`. Their hashes are pinned in `BRIDGE_CORE_SHA256`; the bridge does not regenerate or replace these old cores. Only the bridge selects the three checked compact artwork copies in `keenetic/bridge-artwork/`; no image encoder is required at build time. Final panels retain the full artwork. Run `python3 -B keenetic/build.py --help` for the supported selection flags.

The private release signing key is not part of this source distribution. Package construction and signed release-channel publication are distinct steps. See `project/docs/KEENETIC-PAIR-UPDATE.md` for migration and rollback checks.
