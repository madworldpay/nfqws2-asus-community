# Supplemental strategy collections

Existing Magisk IDs and original source credits remain stable. The catalog
keeps the v2.3.10 release pin. Its preset, list, blob and module Lua inputs match
the corresponding files in [v2.3.11](https://github.com/zapret-discordyoutube/magisk-zapret2/tree/3c2962af0b5dedbb388cebe17fd99dfdd94dc1cf/zapret2).
The router uses its own import validation and packaged Lua runtime.

## Magisk compatibility in Build 164

The two game-filter presets use their original methods. Each portable document
ships only the module functions it needs. The converter adapts header access,
fragment dispatch, timestamps and TCP flag names to the bundled Lua API.
The TLS helper shares the caller's Lua scope. The exact upstream CRLF option
uses the function's verified default. Other escaped operands stay unsupported.

Two names for Simple Bypass resolve to one HTTP template. Both source IDs
remain readable. The source omits the definitions of stun2 and discord_active,
so those three entries stay unavailable. The separate Avatar and Flowseal
collections use their own verified resources.

## Avatar

Source: [avatarDD/zapret-gui](https://github.com/avatarDD/zapret-gui/tree/582e518cddde85187bec0aac9b38dee94f9a4186),
commit `582e518cddde85187bec0aac9b38dee94f9a4186`, snapshot
`2026-11-21T20:49:20Z`. The card date denotes this exact snapshot, not a locally
measured result or a claimed per-file modification date. Original raw JSON bytes,
SHA-256 and Git blob SHA-1 are retained in `collections.json`. Their Git blob SHAs
and the LICENSE blob were checked against the GitHub contents API at that commit.

Copyright (c) 2026 avatarDD. MIT permission applies to these source JSON files;
the complete copyright, permission and warranty notice is embedded unchanged in
`collections.json` under `collections.avatar.license_text` so it travels with the
package data. Its SHA-256 is
`7d77b4d431ad88152fab3e33550437729df283dbd9a1dea5ea1776dc8e82b2de`.

Four combined templates are accepted:

- `tcp_alt1`: HTTP/TLS fake with MD5 + multisplit; QUIC fake ×6.
- `tcp_hostfake`: HTTP/TLS MD5 fake ×3 + hostfakesplit; QUIC fake ×6.
- `full_combo`: HTTP/TLS fake + multidisorder, TLS sequence offset −10000;
  QUIC fake ×6. `tcp_alt2` has identical enabled profile arguments and is recorded
  as a source alias, not a second template. Both original raw files and hashes
  are retained.
- `tcp_oob`: preserve the source HTTP marker `method+2`, both fixed TTL values 4,
  and the effective TLS split offset 1. Source `fakedsplit:pos=1,midsld` is
  canonicalized to the single marker `pos=1`. Pinned zapret2 v1.0.7 commit
  `038c97e5819df10f8e8c22a2f1fffe57f2f7379b` calls `resolve_pos()` from
  `fakedsplit`; its C `posmarker_parse()` first calls `parse_int16()`, whose
  `atoi()` accepts numeric prefix 1. Thus the original resolves to `PM_ABS,1`
  (Lua's returned position is 2), not `midsld`. A test compiles only these pure
  unchanged parser functions to verify that equivalence. No TCP urgent/OOB flag
  is invented, despite the upstream template's name.

Every accepted template uses exactly the already packaged `zapret-lib.lua` and
`zapret-antidpi.lua` by their existing resource IDs, lengths and SHA-256 hashes.
`fake_default_http`, `fake_default_tls`, and `fake_default_quic` are built-in blob
names of the pinned engine and the importer's closed `BUILTIN_BLOBS` list. No new
Lua, blob bytes, guessed aliases, fallback files, DNS changes or service actions
are introduced. HTTP/TLS ports remain 80/443 and QUIC remains UDP 443. Import
preview resolves the full dependency closure and rejects missing package bytes.

Not added:

- `quic_only`: the existing Build105 `fake_2_n2` entry
  `4f3785fd6c53a9be63480cd6` already provides `fake_default_quic` ×6. The Avatar
  profile's additional L7/payload guards do not establish a new technique.
- `tcp_default`: omitted for technique-level novelty, **not** asserted to be an
  identical full-program duplicate. Build105 already provides fake+multisplit
  examples, including `ac89334af827a86e8b3a7d64` and
  `797e2b590e9de155191490eb`; its exact three-profile assembly was not matched.
- `tcp_syndata`: its `--filter-l7=http/tls` and nonempty payload restrictions
  prevent SYN from reaching `syndata`. A useful phase-zero/window adaptation
  requires an explicit limited host/IP scope, hostname cache and warm-up, as in
  the existing synthesis semantics. The source supplies no such target scope;
  no arbitrary targets, global phase-zero rule or inert success claim is added.

## Zemidala

The package uses [zemidala/nfqws2-strategies](https://github.com/zemidala/nfqws2-strategies/tree/8f96c2a5b94bed236c33b1bf79fc2514820825c1),
commit `8f96c2a5b94bed236c33b1bf79fc2514820825c1`. The catalog contains 95 rule
chains, including the 88 existing chains and seven new TLS chains from the
upstream submission queue. The new rules use built-in or literal payloads and
pass NFQWS2 1.0.8 configuration checks on ARMv7, AArch64, and x86_64.
The package retains Zemidala attribution. Contributor hashes and submitted
targets stay upstream.

The common packager checks the roster and hash of every bundled rule. The
`NFQWS_ZEMIDALA_OFFLINE_INPUT` option uses the same checks. The index also pins
the size and SHA-256 of every source page for the online fallback.

Rules use the existing `user.list`. Thirteen rules reference `tls_clienthello`
and use the verified stock file under a separate resource name. Four additional
chains require original blob files that lack verified bytes.

Provider labels come from submissions.

## Flowseal

The collection tracks [Flowseal 2.0.0](https://github.com/Flowseal/zapret-discord-youtube/releases/tag/2.0.0),
commit `7c8937de28e0cf6534e565f2ee3820450018e7f0`. It contains the default
packet profiles of all 24 `general*.bat` files and two alternative YouTube
modes for `general.bat`. There are 26 entries, including 22 additions and the
four retained strategy IDs for `ALT14`, `FAKE TLS AUTO ALT4`, `YouTube WS`, and
`YouTube WS2`.

The release moved YouTube WS into the shared launcher. `YouTube WS` now uses
`ws-fake`, `YouTube WS2` uses the release's default `ws-disorder`, and
`YouTube WS3` exposes `ws-disorder2`. Each uses `general.bat` for the other
rules. The other 23 launchers use the default WS mode in the router presets.
The original launchers, shared mode definition, license notice, and dependency
hashes are retained in `collections.json`. The two legacy helper resources
stay verified for reimporting strategies exported before this update.

The router configuration expands the two common exclusion filters and uses
the distribution's exact lists and referenced fake payloads. It includes the
two WS Lua helpers and `quic-upgrade.lua` where used. The existing pinned NFQWS2
1.0.8 libraries supply the core Lua API. The adaptation omits the Windows
launcher, Windows user list files and the default-disabled game profiles.
The Linux router service supplies the packet capture ports from the source.
