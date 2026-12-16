# Preset catalog

## Choosing a strategy

Open **Import strategies → Strategies**. The same list contains **Ready-made strategies** and **By provider**, including ready-made Zapret2 Magisk presets. Search by name, source or personal note. [Import guide](IMPORT.en.md#zapret2).

Select a strategy and open **Preview** to check its contents and changes. Click **Apply** to save the settings. Use **Start** or **Restart** separately to put the settings into effect. An imported SmartDNS profile is saved as a draft and connected separately in SmartDNS.

Select **Export to file** to save the strategy. On the other router select **Import strategies → From file**, open the JSON and click **Apply**. [How to include SmartDNS](IMPORT.en.md).

Test browsing, video playback, seeking and voice on the intended device. You can undo the last import until the saved data changes.

## Provider strategies

Both Дом.ру v2 and the original DOM.RU remain available. To switch back, select the original strategy in the catalog and apply it.

Revision 5 of Ростелеком · Дальний Восток includes additional SmartDNS rules for Telegram and WhatsApp. Import preserves your local AUTO list.

## Add-ons and checks

Use **Add-ons** to select extra groups of sites. All start off. Review the changes before applying them. [Add-on contents and limits](IMPORT.en.md#add-ons).

Run [DPI Detector](DPI-DETECTOR.en.md) before and after the change on your connection. Then open the service on the device you usually use. [How to compare strategies](docs/DETECTOR-COMPARISON.en.md).

## Downloads and sharing

The panel includes its strategy catalog. For remote catalogs, the panel uses HTTPS and checks the catalog signature, file size and SHA-256 before preview.
Before sharing a file, check the lists and DNS settings for private information. The file stays on your device. The panel does not submit it to the catalog.

[Project documentation](README.en.md#documentation).
