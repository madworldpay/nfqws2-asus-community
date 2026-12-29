# Importing and sharing profiles

[Русский](IMPORT.md) · [Home](README.en.md) · [Build 159](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build159)

On ASUS with Entware, OpenWrt, Keenetic and Netcraze, the panel imports strategies and their files. It keeps the WAN interface and device selection from the receiving router.

Look next to Export for the active strategy while the service is running. Each catalog card shows the source and your notes. Use notes to record a date, region or your own test results.

Import shows complete strategies and profiles. You can still load a profile from a file. Search only covers items you can select in the catalog.

<a id="zapret2"></a>

## Import a ready-made strategy

Open **Import strategies → Strategies**. The list includes ready-made strategies and provider profiles, including Zapret2 Magisk presets and profiles from Zemidala, Flowseal and nfqws-menu.

1. Find a strategy by name, source or personal note. Notes are saved in the browser for this panel address.
2. Select the strategy. Open **View details** to see **Contents** and **Changes**.
3. Select **Apply** to save it. Use **Restart** or **Start** when you are ready to run NFQWS2 with these settings.


<a id="export-158"></a>

## Transfer a strategy between routers

Check the strategy, lists and add-ons in the export dialog before saving the JSON. For SmartDNS, check the named source against the profile you want. Transfer device assignments in a separate settings backup. [Export example](SCREENSHOTS.en.md#build158).

When you import a strategy from an older build, the panel checks references to built-in Lua libraries and uses compatible versions. Export to file includes lists, custom resources and explicitly configured destination exclusions.

1. Save your changes on the source router. To include SmartDNS, open the arrow next to Export and select **Include SmartDNS settings**.
2. Select **Export to file**. The browser either asks where to save the JSON file or uses your Downloads folder.
3. On the other router, save or discard any pending edits. Select **Import strategies → From file** and open the JSON. The panel checks the dependencies before you apply the strategy.
4. To keep the DNS profile as a draft, select **Import SmartDNS as a draft**. This option only appears when the file contains a compatible profile. It is off by default. Importing the draft leaves your active DNS unchanged.
5. Check the file name and select **Apply**. Restart NFQWS2 to use the saved strategy. The receiver keeps its own learned list.

An export may include custom lists and scripts. Share it only with people you trust. Only apply a file from a trusted source. Its Lua scripts run when NFQWS2 starts. For older JSON files and partial imports, review the selected blocks, files and warnings before saving. Keep the original file if the panel reports a missing resource.


If the panel is waiting for SmartDNS, confirm the DNS change or let it roll back, then prepare the import again. For a strategy-only import, clear the DNS checkbox and check the preview. [What can block import](CANDIDATE.en.md#profile-import).
## Add-ons

Optional add-ons below the base strategy come from a separate signed catalog. Select a base strategy, then the required add-ons: every checkbox starts off. **Preview** shows added domains, configuration changes and other affected blocks. Only explicitly selected changes are applied after **Save selection**.

**Riot** means Riot service web domains processed using the selected base strategy. Game UDP, matches and voice chat are not verified. The add-on extends domain coverage while retaining algorithms, ports, devices and exclusions. An unrestricted strategy is not narrowed. If safe composition is impossible, the preview explains why; deselect the add-on to import the base profile separately.

The separate tracker-website checkbox for compatible general catalog strategies adds a rule only for the HTTPS websites `nnmclub.to`, `rutracker.org`, `rutor.info` and `tapochek.net` on TCP 443. Peer/DHT and all BitTorrent traffic are not asserted. Other add-ons do not extend that rule’s scope.

Changing the base strategy clears the add-on selection. Changes to selected catalog data require a new preview. If the add-on catalog is unavailable, ordinary import remains available. Compatible domain collections can update without a new build; a new rule type needs package support. Signatures and SHA256 are checked for both the primary HTTPS source and the fixed GitHub fallback; switching sources never bypasses a signature or content error.

[Project documentation](README.en.md#documentation).

## A strategy from Keenetic

In Import, select “Paste a Keenetic strategy”, paste the complete NFQWS2 strategy
or configuration and choose “Convert for ASUS”. The panel adapts resource paths
and previews changes before saving. The other router’s interface, account, queue
and policy are not transferred. Paste NFQWS2 text up to 64 KiB without shell commands; strategies for the older NFQWS are not translated automatically. If a required file is missing, the panel names it. Add lists and blobs separately or correct their references, then preview again. A missing helper Lua requires a compatible package containing it: this import does not install arbitrary Lua files. Referenced files are not downloaded automatically.

<a id="profile-files"></a>
## Where a profile uses a file

Open the file list in the current profile editor. For files with explicit references, the panel shows the names of the sections that use them. It ignores comments and preserves unrecognized expressions. Check custom syntax before deleting a file.
