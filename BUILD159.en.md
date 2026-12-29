# Build 159 · Changes and upgrade checks

## [Recovering an interrupted SmartDNS setup](SMARTDNS.en.md#dns-recovery)

If setup stopped before SmartDNS started on ASUS, the panel explains why updates are blocked. Select **Check DNS and finish recovery**. Once the router verifies that its own DNS responds, retry update preparation. Your draft is kept.

## [Installing on Keenetic and Netcraze](UPSTREAM.en.md#entware-web)

New installations use the vendor web package 3.1.5. The installer recognizes earlier standard entry pages and protects owner edits if it detects a conflict.

## [Profile files](IMPORT.en.md#profile-files)

The editor shows which sections reference a selected file, so you can check what a replacement will affect.

[Panel update](PACKAGE-UPDATES.en.md#panel-update) · [Manual installation](PACKAGE-UPDATES.en.md#manual-install) · [SCP and WinSCP](PACKAGE-UPDATES.en.md#scp)

The catalog contains 254 strategies. Compared with Build 158, each author has 0 additions, 0 updates and 0 removals.

We used the panel Update button on two ASUS routers, a Keenetic Extra and a Netcraze. Each ran **158 → 159 → 158 → 159**. We checked package files and settings after each step. We tested the OpenWrt APK in an isolated ARM64 environment with package scripts disabled and checked the scripts separately. Physical OpenWrt testing is pending.
