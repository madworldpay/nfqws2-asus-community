<a id="overview"></a>
# Build 163 · Update progress and DPI Detector upgrades

[Русский](BUILD163.md) · [Home](README.en.md) · [Update guide](PACKAGE-UPDATES.en.md#panel-update)

<a id="updates"></a>
## When the progress percentage stops changing

On ASUS, the panel web server briefly stops while files are being replaced. The last response may show the backup step at 57% even while installation continues.

The Build 163 dialog keeps the last confirmed step and shows elapsed time. The percentage stays unchanged during a disconnect. After a minute the panel explains how to check the result. It shows 100% only after confirmed success. If the operation fails, the last stage remains visible.

1. Keep the tab open and wait for the connection to return. Avoid starting another installation or switching off the router.
2. If the wait continues, open the panel in another tab. Sign in again if asked. Check the build number and service status.
3. If the old interface still appears, [reload without cache](PACKAGE-UPDATES.en.md#panel-reconnect). If the installation failed, record the error and the last step shown.

**Upgrading from Build 162 to Build 163** still uses the previous dialog. The new indicator appears on subsequent updates started from Build 163.

<a id="detector"></a>
## How to update DPI Detector

Open **DPI Detector**. If the panel recognises a managed alpha.21 installation, select **Update DPI Detector** and confirm the upgrade to alpha.22. Leave the existing version in place.

The panel checks the new file size, checksum and processor compatibility. It starts the executable to verify its version before switching over and removing the verified old copy. An interrupted download leaves the previous version on disk. Retry once the connection returns.

Saved reports and settings stay in place. The panel update itself does not download the detector. For a first installation see the [DPI Detector guide](DPI-DETECTOR.en.md).

<a id="feedback"></a>

## Build rating

You can now rate a build on a panel configured for password-free access. Open the update dialog and choose the positive rating, or report a problem and optionally add a topic and comment before submitting. Voting again replaces the previous vote from this installation for this build. If the panel requires a password, sign in first. Fixed a 503 error when submitting a vote on ASUS routers where /opt is a firmware symlink.

<a id="catalog"></a>
## Catalog

254 strategies and 628 individual rules. Each author has zero additions and zero updates compared with Build 162. Normal updates preserve custom lists and settings.

[Telegram community chat](https://t.me/nfqws2AsusCommunityChat)
