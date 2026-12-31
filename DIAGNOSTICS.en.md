# Diagnostics

[Русский](DIAGNOSTICS.md) · [Home](README.en.md) · [Build 163](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build163)

<a id="report-158"></a>

## Reporting an error

1. In the update dialog select **Copy error**. Record the installed and target builds, the step and the operation ID. Compare the original error, the operation result and the current error. They can have different causes.
2. Open **Error codes**. For example, `download_failed` means the download failed. Check connectivity, router time, download access and temporary space. For `csrf_failed`, refresh your sign-in and repeat the action. [Look up a code](CANDIDATE.en.md#diagnostics) · [Example](SCREENSHOTS.en.md#build158).
3. In the [bug report](CONTRIBUTING.en.md#report-158), include model, firmware, architecture and exact code. Remove IP and MAC addresses, device names, passwords, keys and connection links.

If the dialog times out on a slow router, sign in again and check the version and service state. Let an operation in progress finish.

<a id="device-report"></a>

### Platform details to check before trying again

| Platform | What to record |
| --- | --- |
| ASUS with Merlin | Model, full firmware version, Entware architecture and [ARK backup status](CANDIDATE.en.md#ark-check). |
| Keenetic and Netcraze | Both package versions, USB mount and [Netfilter component](INSTALL.en.md#keenetic). If sign-in fails, check Entware SSH. |
| OpenWrt | Release, `DISTRIB_ARCH`, [installed APK version and service state](PACKAGE-UPDATES.en.md#openwrt-package-state). |

## Check the service

Check traffic from the selected device and the service status in the panel.
To check over SSH, use the command for your platform:

```sh
# ASUS / Entware
/opt/etc/init.d/S51nfqws2 status

# OpenWrt
/etc/init.d/nfqws2-native status
```

**Getting started** shows the health check and unfinished steps.
**ARK check** helps prepare ASUS if the module interferes with packet delivery.

ARK is a traffic processing module in some ASUS firmware. Certain
QoE, filtering, and blocking features are associated with it. A loaded ARK module can prevent packets
from reaching NFQUEUE — the mechanism through which NFQWS2 receives traffic. In that case, the NFQWS2
process is running, but no packets arrive for processing and bypass does not work.
Preparation saves a backup and disables the related features; you then need to
reboot ASUS manually to check operation without the loaded module.

**ARK not present — no preparation required** is a normal result for firmware without ARK. Continue to strategy setup; you do not need to disable features that are absent.
An unknown internal flag alone does not prove a fault. A loaded
ARK module is shown separately; if preparation has been completed, follow the guidance to
reboot manually and check again.

To restore the ARK settings changed during preparation, open **ARK check → Restore backup**, confirm and reboot ASUS manually. The backup survives updates. Restoration stops if affected settings were subsequently changed by the owner.

| What you see | What to check |
|---|---|
| No process | Startup log, kernel capabilities, and selected WAN |
| Process is running, but the queue does not grow | Client, traffic path, new connections, and ARK |
| Some sites work, others do not | Strategy, DNS/CDN, IPv4/IPv6, and protocol |
| Results differ between the client and router | Different traffic sources and VPNs |
| Names no longer resolve after DNS setup | SmartDNS status and restoring the previous DNS |
| Panel shows regular DNS instead of SmartDNS | Whether the profile is connected and forwarding remains in place after a VPN or another service starts |
| [Update stays at 57%](PACKAGE-UPDATES.en.md#panel-reconnect) | Wait for the panel to return and check the last operation before attempting recovery |
| Update did not finish | Error text, logs and package status using the platform command below; then the guidance on DNS restoration |
| Results did not change after import | Whether the selected items were saved and NFQWS2 was restarted; DNS is connected separately |

The queue check confirms reception only when the counter grows within the same queue
lifetime. Repeat the check after a service restart or when evidence is unavailable.
This does not confirm that a site, video, or voice connection works; open the service itself.

After an incomplete update, save the error and the installer’s reported log directory **before rebooting**: files in `/tmp` may disappear. Check the package status with:

```sh
# ASUS / Entware
/opt/bin/opkg status nfqws2-asus

# OpenWrt 25.12
apk info -a nfqws2-native
```

Rerunning the standard installer checks whether continuing an incomplete installation is supported. Follow the [update recovery guide](PACKAGE-UPDATES.en.md); forced replacement bypasses those checks.

## Technical channel

After arranging a session with the Administrator, open **Technical channel** at the bottom
of the panel, paste the complete invitation link and click **Connect**. Wait for
**Waiting for the Administrator**. Separate PowerShell or PuTTY commands are not needed.
Sign in with a configured panel password. **Disconnect channel** closes access; access
also ends at expiry and after a reboot. The Administrator can run commands as root. Expiry is set by the invitation and reconnection does not extend it. Completed configuration changes remain after disconnection.

If connection fails, save the error text before retrying. Tell the Administrator whether
a VPN runs on the computer or router; switching it during the session may interrupt access.

## Save information

Before restarting, record the panel and firmware versions, service state and error time. Save the relevant log lines. Remove private addresses, keys and other personal data before sharing. Strategy exports exclude diagnostics.

To check whether packets are arriving, run **Check packets arriving in NFQUEUE (10 s)**
in the health check and open the service from the selected client while it runs. If
you are testing from the router itself, account for its WAN address and device selection mode.

If speeds are low, include the service, video quality, and buffering/seeking behavior
in your comment. State whether a VPN is enabled and which device runs it.
For a comparison after changing the strategy, reopen the application or browser
to create new connections.

Run the selected tests in **DPI Detector**, press **S**, refresh **TXT reports** and download the report. [Details](DPI-DETECTOR.en.md).

[Project documentation](README.en.md#documentation).
