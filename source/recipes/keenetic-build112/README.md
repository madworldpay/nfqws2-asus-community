# Keenetic Build 112 source input

The three `b112-5` panels package the copies of these two OpenWrt modules that were present when the Keenetic images were built. Keenetic uses the Entware update handler. For exact reproduction, copy the two files to `project/webui/web/public/` in your Keenetic build tree before making the production Vite output. Use the 31 files referenced by the signed profile catalog manifest and omit the unreferenced `community/rabbit-respect-once.webp` from the copied Vite public tree.
