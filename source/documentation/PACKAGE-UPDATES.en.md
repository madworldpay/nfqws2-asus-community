# Update NFQWS2

[Latest release](https://github.com/madworldpay/nfqws2-asus-community/releases/latest) · [Choose a package](DOWNLOADS.en.md) · [One-command installation](README.en.md#install-command)

<a id="current-build-and-device-profiles"></a>

## Choose an update method

- **The panel opens.** Use [the panel update](#panel-update).
- **The panel is unavailable or the update fails.** Run the [same installation command](README.en.md#install-command) in the router's SSH console.
- **The router cannot download from GitHub.** Download [the compatible package](DOWNLOADS.en.md) on a computer, transfer it using [SCP or WinSCP](#scp), and [install manually](#manual-install).

<a id="device-mode"></a>

### Active per-device profiles

Starting with Build 158, you can leave device profiles enabled on ASUS and OpenWrt. Wait for any profile changes to finish, then open **Update**. The panel backs up assignments and drafts. If an older panel asks you to switch to **Common**, follow the steps below for that update only.

On ASUS and OpenWrt, open **Devices → Advanced**, select **Common**, save the draft, and apply the saved mode before updating. After the update, select **Per device**, save and apply it again. The saved cards and strategy library are retained. [Device profiles](docs/DEVICE-PROFILES.en.md).

<a id="panel-update"></a>

## Through the panel

1. Click **Check for updates**.
2. Select **Prepare package** to download and verify the compatible signed package.
3. Click **Install update** and wait for completion.

The panel may temporarily disconnect. Keep the existing settings and lists. On ASUS the updater backs up the settings and restores the previous service state. If SmartDNS was active, verify its restoration and DNS responses after updating.

If updating from OpenWrt Build 153, [complete the one-time scheduler step](#openwrt-153-update). For an existing Keenetic/Netcraze installation, see [updating the installed package pair](#keenetic-156-to-158). For legacy Keenetic and Netcraze installations, follow the [compatible migration guide](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#keenetic-130-to-150).

<a id="installer-recovery"></a>

### If preparing the update fails

Wait for the current operation to end. Copy the error from the update dialog. Run the [current universal installer](README.en.md#install-command) or use the manual path below. For interrupted or unusually old ASUS installations, see the [recovery guide](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#installer-recovery).

<a id="keenetic-156-to-158"></a>

### Keenetic / Netcraze · Build 156 → 158

The signed set for the installed version is retained when preparing the update. After upgrading, the orchestrator uses the verified helper Lua from the current package on routers with the previous version of that file.

On a connected router, use the usual panel Update button. For an offline update, extract the [Build 158 archive](DOWNLOADS.en.md#keenetic) for your Entware architecture into a separate directory on the USB drive, then run `sh ./install.sh --stage-panel-update "$PWD"` in that directory. Check for updates, prepare and install the package in the panel. Verify that the panel reports Build 158. The [manual installer](#manual-install) in the same archive can update when the panel is unavailable.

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

If the version matches the panel, the service is running and the failure occurred before file replacement, follow the instructions below once the compatible package is released. If the record is missing, file replacement was interrupted or the versions disagree, keep the log and contact support. Wait until the package is intact before starting the service manually. A return to the previous version requires its verified APK and saved settings.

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

The current offline archive includes the Build 156 rollback packages. For Build 153, use the [archived instructions](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.en.md#keenetic-153-to-156) first. For an offline update from Build 156 to Build 158, [download one archive for your Entware architecture](DOWNLOADS.en.md#keenetic). The archive contains the files needed for this router and for a rollback. Verify it against the release's `SHA256SUMS`, transfer it to the router, and extract it into a new private directory over Entware SSH. Enter the extracted folder and run:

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
