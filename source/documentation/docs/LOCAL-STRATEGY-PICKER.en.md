# Strategy picker and orchestrator (beta)

[Русский](LOCAL-STRATEGY-PICKER.md) · [Home](../README.en.md) · [Build 164](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build164)

Both features are available in the five Build 164 packages. They support ASUS AArch64 and ARMv7, OpenWrt 25.12 `aarch64_cortex-a53`, and Keenetic/Netcraze `aarch64-3.10` and `mipsel-3.4`. They help you find settings for your connection and keep strategies that work.

## Strategy picker

Install DPI Detector from the panel if it is not already installed. Checking strategies can take longer on less powerful routers.

1. Open **Strategy picker (beta)**.
2. Choose to compare ready-made strategies or create a new strategy, select the services and start the check.
3. Let all checks finish. Use the default number of runs the first time. Select **Stop and restore** to interrupt safely.
4. Choose a result. Apply it, open it in Import to save it, or use promising results for another round.
5. Test the sites, video playback, seeking and voice communication you actually use. Give the player time to buffer. Save a working strategy using **Export to file**.

The picker restores the starting strategy when it finishes. You choose which result to use.

<a id="youtube-check"></a>

### YouTube checks

Select YouTube before starting the picker. It checks access to the site, the YouTube API and a video delivery server discovered for your connection. If that server cannot be determined, it checks the standard video manifest host. This helps the picker consider the route that delivers video along with access to the site. After applying a result, play a video on your own device, allow time for buffering, and check seeking as well.

<a id="search-runs"></a>

### Number of generator runs

For **Create a new strategy**, two runs are selected by default. Set the number from two to ten when you need more comparisons. Keep the same service selection when comparing results.

<a id="picker-continuity"></a>

### Keeping the picker open

A brief failure to refresh the main panel no longer closes the running picker. To end a check, select **Stop and restore**.

## Orchestrator

The orchestrator keeps running after you close its page.

1. Apply a working main strategy first.
2. Open **Orchestrator (beta)** and choose the sites under **Edit sites and strategies**. Start with automatic candidate selection.
3. Select **Start** and use the sites as usual. On repeated failures the router can try other chains and remember a working result.
4. Select **Stop** to return to your main settings.

Both features are experimental. Results depend on the ISP, site and device.

<a id="media-delivery"></a>

### Video playback

Build 160 adds a [two-minute video check by device](../BUILD160.en.md#playback). The [SmartTube proposal](../BUILD160.en.md#smarttube) covers player data.

On Keenetic and Netcraze upgraded from an earlier release, the orchestrator uses the verified helper Lua from the current package. Stopping it resumes the ordinary startup of your strategy.

For Googlevideo connections, the orchestrator considers signs that data continues to arrive beyond the first packets, when the router kernel provides the necessary counters. A pause, a full buffer, the end of a video or missing counters leave that connection's later behavior unknown. You can use the regular player on your TV, computer or phone. No additional application settings are required.
