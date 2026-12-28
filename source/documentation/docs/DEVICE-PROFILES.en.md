# Device profiles

> Installed Build 156 follows the instructions below. [How updating works in the new test version](../CANDIDATE.en.md#device-profiles).

1. Open **Devices** on ASUS with Entware or OpenWrt. Search by name, IP or MAC and select a device.
2. Pick a strategy. You can browse the catalog before selecting a device. Repeat for other devices or select **«Общая стратегия»** to use the shared settings again.
3. **«Применить»** saves your selection. To activate it immediately, choose **«Перезапустить NFQWS2»** (restart) or **«Запустить NFQWS2»** (start). Either action also saves your selection.

Open **«Дополнительно»** for manual addresses, groups and the local library. DNS stays shared.


Per-device mode supports up to 128 devices, 16 ordered cards, 8 saved strategies and 4 distinct additional strategy processes. Duplicate cards using the same saved strategy share one process. Additional engines consume RAM; importing a profile does not guarantee that every router has enough memory to run it. IPv6 capture follows the existing global IPv6 setting.

To disable per-device routing, save and apply **Common**. Before updating the package while per-device mode is active, apply Common first. Saved library entries and drafts are kept; verify the service and chosen mode after the update.

Each strategy copy is limited to 256 resource files and 2 MiB, including generated learning lists. Oversized copies are rejected before saving.
