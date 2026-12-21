# Strategy picker and orchestrator (beta)

Both features are available in the five Build 153 packages. They support ASUS AArch64 and ARMv7, OpenWrt 25.12 `aarch64_cortex-a53`, and Keenetic/Netcraze `aarch64-3.10` and `mipsel-3.4`. They help you find settings for your connection and keep strategies that work.

## Strategy picker

Install DPI Detector from the panel if it is not already installed. Checking strategies can take longer on less powerful routers.

1. Open **Strategy picker (beta)**.
2. Choose to compare ready-made strategies or create a new strategy, select the services and start the check.
3. Let all checks finish. Use the default number of runs the first time. Select **Stop and restore** to interrupt safely.
4. Choose a result. Apply it, open it in Import to save it, or use promising results for another round.
5. Test the sites, video playback, seeking and voice communication you actually use. Give the player time to buffer. Save a working strategy using **Export to file**.

The picker restores the starting strategy when it finishes. You choose which result to use.

## Orchestrator

The orchestrator keeps running after you close its page.

1. Apply a working main strategy first.
2. Open **Orchestrator (beta)** and choose the sites under **Edit sites and strategies**. Start with automatic candidate selection.
3. Select **Start** and use the sites as usual. On repeated failures the router can try other chains and remember a working result.
4. Select **Stop** to return to your main settings.

Both features are experimental. Results depend on the ISP, site and device.
