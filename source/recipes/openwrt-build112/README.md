# OpenWrt Build 112 source input

Build the production Vite interface with base `/`, then use `project/openwrt/build.py` with the inputs pinned in `assets.json`, `smartdns-assets.json` and the engine manifest. The native packager generates the platform-specific device-profile dispatcher from the corresponding source.

Use the 31 files referenced by the signed profile catalog manifest as packaging inputs. The published catalog directory can also contain historical files outside that manifest. Omit the unreferenced `community/rabbit-respect-once.webp` from the copied Vite public tree for this build.
