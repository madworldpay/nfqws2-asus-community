# Active strategy and automation

[Русский](STRATEGY-AUTOMATION.md) · [Home](../README.en.md)

Build 153 includes these features for ASUS, OpenWrt, Keenetic and Netcraze in the [supported packages](../DOWNLOADS.en.md).

<a id="active-strategy"></a>

## Active strategy in the header

The current strategy name is visible at the top of the panel. Select it to open **Import strategies** and find your highlighted strategy. If the strategy has not been saved in the catalog, the panel offers to export it as a JSON file. You can include SmartDNS settings if needed.

This makes it easy to check the active strategy and share it. [Import and export guide](../IMPORT.en.md).

<a id="navigation"></a>

## Shared navigation

The tabs and top controls remain available while switching between sections, including the generator, orchestrator, DPI Detector and automation. The current tool is highlighted in the shared tab bar. Return to the main settings with one selection.

<a id="reserve-vpn"></a>

## Reserve VPN

If a site becomes unreachable, the router can use an existing outbound VPN connection as a fallback for its IPv4 addresses.

1. Open **Automation → Reserve VPN**.
2. Choose a suitable connection under **Existing VPN connection**, for example WireGuard or OpenVPN. Set up and connect it on the router first. Use common strategy mode.
3. Select **Save** at the top of the panel. If the list is empty, check that an outbound VPN with a suitable route is available and select **Refresh**.

A fallback applies to addresses where direct HTTPS access has been confirmed to fail and the selected VPN succeeds. Existing routing rules take priority. The fallback route is removed after access recovers or the route expires. The section displays the connection state and number of active reserve addresses. Select **Disabled** and save to disable the fallback.

<a id="automatic-check"></a>

## Automatic strategy check

The router can regularly check how well your strategy continues to work. When it confirms a regression, it starts the generator to look for an improvement.

1. Install [DPI Detector](../DPI-DETECTOR.en.md) through the panel and start NFQWS2 in common strategy mode.
2. Open **Automation → Automatic strategy checks**.
3. Enable **Check automatically**, enter the **Check interval, days**, and save. The default interval is 30 days. Whole numbers from 1 to 3650 are accepted.
4. Use **Check now** to start a check immediately and follow its progress in this section. A new profile gets an initial reference result. Later checks compare results under matching network conditions.

When a regression is confirmed, the generator runs once the router is free. If the orchestrator is running, the check waits until it stops. The picker temporarily changes the strategy and restores the original afterward. Select **Open generator** to review and apply the result manually. [Strategy picker guide](LOCAL-STRATEGY-PICKER.en.md).

<a id="auto-apply"></a>

## Automatically apply improvements

The **Automatically apply improvements** option is in the same section and is off by default. Enable and save it if you want the router to apply verified improvements on its own.

A candidate must confirm an improvement and preserve previously successful connections. The router checks again after applying it and restores the original strategy if the result regresses. With manual selection, the result remains in the generator until you make a decision.

<a id="catalog-update"></a>

## Build 153 catalog update

The package includes 255 ready-made strategies. Ростелеком · Дальний Восток (Rostelecom · Far East), by `nfqws2-asus-community`, has been updated. Open **Import strategies → Strategies**, find it by name, preview and apply it, then restart NFQWS2.

[Preset catalog](../PRESETS.en.md) · [Import and export](../IMPORT.en.md)
