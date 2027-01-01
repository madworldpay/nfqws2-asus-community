# Device profiles

[Русский](DEVICE-PROFILES.md) · [Home](../README.en.md) · [Build 164](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build164)

If assignments are still visible but traffic has stopped, check [ASUS rules](../BUILD162.en.md#profiles) and [preset startup](../BUILD162.en.md#selection).

1. Open **Devices** on ASUS with Entware or OpenWrt. Search by name, IP or MAC and select a device.
2. Pick a strategy. You can browse the catalog before selecting a device. Repeat for other devices or select **Общая стратегия** (shared strategy) to use the shared settings again.
3. **Применить** (Apply) saves your selection. To activate it immediately, choose **Перезапустить NFQWS2** (Restart NFQWS2) or **Запустить NFQWS2** (Start NFQWS2). Either action also saves your selection.

Open **Дополнительно** (Advanced) for manual addresses, groups and the local library. DNS stays shared.

## Shared strategy and priority

Each enabled card assigns a strategy to selected devices. Devices with no matching active card use the shared strategy. Global exclusions still apply. Selecting the current strategy uses the normal NFQWS2 configuration. Saving a copy in the library gives it separate resources and its own `auto.list`.

To return to shared settings, select **Common**, save the draft and apply it. You can prepare cards in advance while the shared mode remains active.

## How the router identifies devices

The router reads DHCP leases, LAN neighbors and ARP entries. A device in the list can be offline. If the list is incomplete, add addresses manually and check the preview.

For a MAC assignment the router uses the addresses it can currently match to that MAC. It does not fall back to an old address from the draft. Resolve missing or ambiguous matches before applying changes. After an address change, refresh the list, check the assignments and apply again. For an IP-only assignment, reserve the address in DHCP to prevent the rule from moving to another client.

Enable IPv6 in the shared configuration if the application uses IPv6. Check the actual route and protocol used by the application.

## Limits

| Resource | Limit |
| --- | --- |
| Devices in the draft | 128 |
| Priority cards | 16 |
| Saved strategies | 8 |
| Extra NFQWS2 processes | 4 |
| Resources per copy, including generated learning lists | 256 files, 2 MiB total |

Cards with the same saved strategy share one process. Each distinct additional strategy uses more memory. On a low-memory router start with one profile. Oversized copies are rejected before saving. All devices share DNS settings, including SmartDNS.

## Applying changes and handling errors

Once you confirm activation, the operation continues even if you close the tab. Reopen the operating mode section and refresh the status to see the result. If activation or startup fails, the panel attempts to restore the previous mode and service state. Check whether it confirmed recovery. Use **Copy reason** to save the stage, code and recovery result.

## Updating with active profiles

On ASUS and OpenWrt running panel 158 or later, wait for the current operation to finish. Open **Update** with **Per device** enabled. After installation, check assignments and the draft. If the panel requests recovery, complete it first.

When upgrading from 156, the older panel decides whether to proceed. If it requires Common mode, [switch modes once](../PACKAGE-UPDATES.en.md#device-mode).
