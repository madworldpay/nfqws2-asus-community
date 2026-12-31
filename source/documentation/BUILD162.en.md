<a id="overview"></a>
# Build 162 · Profile and SmartDNS recovery

[Русский](BUILD162.md) · [Home](README.en.md) · [How to update](PACKAGE-UPDATES.en.md#panel-update) · [Test coverage](CANDIDATE.en.md#checks)

<a id="profiles"></a>
## Missing profile rules on ASUS

When the router rebuilds its firewall rules, it may leave empty chains behind. A group can still appear in the panel even though its assigned strategy has stopped working.

On the next scheduled check or service start, the service compares those chains with its saved rules and active assignments. It can remove an empty chain with no references and restore the rules. Recovery stops if another rule refers to the chain, its contents differ or the service cannot verify ownership.

1. Open [device profiles](docs/DEVICE-PROFILES.en.md) and check the assignment for the affected device.
2. If you stopped the service manually and want to enable it, select **Start NFQWS2**. Keep the existing profile mode.
3. Open a site on that device and check the counters. If the problem persists, save the [error code and log](DIAGNOSTICS.en.md#report-158). Avoid flushing firewall tables manually.

<a id="smartdns"></a>
## SmartDNS did not resume after an ASUS router started

At boot a DNS configuration file can be recreated with extra write permissions. Before resuming a previously confirmed profile, the panel checks the engine, saved profile, file list, contents, ownership and permissions. It saves a backup, removes excess write permissions and checks the router’s own DNS again. File contents stay intact.

If a file changed, a new file appeared, the matching backup is missing or consent was revoked, the panel skips the repair. Open [SmartDNS](SMARTDNS.en.md) and check which DNS service handles requests. Save the error code and operation ID if needed. Keep the state files intact.

<a id="selection"></a>
## Preset replaced during startup

On ASUS and OpenWrt, the panel reads selected presets again after the engine check. If a file changes while an active profile starts, the panel can retry the same preset up to twice and validate it again. Startup stops if the assignment changes or the file is invalid. If you were applying a new selection, reopen it and confirm the current version.

<a id="updates"></a>
## SSH updates with the panel open

An open panel now recognises when the installer is still preparing an update, even if the download takes longer than 15 seconds. Wait for the first command to finish. Then open the panel and check the build number, service state and lists.

<a id="guides"></a>
## Installation and rollback

[SSH command](QUICKSTART.en.md) · [Panel update](PACKAGE-UPDATES.en.md#panel-update) · [Manual installation](PACKAGE-UPDATES.en.md#manual-install) · [SCP or WinSCP](PACKAGE-UPDATES.en.md#scp)

Back up your settings first. For Keenetic and Netcraze, select the [offline archive for your architecture](DOWNLOADS.en.md#keenetic). It includes the packages to upgrade from 161 to 162 and return to 161. For earlier releases, follow the [upgrade sequence](PACKAGE-UPDATES.en.md#keenetic-161-to-162).

**[ASUS update still at 57%?](PACKAGE-UPDATES.en.md#panel-reconnect)** Wait a few minutes for the panel to return. Check the last operation before trying another installation.

<a id="catalog"></a>
## Catalog

The catalog contains 254 strategies and 628 individual rules. Each author has zero additions, updates and removals since Build 161. You can keep your current imports.
