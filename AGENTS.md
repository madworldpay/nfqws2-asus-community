# Community links

- Keep the project chat visible near the top of both `README.md` and `README.en.md`: https://t.me/nfqws2AsusCommunityChat.
- End every new or updated GitHub release description with `[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)` (use `Telegram community chat` for English descriptions).
- Keep the localized community chat link in the panel footer, separate from the MTProto installer and the temporary technical access channel.
- After a successful panel update, show the same unobtrusive chat link and a copy-link action in the update dialog. Reuse the LAN HTTP-compatible clipboard helper and report copy failures honestly.
- The footer change is prepared for the next build. Do not republish existing binary packages or increment the build just for this link unless the user asks.

# Build scope

- An unqualified build request covers all supported ASUS, OpenWrt, and Keenetic/Netcraze targets. An explicit platform restriction applies to that release. When the user asks to prioritize the work, finish ASUS and OpenWrt before Keenetic/Netcraze.
- For a combined release, use one Build number and prepare and verify all requested platform packages before publishing its tag. Publish platform-only builds separately only when the user explicitly asks for that scope.
- Before each new build, freshly verify the exact zapret2 binary, provider, shared files, and the selected dependencies against their trusted upstream versions, commits and SHA-256 hashes. For a build for all targets, check for updates for every bundled utility, including SmartDNS, DPI Detector, and MTProto. Read the official zapret2 upstream changes and record the selection or reason for keeping pinned inputs. Resolve any missing verification before building.
- Before publishing a new build, personally start the upgrade from the current published build using the panel's standard Update button. For a build for all targets, verify this on all four owner routers: MAIN ASUS, RT-AC87U on OpenWrt, Netcraze Ultra NC-1812, and Keenetic Extra KN-1711. On each router, verify installation of its exact release candidate and the new build reported by the panel. Publish the combined release once all four upgrades succeed.
- For a build for all targets, verify that each bundled utility works through its normal workflow on each of those routers where it is supported. Check the actual result of the operation with the installed release candidate.
- In every release description, list updating through the panel, installing manually, and transferring a package with SCP or WinSCP. Link to the localized update guide in the exact release tag, including `#manual-install` and `#scp`. Put these links before the Telegram community link.
- Verify the documented manual path with the exact release packages for ASUS, OpenWrt IPK and APK, and Keenetic/Netcraze before publication. Check the resulting version, settings and service state. The manual path must work when the panel updater is unavailable.

# Strategy publication

- Keep strategy benchmarks private across releases. Exclude measurements, scores, run counts, raw reports, comparison screenshots and empty result placeholders from catalog profiles, embedded resources, source distributions, package files, documentation, release notes and panel update notes.
- Preserve the user's ability to run DPI Detector and compare reports locally. Keep test evidence tied to the exact configuration, resources and software versions in the private verification record. Never include a user's learned history, device identifiers or private logs.
- Before signing and again before publication, check decoded catalog entries and attachments, generated packages, screenshots, guides and release text. Follow `source/project/profile-catalog/README.md`.
- State the catalog size and changes since the last public build in release notes and the update dialog. Count selectable strategies once. Report additions and functional updates separately for each author. Distinguish editorial changes to existing descriptions.
