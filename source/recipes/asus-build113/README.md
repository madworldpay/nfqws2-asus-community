# Build 113 ASUS SmartDNS package overlay

The shared `project/webui/web/public/smartdns-connect.php` is the input that was checked and used for the native OpenWrt and Keenetic/Netcraze packages. Its SHA-256 is `3cdbd31cef3ec9d8476c6070da485d27a357737c435a699fb3dc804363afa662`. Those platforms retain that exact file and their already-verified packages.

The ASUS runtime uses the managed forwarding pointer in its protected JFFS directory. Render the ASUS package's exact PHP input from the shared source:

```sh
python3 -B recipes/asus-build113/render-smartdns-connect.py \
  --platform asus \
  --source project/webui/web/public/smartdns-connect.php \
  --output /private/staging/smartdns-connect.php
```

The renderer checks both the exact common source and the expected ASUS output SHA-256 `c037dfec268e323891abca9a8a3d16f6ef9c093c1ab8d0ff6978bf66b84d06c3`. Use the resulting bytes for `opt/share/nfqws-asus-web/smartdns-connect.php` in both ASUS IPKs. The package source also supplies the seven updated, ASUS-private SmartDNS runtime files under `project/asus/smartdns/`. Keep the stock ABI-specific package files, package control hooks and pilot helpers. Recompute the control `Installed-Size` field if the data byte count changes.

Refresh the ASUS recovery block of the universal installer with the same PHP:

```sh
python3 -B recipes/asus-build113/prepare-asus-installer.py \
  --project project \
  --base-installer installer/install.sh \
  --asus-php /private/staging/smartdns-connect.php \
  --output /private/staging/install.sh
```

The installer recipe builds twice, compares the results and verifies the PHP embedded for ASUS. OpenWrt and Keenetic installer blocks remain byte-identical.
