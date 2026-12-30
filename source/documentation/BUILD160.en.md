# Build 160 · October 20 to December 30, 2026 in review

[Русский](BUILD160.md) · [Home](README.en.md) · [Telegram community chat](https://t.me/nfqws2AsusCommunityChat)

<a id="overview"></a>

From our [first public release](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build62) on October 20 through December 30, the catalog grew to **254 strategies and 628 individual rules**. The project now supports five package targets, local strategy selection, connection monitoring and DNS diagnostics. We plan to expand the catalog in 2027.

## What NFQWS2 Community does

Manage DPI bypass for your home network on the router itself. [Choose a package for ASUS, OpenWrt, Keenetic or Netcraze](DOWNLOADS.en.md) and [sign in to the panel](QUICKSTART.en.md#first-login).

- Choose from [254 strategies](PRESETS.en.md) or [find one that works on your network](docs/LOCAL-STRATEGY-PICKER.en.md). On ASUS and OpenWrt you can [assign different strategies by device](docs/DEVICE-PROFILES.en.md).
- After repeated failures, the [orchestrator](CANDIDATE.en.md#generator) can try another strategy for new connections. Use [DPI Detector](DPI-DETECTOR.en.md) to compare results before and after a change.
- You can also set up [SmartDNS](SMARTDNS.en.md) or a [Telegram proxy](CANDIDATE.en.md#mtproto). Availability depends on your router and operating system.

## What’s new

<a id="playback"></a>

### See when video transfers pause

Enable `googlevideo.com` in the orchestrator and start it. In **Video check** (Проверка видео), select a device by the end of its address or leave **All devices** selected. Click **Check video** (Проверить видео), play a YouTube video and keep the tab open for two minutes. Allow about six more seconds for the last TCP/TLS and QUIC events. The panel marks results incomplete if observations are missing. Choose **Finish early** (Завершить раньше) to see results so far.

Compare the time playback stalled with the transfer pauses and resumptions shown for each connection. A full buffer can pause a download while playback continues. A gap in measurements leaves the cause unknown. The check leaves strategy settings alone and needs no access to the TV. [Reading the events](docs/LOCAL-STRATEGY-PICKER.en.md#media-delivery)

<a id="smarttube"></a>

The router cannot measure the player’s buffer. We [asked SmartTube to share playback events and buffer levels](https://github.com/yuliskov/SmartTube/issues/6766). Add a 👍 reaction on GitHub if this would help you. The current check only uses observations from the router.

<a id="detector"></a>

### DPI Detector 5.0.0-alpha.22

The [DNS check](DPI-DETECTOR.en.md#dns-results) retries after a missing first reply. A correct second reply prevents one lost packet from looking like a mismatch. If both attempts time out, check DNS connectivity. The panel can also read older alpha.21 reports. Open **DPI Detector** to check the installed version and update the utility if needed.

<a id="feedback"></a>

### Rate the installed build

Open the update dialog and check the **Installed** version. Your feedback applies to that build. You can update without rating it.

- **Works well** sends a positive rating immediately.
- **Having trouble** opens a form. Choose one of 27 topics or add up to 500 characters if you like. You can review your message before submitting it. The panel may offer to include an error from removing DPI Detector or managing MTProto in the same tab within the past 15 minutes.

The developer receives your rating, build number, platform, router model, firmware version when available, and a code that lets you change your vote for this build. Rating it again from the same installation replaces your previous vote. The panel includes any topic and comment you provide. It attaches no logs or reports. Keep passwords, addresses and keys out of the comment.

<a id="sidebar"></a>

### Read the lights next to Frank

In the expanded desktop sidebar, the tree lights are on while NFQWS2 is running. The star lights up when the panel finds an update, even if the service has stopped. When the service is off, click Frank to open the **Rabbit song** menu.

[All eight combinations in light and dark themes](SCREENSHOTS.en.md#build160) · [How to update](PACKAGE-UPDATES.en.md#panel-update)

<a id="catalog"></a>

**Catalog** — 254 strategies and 628 individual rules, counted separately. Since Build 159, each author has 0 added and 0 updated strategies. None were removed.
