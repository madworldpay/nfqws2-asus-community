<a id="overview"></a>

# Build 164 highlights

[Русский](BUILD164.md) · [Update](PACKAGE-UPDATES.en.md#panel-update) · [Downloads](DOWNLOADS.en.md)

<a id="updates"></a>

## Strategy mode

The picker keeps the selected mode. The panel shows the active mode after a strategy change.

Check the mode after applying a strategy. You can skip the old Auto → List → Auto workaround.

<a id="import"></a>

## Duplicate list references

Import removes repeated references to the same file in the same role within a rule.

Paths are compared after files are resolved. This covers host lists, IP sets and their exclusions. Separate fields and rules keep their references. Your saved settings and existing exports stay intact. If duplicates already exist, back up your settings and import the strategy again.

<a id="asus"></a>

## ASUS RT-AX86U Pro

Fixed model and Stubby DNS detection and the support channel permission check on read-only firmware.

Use the ASUS AArch64 package for `RT-AX86U_PRO` with Entware `aarch64-3.10`. The picker recognizes the stock DNS service with Stubby. See [tested firmware](COMPATIBILITY.en.md#rt-ax86u-pro).

<a id="profiles"></a>

## Picker profiles

When the remote catalog is older or unavailable, the panel uses bundled profiles.

The panel compares signed catalog revisions. Matching revisions avoid a repeat download.

<a id="detector"></a>

## DPI Detector

Saved reports are accessible in small browser windows.

Open DPI Detector and scroll to the reports inside the dialog.

<a id="catalog"></a>

## Catalog

254 presets. Since Build 163, zapretdiscordyoutube/magisk-zapret2 has 0 additions and 2 updates. Every other author has 0 additions and 0 updates. The separate library has 679 rules, including 51 additions.

The original methods are restored in `Default v1 (game filter)` and `Syndata + MultiDisorder legacy WoW (game filter)`. Save your changes and reimport the affected preset to apply the fix. Updating the panel leaves the installed preset intact.

The library grew from 628 to 679 separate rules. There are 21 more TCP rules and 30 more HTTP rules, 50 from Magisk and one from hz. Six existing HTTP rules were fixed. A template with two names counts once.

<a id="checks"></a>

## Test coverage

Four ASUS, Netcraze and Keenetic routers were upgraded from 163 to 164 with the panel button. Bench checks covered 163 → 164 → 163 → 164, including groups, drafts and lists changed in 164. OpenWrt 25.12 APK and installation scripts were tested in isolation. This build has no physical OpenWrt test.
