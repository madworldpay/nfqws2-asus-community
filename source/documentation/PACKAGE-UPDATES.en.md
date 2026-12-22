# Updates

## Latest release

[The latest release](https://github.com/madworldpay/nfqws2-asus-community/releases/latest) covers ASUS/Entware, OpenWrt, Keenetic and Netcraze. Choose your platform and architecture in [Downloads](DOWNLOADS.en.md). On Keenetic and Netcraze running Build 130, [stage the packages for the panel button](#keenetic-130-to-150) before updating.

### Upgrading ASUS from Build 128 with SmartDNS active

The first upgrade runs in the Build 128 updater. A SmartDNS health check can hold the lock and interrupt the upgrade before file replacement. Wait for the operation to finish and reload the page. If the panel still shows 128 and there is no active operation, use the [universal SSH command](README.en.md#install-command). If the panel requests recovery, complete recovery first. Run only one installer at a time.

Starting with Build 130 the updater waits up to 12 seconds for this lock. Check the installed build and the SmartDNS status separately. If the build changed while DNS recovery was pending, wait for the outcome. If recovery fails, check native DNS and the saved profile. Keep the settings and backups in place.

<a id="installer-recovery"></a>

### ASUS: if preparation stops while checking settings

For an older ASUS panel, including Build 108 with an extensive strategy history, wait until the panel operation has finished. If it stopped with `output_limit` while checking settings and resources, run the [current universal installer](README.en.md#install-command) once over SSH. This is the same command used for a fresh installation. It fetches the current signed release and checks the backup before changing the package. Keep your strategy history and SmartDNS files in place.

For [direct package installation](#manual-install), first save your own settings backup. The [SCP and WinSCP steps](#scp) describe how to transfer that package.

## Lua copies and settings preservation: Build 90

An old worker could reject an installed package because `opkg` left a factory `*.lua-opkg` copy. The ASUS package now preserves existing alternatives before unpacking, restores their contents and permissions afterwards, and removes only its own verified new factory duplicates. Owner edits, Lua and blobs are retained.

If an old panel reports `settings_changed` **before downloading**, use the current standalone installer for the first transition. Checking for an update cannot replace the installed old worker.

## Updating older builds

**A build that does not yet trust the current signing key requires the installer once.** Builds with the current key use the normal panel update buttons; the installer is not required for every release.
Current releases use a new signing key. Rerun the usual installer command for
your platform to complete the transition. Subsequent updates are available
through the panel with signature and SHA256 verification.

This update restores the path for future fixes and features through the panel.
Build 74 adds strategy dates and a temporary technical channel by prior arrangement
with the Administrator, and fixes repeated service stops on OpenWrt and the
explanation of SmartDNS validation failures. If you missed the catalog-source
update, this transition also restores access to current strategies.

1. Connect to your router over SSH and run the command for your platform below once.
2. When it finishes, open the panel and check the version, service state and DNS.
3. Install subsequent updates using the panel's usual buttons.

Settings, lists, login credentials and the chosen service state are preserved.
Strategies already applied keep working before the transition too.

Old metadata URLs retain the previous signed release; the new key is not substituted
through the old channel. Obtain the new installer over GitHub HTTPS: the ASUS branch
checks the package against the release's `SHA256SUMS`; the OpenWrt branch also
verifies its signature with the new embedded key.

The panel includes a strategy catalog. Export saves a local JSON file. Releases are available on GitHub.

## Slow USB writes on ASUS: Build 85/86 → 87

On some USB drives, Build 85/86 snapshot creation exceeded the fixed 240-second limit before package replacement began. Build 87 and the current standalone installer estimate preparation time using the checked file count and two durable-write probes on the same drive, up to 30 minutes. Network timeouts and checks remain separate; an already-running package manager is not interrupted. The operation log retains the calculation in `apply-budget.json`.

If the old worker fails with `timed_out`, run the usual installer command below once. It preserves settings and former service state. Removing NFQWS2, formatting USB and rebooting are unnecessary for this transition.

## Snapshot preparation on older ASUS routers and Build 84

Build 84 fixes a separate PHP CPU limit that could stop snapshot preparation
on a slower ASUS before package replacement began. If the old panel fails at
this step, rerun the usual installer command below once. It uses the corrected
standalone worker and preserves settings. An already installed old worker does
not change before the new package is installed.

The current installer also handles older Entware configurations with an 8 MiB
PHP limit. Only the validated background bootstrap receives a 32 MiB allowance
and releases extracted buffers before package inspection. The global `php.ini`
and web-panel limits are unchanged. Build 84 packages have not been replaced
for this installer repair; rerunning the command fetches the corrected script.

The installer also fixes a false `timed_out` during worker startup on older
ASUS routers. An exec transition within the same process is now recognized.
Live-worker, deadline and package-manager checks remain enforced. The standalone
installer includes this repair; the panel includes it from Build 85.

## Interrupted ASUS installation

From Build 81, the installer can finish an interrupted NFQWS2 ASUS installation.
For an older panel, rerun the usual installer command: it verifies the interrupted
package's signature, exact version and installed files before continuing to the
latest release. Other unfinished Entware packages and active operations still
block the update; rebooting does not replace those checks.

**The November 6, 2026 installer** also handles older packages that did not yet list Lua as configuration files. An edited Lua file is preserved when its factory counterpart is verified against the signed package. This resolves one `recovery_required` case during recovery of an interrupted old installation. Factory files, binaries and installation scripts remain checked; other mismatches still require the log. Build 89 packages were not replaced for this installer fix.

An SSH disconnect does not cancel an installation already running in the
background. On failure, the installer shows the retained log path. Check the
final status before starting the service manually.

## Backup and service restoration on ASUS in Build 85

Checking a release, downloading and preparing the package leave services running.
When you click **Install update**, the updater records their state and stops
NFQWS2 and its related writers. It then saves the final settings, lists and old
package for recovery, installs the new package and verifies the result.
Services return to their previous state: a stopped NFQWS2 stays stopped.
The active strategy is preserved even if the saved editor draft differs.

If a failure occurs before package replacement, the updater verifies the old
installation before restoring its services. After replacement has begun, a
verified rollback restores the previous package and settings. If restoration
cannot be verified, the updater keeps the backup and log and reports the reason.
It does not start an unverified or partly installed version.

Since Build 87, the normal worker can stop the panel while retaining an existing technical channel; the exception applies only to the verified installation process. The connection and original expiry remain unchanged. Manual panel stop, channel disconnect and expiry still end access. On the first transition from Build 85/86, old code may close the channel; reconnect using the same valid invitation. An already disconnected channel is not recreated automatically.
The technical-channel expiry is never extended automatically. Losing power or
all update controllers does not justify replaying an old start request after a
reboot; such an interrupted operation requires a new verified recovery.

**First transition from an older panel:** if it fails before installation, rerun
the usual installation command below once. The old installed worker cannot gain
this fix before package replacement; the current command runs the corrected
standalone coordinator. Settings and the chosen service state are preserved.

A direct `opkg install` does not run this backup-and-rollback workflow. Native
OpenWrt retains its own package verification and service-state restoration;
full automatic package rollback in this section applies to ASUS / Entware.

<a id="panel-update"></a>

## Through the panel

If your OpenWrt router is on Build 153, run the [one-time scheduler step](#openwrt-153-update) first.

On ASUS and OpenWrt, select **Check for updates** to find the latest compatible release on GitHub. On Keenetic and Netcraze, the panel uses the signed package set staged for the installed version. For the specific migration from Build 110, see [the steps below](#keenetic-110-to-111). You can also use [manual installation](#manual-install).

Use **Export to file** to download your saved strategy, lists and required resources in one JSON file. Use **Import strategies → From file → Apply** on the other router. SmartDNS is optional. Choose **Include SmartDNS settings** when exporting and **Import SmartDNS as a draft** on the receiving router. The current DNS service keeps running with its existing settings. [Transfer guide](IMPORT.en.md).

**Changes since your version** shows the descriptions of all published
intermediate builds, including the target build, from oldest to newest.
Descriptions load automatically from public GitHub releases when you open the window,
without signing in to GitHub. Release text is shown in its original language.
If the complete history cannot be loaded, the panel says so and keeps the
target release description available. Package preparation and installation
remain available, with all package verification checks retained.

This feature requires a panel that supports it: older published panels
get the new interface only after they are updated.

After reviewing the changes:

1. **Prepare package** — download it and verify the signature, compatibility and free space.
2. **Install update** — wait for the result. On ASUS, services are stopped,
   a backup is created, the package is replaced and the previous service state is restored.

The panel may disconnect temporarily. Closing the tab does not cancel installation.
The updater preserves settings, lists, login credentials and the chosen on/off service state.
It does not change firmware, ARK or routes; no reboot is required.

Previously confirmed SmartDNS is restored with its saved profile,
even if the editor contains a different draft. The draft is retained.
If you clicked **Restore previous DNS**, the update does not reconnect SmartDNS.
After updating, check the version, service state and DNS:
**SmartDNS connected** accounts for both the process and the actual request path.
If restoration is incomplete, the panel shows the reason and guidance.

## Phases, failures and the operation log

The update window shows the current phase and percentage of phases completed, rather than time remaining. A failure retains the original phase and reason even if the old version is restored afterwards. **Copy error** includes versions, phase, codes and operation number. A current panel-connection error is shown separately.

## OpenWrt: stop, backup and restoration

The background installer and stop controller use an external supervisor; ordinary web requests retain their PHP limit. A running OPKG/APK process is not terminated on a timeout. The settings backup uses RAM, so the Entware USB write-latency estimate does not apply.

Settings identity is recorded before stopping services and refreshed for the final copy. A failed partial copy is not treated as a damaged installed package. Former services return only after checks of the old package, version, unrelated packages and settings. A previously running service receives a fresh stop/start to restore processing after an incomplete stop; a previously stopped service remains stopped.

A partially replaced package is not started without verification: the log is retained and package recovery is required. For a saved `pending_packages` state, use the supported recovery path rather than editing the OPKG/APK database manually.

<a id="keenetic-110-to-111"></a>

### Update Keenetic and Netcraze from Build 110 to Build 111 in the panel

Open an Entware SSH session as `root` and run this once to prepare the signed packages.

```sh
(
  umask 077
  nfqws_dir=$(mktemp -d /tmp/nfqws2-stage.XXXXXX) || exit 1
  trap 'rm -rf "$nfqws_dir"' 0
  PATH=/opt/bin:$PATH
  curl -fL --proto '=https' --proto-redir '=https' --connect-timeout 10 --max-time 60 \
    https://raw.githubusercontent.com/madworldpay/nfqws2-asus-community/build111/install.sh \
    -o "$nfqws_dir/install.sh" &&
  sh "$nfqws_dir/install.sh" --stage-panel-update
)
```

Select **Update** in the panel. When the transitional panel opens, select **Update** again. The final installed pair is `nfqws2-keenetic 1.4.2+community111-1` and `nfqws2-keenetic-community 1.4.2+b111-4`. The transitional panel also reports Build 111; check both package versions to distinguish the completed migration.

If the router cannot reach GitHub during this migration, copy `install.sh`, `SHA256SUMS-keenetic.txt` and its `.sig`, `keenetic-pairs.tsv` and its `.sig`, `rollback-keenetic-pairs.tsv` and its `.sig`, plus the four architecture-matched IPKs (old core from Build 110, Build 111 bridge panel, final core and final panel) into `/opt/tmp/build111-assets`. Preserve the original basenames, then run:

```sh
PATH=/opt/bin:$PATH sh /opt/tmp/build111-assets/install.sh --stage-panel-update /opt/tmp/build111-assets
```

This only stages verified input files; complete both Update steps in the panel. It is not an offline manual installation. A direct SSH installation using `sh install.sh` needs access to the release downloads.

For a direct manual update, use the [manual installation instructions](#manual-install).

<a id="keenetic-128-to-129"></a>
<a id="keenetic-128-to-130"></a>

### Keenetic / Netcraze · Build 128 → 130

Download the [Build 130 archive for your architecture](https://github.com/madworldpay/nfqws2-asus-community/blob/build130/DOWNLOADS.en.md#keenetic). To use the panel button, extract it on the router, run `sh ./install.sh --stage-panel-update "$PWD"` from the extracted directory, and install the staged package in the panel. Then follow the instructions for Build 150 below.

<a id="keenetic-130-to-150"></a>

### Keenetic / Netcraze · Build 130 → 150

Log in to Entware over SSH. To use the panel button, stage the matching packages and rollback files. Download and run the universal installer from the release:

```sh
(
  umask 077
  nfqws_dir=$(mktemp -d /tmp/nfqws2-stage.XXXXXX) || exit 1
  trap 'rm -rf "$nfqws_dir"' 0
  PATH=/opt/bin:$PATH
  curl -fL --proto '=https' --proto-redir '=https' --connect-timeout 10 --max-time 60 \
    https://raw.githubusercontent.com/madworldpay/nfqws2-asus-community/build150/install.sh \
    -o "$nfqws_dir/install.sh" &&
    sh "$nfqws_dir/install.sh" --stage-panel-update
)
```

If the router cannot reach GitHub, extract the [Build 150 archive](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/DOWNLOADS.en.md#keenetic) into a separate directory on the USB drive and run `sh ./install.sh --stage-panel-update "$PWD"` from the extracted directory. In the panel choose Check for updates, Prepare package and Install update. Verify that the panel shows Build 150.

<a id="keenetic-150-to-151"></a>

### Keenetic / Netcraze · Build 150 → 151

To reach exactly Build 151 from 150, use the [Build 151 archive](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/DOWNLOADS.en.md#keenetic) for its architecture into a separate directory on the USB drive and run `sh ./install.sh --stage-panel-update "$PWD"` from that directory. In the panel, check for updates, prepare the package and install it. Confirm that it reports Build 151. Then [update to Build 152](#keenetic-151-to-152).

<a id="keenetic-151-to-152"></a>

### Keenetic / Netcraze · Build 151 → 152

To reach exactly Build 152, extract the [Build 152 archive](https://github.com/madworldpay/nfqws2-asus-community/blob/build152/DOWNLOADS.en.md#keenetic) for your Entware architecture into a separate directory on the USB drive and run `sh ./install.sh --stage-panel-update "$PWD"` from that directory. Check for updates, prepare and install the package in the panel. Verify that it reports Build 152. Then [update to Build 153](#keenetic-152-to-153).

<a id="keenetic-152-to-153"></a>

### Keenetic / Netcraze · Build 152 → 153

To reach exactly Build 153, extract the [Build 153 archive](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/DOWNLOADS.en.md#keenetic) for your Entware architecture into a separate directory on the USB drive and run `sh ./install.sh --stage-panel-update "$PWD"` from that directory. Check for updates, prepare and install the package in the panel. Verify that it reports Build 153. For an update without the panel, use the [manual installer](#manual-install) from the same archive.

<a id="keenetic-153-to-156"></a>

### Keenetic / Netcraze · Build 153 → 156

The signed set for the installed version is retained when preparing the update. After upgrading, the orchestrator uses the verified helper Lua from the current package on routers with the previous version of that file.

On a connected router, use the usual panel Update button. For an offline update, extract the [Build 156 archive](DOWNLOADS.en.md#keenetic) for your Entware architecture into a separate directory on the USB drive, then run `sh ./install.sh --stage-panel-update "$PWD"` in that directory. Check for updates, prepare and install the package in the panel. Verify that the panel reports Build 156. The [manual installer](#manual-install) in the same archive can update when the panel is unavailable.

<a id="keenetic-114-to-128"></a>

### Keenetic and Netcraze panel update from Build 114 to Build 128

To go from 114 to exactly 128, use the [Build 128 offline archive for your architecture](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/DOWNLOADS.en.md#keenetic) and follow the enclosed README. The online installer from that tag follows the latest release. For big-endian MIPS, stay on 128. For aarch64-3.10 and mipsel-3.4, continue with the [128 to 130 steps above](#keenetic-128-to-130).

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

### OpenWrt 24.10

Copy the native `nfqws2-native` IPK as `/tmp/nfqws2-native.ipk` and run:

```sh
opkg install /tmp/nfqws2-native.ipk
```

### OpenWrt 25.12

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

After installing the IPK or APK, check the panel version, settings and prior service state. Keep the package manager output if installation fails.

### Keenetic and Netcraze

For an offline update from Build 153 to Build 156, [download one archive for your Entware architecture](DOWNLOADS.en.md#keenetic). The archive contains the files needed for this router and for a rollback. Verify it against the release's `SHA256SUMS`, transfer it to the router, and extract it into a new private directory over Entware SSH. Enter the extracted folder and run:

```sh
sh ./keenetic-offline-install.sh
```

Use the archive with the previous published pair and working Entware dependencies. Packages are read from the archive and verified before the update starts. The included `README.md` gives the exact starting version.

To install or update with Internet access, download the [current universal installer](https://raw.githubusercontent.com/madworldpay/nfqws2-asus-community/main/install.sh) as `install.sh` and run it over Entware SSH as root. This installer requires Internet access:

```sh
PATH=/opt/bin:$PATH sh install.sh
```

The installer verifies the signed pair and installs the matching service and panel. Save your settings first. After completion, check both package versions, settings and the previous service state.

## If an old panel cannot find an update

If the panel cannot find the release, try the installer for your platform over SSH. If an older OpenWrt panel fails during preparation, use [manual installation](#manual-install) to run the package manager directly.

### ASUSWRT-Merlin / Entware

```sh
(
  set -e
  umask 077
  nfqws_dir=/tmp/nfqws2-install.$$
  mkdir "$nfqws_dir"
  trap 'rm -rf "$nfqws_dir"' 0
  curl -fL --connect-timeout 10 --max-time 60 \
    https://raw.githubusercontent.com/madworldpay/nfqws2-asus-community/main/install.sh \
    -o "$nfqws_dir/install.sh"
  sh "$nfqws_dir/install.sh"
)
```

### OpenWrt

```sh
(
  umask 077
  nfqws_dir=/tmp/nfqws2-install.$$
  mkdir "$nfqws_dir" || exit 1
  trap 'rm -rf "$nfqws_dir"' 0
  nfqws_url=https://raw.githubusercontent.com/madworldpay/nfqws2-asus-community/main/install.sh
  { curl -fL --connect-timeout 10 --max-time 60 "$nfqws_url" -o "$nfqws_dir/install.sh" || uclient-fetch -T 20 -O "$nfqws_dir/install.sh" "$nfqws_url"; } &&
  sh "$nfqws_dir/install.sh"
)
```

Older panels may have supported only a private channel. After updating,
you can install through the panel without a token or GitHub account.

The panel verifies the release signature with a pinned key, then the package size
and SHA256. Installation does not start if verification fails.
An existing private channel configured by the operator remains in use.

See **Backup and service restoration on ASUS in Build 85** above for automatic restoration
of the previous ASUS package.

If package preparation is interrupted, you can retry installation.
Custom submission channel settings are retained.

[Project documentation](README.en.md#documentation).
