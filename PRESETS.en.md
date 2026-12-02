# Preset catalog

## Choosing a strategy

Open **Import strategies → Strategies**. The same list contains **Ready-made strategies** and **By provider**, including ready-made Zapret2 Magisk presets. Search by name, source or personal note. [Import guide](IMPORT.en.md#zapret2).

Select a strategy and open **Preview** to check its contents and changes. Click **Apply** to save the settings. Use **Start** or **Restart** separately to put the settings into effect. An imported SmartDNS profile is saved as a draft and connected separately in SmartDNS.

Use **From computer (JSON)** to open your own file. This works even when the catalog is unavailable. You can undo the last import as long as its data has not been edited separately.

Check the result from the intended device: website loading, video playback and
seeking, and voice connections. If you find an option that works well, **share
the strategy and your test result** — this helps improve the catalog.
Open **Export / share**, select the strategy and its files, specify
the provider and result, check the preview, and click **Send**.

<a id="profiles-with-detector-results"></a>

## Archived profiles with Detector results

The measurements below are from signed catalog revision 6, published on 7 November 2026 with 30 profiles. **DOM.RU · Тульская область** was updated and **Билайн · Москва** was added. Their descriptions show separate TCP, HTTP, TLS and QUIC results.

DOM.RU was tested twice with an empty `auto.list`: TCP 93/110 and 89/110; HTTP 16/35 and 15/35; TLS 1.2 24/35 and 19/35; TLS 1.3 24/35 and 20/35; QUIC 6/21 and 5/21. AUTO learns afresh. These measurements apply to the public copy on one connection; the personal 97/110 result in the [historical example](docs/DETECTOR-COMPARISON.en.md) belongs to a different configuration.

Beeline retains the original configuration's measurements: TCP 86/110, HTTP 32/35, TLS 1.2 and TLS 1.3 both 31/35, and QUIC 16/21. Accumulated AUTO history was removed from the public copy, which has not been separately tested with traffic. Save your own lists and review the import preview. User-modified Lua requires review and explicit acknowledgement; the profile does not replace it automatically.

## Add-ons and checking results

**Add-ons** below the base strategy provides checkboxes that start off. Riot adds web domains to the selected strategy; the separate tracker-website add-on keeps its own limited scope. All selections go through the combined preview. [Add-on contents and limits](IMPORT.en.md#add-ons).

Descriptions of measured profiles should include the date, provider, region, mode, repeated-run count and separate TCP, HTTP, TLS 1.2, TLS 1.3 and QUIC success ratios with original denominators. These metrics belong to the measured configuration and resources. If parameters or lists change for publication, earlier figures do not establish the new copy’s result. A Detector percentage does not replace checking pages, video or voice.

## Downloads and sharing

The panel includes its strategy catalog. For remote catalogs, the panel uses HTTPS and checks the catalog signature, file size and SHA-256 before preview.
Profiles submitted through **Export / share** arrive in the project mailbox
for manual review. They are not added to the catalog automatically. Router
administration panels are separate from the public strategy source.

[Project documentation](README.en.md#documentation).
