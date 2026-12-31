# Update NFQWS2

[Русский](PACKAGE-UPDATES.md) · [Home](README.en.md) · [Build 163](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build163)

[Latest release](https://github.com/madworldpay/nfqws2-asus-community/releases/latest) · [Choose a package](DOWNLOADS.en.md) · [One-command installation](README.en.md#install-command)

<a id="current-build-and-device-profiles"></a>

## Choose an update method

- **The panel opens.** Use [the panel update](#panel-update).
- **The panel went offline during an update.** [Check the last operation](#panel-reconnect) before trying another method.
- **The panel was already unavailable before the update.** If the installer is idle, run the [installation command](README.en.md#install-command) over SSH.
- **The router cannot download from GitHub.** Download [the compatible package](DOWNLOADS.en.md) on a computer, transfer it using [SCP or WinSCP](#scp), and [install manually](#manual-install).

<a id="device-mode"></a>

### Active per-device profiles

**Panel 158 or later.** On ASUS and OpenWrt keep **Per device** enabled. Let profile changes finish. The panel saves assignments, the library and the draft. Check that the selected devices still have their strategies after updating.

**Upgrading from 156.** The installed panel checks your mode before it can load the fix. If the old panel requests Common mode, back up your assignments and draft. On ASUS and OpenWrt open **Devices → Advanced**, select **Common**, then save and apply. After installing 158, check your assignments and apply **Per device** again. Only take this step if the older panel requests it.

Keenetic and Netcraze hide the profiles tab. Back up your settings if your USB drive still contains a device library. [Files the panel preserves](CANDIDATE.en.md#devices).

<a id="panel-update"></a>

## Through the panel

1. Click **Check for updates**.
2. Select **Prepare package** to download and verify the compatible signed package.
3. Click **Install update** and wait for completion.

The panel may temporarily disconnect. Keep the existing settings and lists. On ASUS the updater backs up the settings and restores the previous service state. If SmartDNS was active, verify its restoration and DNS responses after updating.

**Dialog closed or timed out?** Reopen the panel, check the installed build and look at the last operation. Confirm that the selected build is installed and the last operation succeeded. If files or settings are still being checked, wait for the outcome. On failure select **Copy error** and [look up the code](CANDIDATE.en.md#diagnostics).

For Keenetic and Netcraze, see [upgrading from 162 to 163 and choosing an archive](#keenetic-162-to-163). On OpenWrt Build 153, [complete the one-time scheduler step](#openwrt-153-update).

During a background check, [the dialog](BUILD161.en.md#updates) keeps its height. An unfinished [feedback message](BUILD160.en.md#feedback) stays in the form.

For [SSH updates](BUILD162.en.md#updates), wait for the first command to finish even if preparation takes longer than 15 seconds.

Starting with Build 163, the [update indicator](BUILD163.en.md#updates) keeps the last confirmed step if the connection temporarily drops.

<a id="panel-reconnect"></a>

### ASUS · Update stays at 57% or the panel stops responding

**Wait a few minutes.** The installer stops the NFQWS2 web panel while replacing files. Your tab may still show the backup step at 57%. This is the last stage the browser received. The ASUS administration page may still work.

1. Leave the tab open. Until you know the result, avoid rebooting the router, restarting services or running the installer again.
2. If the screen stays unchanged, open the NFQWS2 panel in a new tab. Sign in again if prompted. If the panel still does not respond, give it time to start.
3. If the panel responds but still shows the old screen, reload without the cache. In [Firefox](https://support.mozilla.org/en-US/kb/keyboard-shortcuts-perform-firefox-tasks-quickly) and [Chrome](https://support.google.com/chrome/answer/157179?hl=en), press **Ctrl + Shift + R** or **⌘ + Shift + R** on a Mac. On a phone, try a private tab. If the private tab works, clear only the browser cache. Keep passwords, cookies and router settings.
4. Check the build number in the header and the result of the last operation. Once the update succeeds, there is no need to run it again. If SmartDNS was enabled, let the DNS check finish and confirm that websites open.

If the panel remains unreachable, record the start time, router model and last visible step. If an error appears, select **Copy error**. Share [diagnostic details](DIAGNOSTICS.en.md#report-158) in the [community chat](https://t.me/nfqws2AsusCommunityChat). Omit passwords and keys.

<a id="installer-recovery"></a>

### If preparing the update fails

First [save the code and operation ID](DIAGNOSTICS.en.md#report-158). For `download_failed`, check whether your computer can download the package. If it can, [transfer the file over SCP](#scp). For a profile application error, [check the device mode](#device-mode).

Wait for the current operation to end. Copy the error from the update dialog. Run the [current universal installer](README.en.md#install-command) or use the manual path below. For interrupted or unusually old ASUS installations, see the [recovery guide](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#installer-recovery).

On ASUS, if SmartDNS preparation was interrupted, follow the [DNS recovery guide](SMARTDNS.en.md#dns-recovery).

<a id="keenetic-156-to-158"></a>
<a id="keenetic-158-to-159"></a>
<a id="keenetic-159-to-160"></a>
<a id="keenetic-160-to-161"></a>
<a id="keenetic-161-to-162"></a>
<a id="keenetic-162-to-163"></a>

### Keenetic / Netcraze · Build 162 → 163

For **162 → 163**, the core and panel must target the same architecture. The core stays at `1.6.2+community158-1`. The panel moves from `1.6.2+b162-6` to `1.6.2+b163-6`. The archive contains the signed 162 pair for rollback. Check both versions after installation. If the journal already shows success, skip another installation.

On a connected router, use the usual panel Update button. For an offline update, extract the [Build 163 archive](DOWNLOADS.en.md#keenetic) for your Entware architecture into a separate directory on the USB drive, then run `sh ./install.sh --stage-panel-update "$PWD"` in that directory. Check for updates, prepare and install the package in the panel. Verify that the panel reports Build 163. The [manual installer](#manual-install) in the same archive can update when the panel is unavailable.

If you use Build 161, first follow the [161 → 162 instructions](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/PACKAGE-UPDATES.en.md#keenetic-161-to-162), then use the 162 → 163 bundle. For earlier builds follow the sequence in the previous guide.

<a id="keenetic-153-to-156"></a>

### Upgrading from 153 on Keenetic or Netcraze

Back up your settings. Follow the [153 → 156 guide](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#keenetic-153-to-156), then the [156 → 158 guide](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PACKAGE-UPDATES.en.md#keenetic-156-to-158). Continue with the [earlier offline bundles](#keenetic-162-to-163).

<a id="openwrt-153-update"></a>

### OpenWrt · Updating from Build 153

The universal installation command automatically addresses an update lock left by the scheduler in Build 153. If you are updating Build 153 through the panel or transferring an APK manually, first run this command once in the OpenWrt SSH shell, as root:

```sh
/usr/lib/nfqws2/strategy-automation-service.sh restart
```

Then use [the panel](#panel-update) or [manual package installation](#manual-install). Your automation preferences are retained.

<a id="manual-install"></a>

If the previous installation was interrupted and its release is unavailable, transfer the verified latest package via SCP or WinSCP and use the manual installation commands below. Install over the existing package to preserve settings.

## Manually

Use the package manager for ASUS and OpenWrt. On Keenetic and Netcraze, use the universal installer or the offline archive for your architecture. Open the release page, download the package for your firmware and architecture, and compare its SHA‑256 with the matching line in `SHA256SUMS`. Back up your settings and lists first. Wait for any update or recovery already running in the panel to finish.

<a id="scp"></a>

### Transfer the package with SCP or WinSCP

If the router cannot download the release, download the package and
`SHA256SUMS` on your computer and verify the checksum. Connect to the router
at its local address using your SSH account and port. The example uses port
`22`. Use the package name and destination for your platform.

```sh
scp -O -P 22 "./package.ipk" user@router.lan:/opt/tmp/nfqws2-asus.ipk
```

In WinSCP, select the **SCP** protocol and copy the same file to the
destination folder. Use `/opt/tmp` for ASUS and Keenetic/Netcraze with
Entware, or `/tmp` for OpenWrt. If `/opt/tmp` does not exist, create it over
SSH. Then run the installation command for your platform from the section below.

### ASUSWRT-Merlin / Entware

Copy the `nfqws2-asus` IPK to the router as `/opt/tmp/nfqws2-asus.ipk`. If traffic processing is off, run over SSH:

```sh
NFQWS_ASUS_NO_START=1 /opt/bin/opkg install /opt/tmp/nfqws2-asus.ipk
```

If traffic processing was on, run the same command without `NFQWS_ASUS_NO_START=1`. Open the panel and verify the build number and service state after installation.

### OpenWrt 25.12

<a id="openwrt-package-state"></a>
#### If OpenWrt reports an error before installation

If Build 156 includes the orchestrator and the panel reports an error while checking files, back up your settings and record the step, code and operation ID. Some APKs list a component the old panel rejects during this check. Changing device profiles has no effect on that check.

Use this read-only SSH command to check the installed version.

~~~sh
apk query --installed --format json --fields name,version,arch nfqws2-native
~~~

When the package version matches the panel, the service is running and the failure preceded file replacement, use the signed Build 163 APK below. If the record is missing, file replacement stopped midway or versions disagree, keep the log and contact support. Wait for package recovery before starting the service manually. Keep the verified previous APK and saved settings for rollback.

When updating from Build 153, follow the [one-time scheduler step](#openwrt-153-update) before running APK.

Copy the native `nfqws2-native` APK as `/tmp/nfqws2-native.apk`. Use the key from the installed panel to check the package signature. These commands place the key in a temporary directory for this operation:

```sh
(
  set -e
  keys=$(mktemp -d /tmp/nfqws2-apk-keys.XXXXXX)
  trap 'rm -f "$keys/nfqws2.pem"; rmdir "$keys"' EXIT
  cp /usr/share/nfqws2/update-release-key.pem "$keys/nfqws2.pem"
  apk verify --keys-dir "$keys" /tmp/nfqws2-native.apk
  apk add --keys-dir "$keys" --network=no --cache=no \
    --repositories-file /dev/null /tmp/nfqws2-native.apk
)
```

After installing the APK, check the panel version, settings and prior service state. Keep the package manager output if installation fails.

### Keenetic and Netcraze

The current offline archive includes the Build 162 rollback packages. For Build 153, use the [archived instructions](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#keenetic-153-to-156) first. For an offline update from Build 162 to Build 163, [download one archive for your Entware architecture](DOWNLOADS.en.md#keenetic). The archive contains the files needed for this router and for a rollback. Verify it against the release's `SHA256SUMS`, transfer it to the router, and extract it into a new private directory over Entware SSH. Enter the extracted folder and run:

```sh
sh ./keenetic-offline-install.sh
```

Use the archive with the previous published pair and working Entware dependencies. Packages are read from the archive and verified before the update starts. The included `README.md` gives the exact starting version.

To install or update with Internet access, download the [current universal installer](https://raw.githubusercontent.com/madworldpay/nfqws2-asus-community/main/install.sh) as `install.sh` and run it over Entware SSH as root. This installer requires Internet access:

```sh
PATH=/opt/bin:$PATH sh install.sh
```

The installer verifies the signed pair and installs the matching service and panel. Save your settings first. After completion, check both package versions, settings and the previous service state.

[Project documentation](README.en.md#documentation).
