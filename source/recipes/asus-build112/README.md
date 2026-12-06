# ASUS Build 112 final archive recipe

Run `repack-asus.py` from a private workspace with Python and OpenSSL. The inputs are the signed ASUS Build 112 seed directory, the integrated `source/project` tree, and its production Vite output. The recipe checks the signed seed artifacts, the pinned API and HTML content, and every carried-forward archive member.

```sh
mkdir out
python3 repack-asus.py --seed /path/to/signed-seed-assets \
  --source /path/to/source/project --dist /path/to/production-vite-dist --out out
(cd out && sha256sum -c SHA256SUMS)
```

The assembly replaces the panel HTML, Vite CSS and JavaScript assets, and the canonical `webui/web/public/update-api.php`. The original control archive, application resources, target scripts, and ASUS device-profile payload are carried forward byte-for-byte. The archived `index.php` comes from the device-profile package overlay and includes the authenticated VPN and group commands. The generic Vite copy of `index.php` is an input to that overlay.

To regenerate that ASUS-specific dispatcher and group files from sources, copy the four files in `asus-device-source-overlay/` to a scratch copy of `source/project/experimental/device-profiles/` using their original basenames. Use the existing `package_payload.integrate(payload, 'asus-entware')` routine to generate the ASUS dispatcher and service hooks. Its sibling `source-provenance.json` records exact expected SHA-256 digests of the variants and generated hooks. Keep the common and OpenWrt source trees separate from these ASUS variants.
