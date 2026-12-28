# Device profiles

[Русский](DEVICE-PROFILES.md) · [Home](../README.en.md) · [Build 158](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build158)

1. Open **Devices** on ASUS with Entware or OpenWrt. Search by name, IP or MAC and select a device.
2. Pick a strategy. You can browse the catalog before selecting a device. Repeat for other devices or select **«Общая стратегия»** to use the shared settings again.
3. **«Применить»** saves your selection. To activate it immediately, choose **«Перезапустить NFQWS2»** (restart) or **«Запустить NFQWS2»** (start). Either action also saves your selection.

Open **«Дополнительно»** for manual addresses, groups and the local library. DNS stays shared.


Per-device mode supports up to 128 devices, 16 ordered cards, 8 saved strategies and 4 distinct additional strategy processes. Duplicate cards using the same saved strategy share one process. Additional engines consume RAM; importing a profile does not guarantee that every router has enough memory to run it. IPv6 capture follows the existing global IPv6 setting.

To disable per-device routing, save and apply **Common**.

## Updating with active profiles

On ASUS and OpenWrt running panel 158, wait for the current operation to finish. Open **Update** with **Per device** enabled. After installation, check assignments and the draft. If the panel requests recovery, complete it first.

When upgrading from 156, the older panel decides whether to proceed. If it requires Common mode, [switch modes once](../PACKAGE-UPDATES.en.md#device-mode).

Each strategy copy is limited to 256 resource files and 2 MiB, including generated learning lists. Oversized copies are rejected before saving.
