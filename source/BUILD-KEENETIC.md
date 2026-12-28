# Building Keenetic and Netcraze packages

Build 158 pairs panel `1.6.2+b158-6` with core `1.6.2+community158-1`. Build 156 is the public rollback baseline (panel `1.6.2+b156-5`, core `1.6.2+community156-1`). The local Build 157 test pair uses panel `1.6.2+b157-6` with that same older core. Each offline archive requires the exact installed pair as its rollback input. The supported targets are `aarch64-3.10` and `mipsel-3.4`.

After packaging, extract the data payload of each core into its own temporary directory. From the project root run `sh keenetic/test-firewall-confirm.sh "$root/opt/etc/init.d/S51nfqws2" "$root/opt/etc/ndm/netfilter.d/100-nfqws2.sh"` with `root` set to that directory. The test substitutes local stubs for the firewall and process checks. On a device, check that the service was running before the event, that its rules have returned after the network stabilizes, and that stopping it during recovery leaves it stopped.

The current provider source is in `sources/provider162-source.tar.gz`, the web source in `sources/web314-source.tar.gz`. The engine is zapret2 1.0.9. Its exact binary input retains the original generation number 129.

Use Python 3, a Vite 7-compatible Node.js and the project-pinned Yarn. Download the original provider 1.6.2 IPK for each required architecture and `nfqws-keenetic-web_3.1.4_all_entware.ipk` from their official GitHub releases into `vendor/`. The builder checks their hashes. Copy `sources/zapret2-1.0.9-verified-build129.tar.gz` into `vendor/` unchanged. The builder also requires the signed profile catalog snapshot and its public verification key from the project.

```sh
cd project/webui/web
node .yarn/releases/yarn-4.12.0.cjs install --immutable
node .yarn/releases/yarn-4.12.0.cjs vite build --base=/nfqws-community/
cd ../..
python3 -B keenetic/build.py --cache ../vendor --dist webui/web/dist --output ../packages --arch aarch64-3.10 --arch mipsel-3.4 --strategy-tools-beta
```

The signing key stays outside the source distribution. See [migration and rollback checks](project/docs/KEENETIC-PAIR-UPDATE.md).

## Manual update archives

The maintainer’s offline archive builder checks a complete three-row signed matrix for backward compatibility. To reproduce this step, build all three pairs internally by omitting the two `--arch` options. Supply the original signed `keenetic-pairs.tsv` and `keenetic-pairs.tsv.sig` and all matching packages in each input directory. Only the two supported targets receive new downloads. The compatibility row for big-endian MIPS is internal. Keep using Build 128 on those devices.

From `source/`, run the builder with Python 3.11 or later and OpenSSL.

```sh
for architecture in aarch64-3.10 mipsel-3.4; do
  python3 -B installer/build-keenetic-offline-bundle.py \
    --candidate /path/to/candidate-assets \
    --rollback /path/to/previous-assets \
    --output /path/to/publication-assets \
    --architecture "$architecture" || exit 1
done
```

Each archive includes the matching packages and their rollback pair. Test offline installation and rollback on failure. Compare lists, groups, drafts and service state. Test the panel’s Update button with the same IPKs. See [downloads](documentation/DOWNLOADS.en.md#keenetic).
