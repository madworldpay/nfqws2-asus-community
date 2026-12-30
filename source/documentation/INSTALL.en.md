# Installation and removal

[Русский](INSTALL.md) · [Home](README.en.md) · [Build 160](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build160)

[Select a Build 160 file](DOWNLOADS.en.md) · [Verify SHA-256](DOWNLOADS.en.md#verify-download) · [Keep settings when updating](PACKAGE-UPDATES.en.md#device-mode)

If the router can reach GitHub, start with the [common installation command](QUICKSTART.en.md#install-command). It detects the firmware and architecture and chooses the matching package.

<a id="asus-entware"></a>

## ASUSWRT-Merlin / Entware

### Before installation

Back up your ASUS settings.

**If Entware is already working in `/opt`, continue with the installation command.**
On a fresh ASUSWRT-Merlin installation, prepare Entware first:

1. Connect a USB drive with a Linux filesystem — normally ext4; ext2/ext3 also work. Save any files you need before formatting the drive.
2. Enable SSH for the local network under **Administration → System**, then connect to the router using your ASUS administrator account.
3. Run `amtm` over SSH, choose `ep` and wait for Entware installation to finish.
4. Press `e`, then Enter, to leave `amtm` and return to the same SSH shell. Check Entware with `/opt/bin/opkg print-architecture`.

| Entware architecture | IPK |
|---|---|
| `armv7-2.6` / `armv7-3.2` | ARMv7 |
| `aarch64-3.10` | AArch64 |

[Official Entware setup guide](https://github.com/Asuswrt-Merlin/asuswrt-merlin.ng/wiki/Entware).

### Install with one command

Open the [common installation command](QUICKSTART.en.md#install-command) and paste it into the router’s SSH shell. The installer selects the ASUS package and verifies its SHA-256 digest. Allow at least 128 MB of free space in Entware and 32 MB of available RAM.

Start NFQWS2 from the panel after setup. Updates preserve your settings and service state. To check a downloaded installer, run `sh install.sh --check`.

### Install an IPK

This is the manual installation method. Transfer the file using WinSCP/SCP
or copy it to USB through Samba in your normal file manager.
[File Explorer transfer and USB path mapping](MANUAL-INSTALL.en.md#2-transfer-it-to-the-router).

Verify the downloaded file's SHA256 against the release's `SHA256SUMS`,
copy the IPK to `/opt/tmp/nfqws2-asus.ipk` and run:

```sh
NFQWS_ASUS_NO_START=1 /opt/bin/opkg install /opt/tmp/nfqws2-asus.ipk
```

Processing stays off until setup. Dependencies are installed from Entware.

### First run

Open `http://ROUTER_IP:90`.

Sign in as the ASUS administrator. A separate panel password set earlier remains valid. If sign-in fails, [check the account in Quick start](QUICKSTART.en.md#first-login).

Enter a new panel password twice on ASUS or OpenWrt. To remove the prompt, choose **Disable password** and confirm. Two empty fields keep the current sign-in mode. Restrict panel access to your local network.
On ASUS and OpenWrt, change the panel password in the web interface. To remove the password prompt, select **Disable password** and confirm. Two empty fields keep the current sign-in mode. Restrict panel access to your local network.

**ARK check** offers preparation with a backup only when needed.
Reboot manually to apply it.

Select WAN, clients and a strategy, then save settings. If needed,
open SmartDNS and follow **Check profile → Connect → confirm**.
Then start NFQWS2 and test the service from a client.
IPv6 processing is off by default; this does not disable IPv6 in the firmware.

### Stop or remove

To stop temporarily:

```sh
/opt/etc/init.d/S51nfqws2 stop
```

Save your profile before removal. If SmartDNS is connected, click
**Restore previous DNS** first. To restore the original ARK configuration,
restore its backup before removing the panel. Then run:

```sh
/opt/bin/opkg remove nfqws2-asus
```

The package removes its rules and services. Settings, lists and logs are retained
for reinstallation; Entware and its shared dependencies remain.
If a required configuration file is missing, the package restores the current template
and only the missing default lists needed by that template. Existing files are retained.
If stopping fails, save diagnostics and investigate the cause; do not use force.

If the web panel is unavailable, restore the previous DNS over SSH:

```sh
/opt/bin/nfqws2-smartdns-control status
/opt/bin/nfqws2-smartdns-control rollback
```

After DNS restoration is confirmed, use the standard removal command above. The router retains settings for reinstallation. If restoration returns an error, keep the command output for diagnosis. To update the existing installation, use the [standalone SSH installer](QUICKSTART.en.md), which verifies the release signature.

<a id="keenetic"></a>

## Keenetic and Netcraze

Enable **OPKG → Kernel modules for Netfilter** in the router’s own settings. On older firmware, select IPv6 if the component is hidden.

Use an external USB drive formatted as ext4 for Entware. Enable the OPKG component and select this drive in the router settings. Once Entware is installed, connect to its SSH shell as `root`. For manual installation, run `opkg print-architecture` to identify the package you need. [Prepare a USB drive for Netcraze](https://support.netcraze.ru/ultra/nc-1812/en/20980-installing-the-entware-repository-on-a-usb-drive.html) · [Quick start](QUICKSTART.en.md#install-command) · [Packages for manual installation](DOWNLOADS.en.md#keenetic).

Sign in as the **Entware** administrator using the same credentials as for Entware SSH. Change the password with `passwd` if needed. These panels do not have a separate password button. [Check access](QUICKSTART.en.md#first-login).

Use your current Entware USB drive for routine updates. If the panel or installer reports incompatible permissions on Entware system directories, keep the current drive and note the drive and startup script selected in OPKG. Set up Entware and the panel on a separate ext4 USB drive. Back up the settings and lists you need before transferring them, then check your services on the new drive. To return to the original setup, select the previous drive and startup script in OPKG.

Open `http://<router-address>:90/nfqws-community/` on your home network. To remove the community panel, run `opkg remove nfqws2-keenetic-community` in Entware. The `nfqws2-keenetic` package manages the stock NFQWS2 service.

## OpenWrt

Connect to the router over SSH as `root` and run the [common installation command](QUICKSTART.en.md#install-command). The installer selects a native OpenWrt package.

After installation, open the panel address, select devices and a strategy,
save settings and start NFQWS2. To stop: `/etc/init.d/nfqws2-native stop`.
Before removal, save your profile and restore the previous DNS through SmartDNS.
Remove with `apk del nfqws2-native`.

[Project documentation](README.en.md#documentation).
