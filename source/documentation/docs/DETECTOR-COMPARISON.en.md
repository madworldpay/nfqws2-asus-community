# How to compare two strategies

[Run a check](../DPI-DETECTOR.en.md) · [What to include in a report](../DIAGNOSTICS.en.md#report-158)

[Русский](DETECTOR-COMPARISON.md)

Use the same connection for both strategies. If you have several routers, check which one your test device uses.

1. Click **Export to file** to save the current strategy. Record its name, service mode and DNS settings.
2. Open **DPI Detector**, choose your tests and wait for them to finish. Press **S** and download the file from **TXT reports**. [How to run the check](../DPI-DETECTOR.en.md).
3. [Import another strategy](../IMPORT.en.md), apply it and restart NFQWS2. Keep the same DNS settings to isolate the effect of the strategy.
4. Repeat the same tests. Save the second report under a different name. Compare matching addresses and protocols. If results vary, repeat both checks.
5. Try the service on your device. Play and seek through a video or check audio during a call in the app.

To switch back, choose **Import strategies → From file**, open the original JSON, apply it and restart the service.

Keep reports private. They may include network details. You can use the notes field in the catalog to remember where you use each strategy.

[Strategy catalog](../PRESETS.en.md)
