# Build111 Keenetic pair migration

This document describes the Build 111 two-stage migration and its recovery boundaries.

The existing Build110 updater first installs bridge panel `1.3.3+b111-3` with its exact existing core `1.3.3+community108-1`. The bridge then prepares a separate update to core `1.4.2+community111-1` and panel `1.4.2+b111-4`. The legacy three-panel manifest and legacy installation path remain supported.

## Signed inputs

The protected `keenetic-release` inbox contains:

- `keenetic-pairs.tsv` and its detached signature: exactly three architecture rows, five tab-separated fields `architecture`, `core version`, `core SHA-256`, `panel version`, `panel SHA-256`.
- `rollback-keenetic-pairs.tsv` and its original detached signature: the unmodified Build110 pair manifest, binding the installed old core. Its old panel is not the rollback panel.
- `SHA256SUMS-keenetic.txt` and its detached signature: the legacy bridge manifest, binding the installed bridge panel.
- All four archives, named `<sha256>.ipk`, owned by root with mode 0600 and one hard link.

Only the exact bridge-to-final migration has a supported rollback provenance. A later upgrade from a final 1.4.2 panel needs a corresponding reviewed rollback manifest contract; it currently fails closed.

## Packaging

Package `keenetic/pair-service.sh` at `/opt/lib/nfqws2-asus/keenetic-pair-service.sh`, root-owned, mode 0755. Include the `keenetic-pair-*.php` public assets and the updated updater, guard and store. Rebuild the shared frontend so its public-asset manifest includes these files. The helper's process identity and service-stop primitives are copied verbatim from `source/installer/install.sh::keenetic_emit_worker`; a regression checks this parity.

The HTTP prepare request verifies signed metadata and archive sizes, reserves an operation and starts the installed detached worker. The existing update watchdog owns the preparation child for at most 300 seconds; its exact process identity keeps status polling from declaring a live preparation interrupted after 15 seconds. Archive hashing/copying and runtime staging run outside the HTTP request, with visible preparation phases and no service or package-manager mutation. The child uses the installed PHP configuration (including OpenSSL) with CGI input/execution timers disabled. A killed or expired preparation becomes interrupted and never applies the package.

Preparation keeps all four verified archives in the existing journal and stages a private PHP execution closure under `/opt/lib/nfqws2-asus/keenetic-pair-runtimes/operations/<id>/runtime`, including the trusted packaged platform profile and service helper. Every executable ancestor must remain root-owned with safe permissions and no symlinks. The legitimate UID 1001 owner of `/opt/var` is preserved; no trust exception or ownership change is applied there. A closed per-id journal reference binds cleanup to this fixed runtime namespace. Rotation removes only indexed files for that operation, retaining unknown files and unresolved recovery evidence. The operation identity binds target and rollback hashes plus the execution closure. Apply uses the saved closure, not source files that the new panel can replace.

## Transaction and recovery

The transaction holds the existing update, operation and critical leases. Before stopping anything it verifies the installed old pair's immutable files, every archive's control record and bounded payload inventory, the complete foreign package database, exact engine actor, and a dry-run plan containing only the two expected packages. No dependency bypass is used. Current legacy panel preflight allows 90 seconds; pair, rollback and status-normalization dry-runs allow 120 seconds each. The 300-second preparation guardian and 300-second mutating package-manager bound remain unchanged.

It flushes checkpoint files and their directory entries before external effects, records stop intent, stops only the verified original engine, waits for that process to exit, and snapshots the complete accepted settings tree with hashes, modes, ownership and symlink targets. The free-space check reserves two settings copies, both payload sizes and an additional 16 MiB. New signed paths are verified individually; collisions with existing owner files are rejected before installation. It then installs the pair, checks exact installed versions and payloads, checks owner settings, and restores the original running/stopped state. Only those checks permit `succeeded`.

A settled partial failure installs the exact signed old core and bridge panel with `--force-downgrade`. Already-current packages remain current; `--force-reinstall` and its implicit dependency override are not used. A failed-preinst `deinstall` residue is repaired only after the old immutable payload and versions are proved: standard dependency-checked removal of the affected panel, or panel then core when necessary, followed by installation of the exact signed old archives. The dry-run accepts only those own actions and bounded exact solver notices. A foreign dependency action stops recovery. If a failed unpack leaves damaged files while still reporting the old version, exact payload verification fails closed for operator recovery. It builds and verifies the entire saved settings tree in a sibling directory before swapping it into place, verifies old payloads, versions and foreign package records, checks removal of new-only immutable files, and then restores the original service state. The replaced settings tree is retained at `/opt/etc/nfqws2.pair-recovery-<operation-id>`; its reference and backup manifest hash remain in the private operation directory. The quarantine reference is deliberately retained during cleanup.

The package manager inherits an independent `manager.lock` lease. Failure to close that lease, a 300-second deadline, or more than 65536 output bytes prevents concurrent rollback and automatic service restart. A failed rollback or killed worker retains `quiesce.json`, signed rollback archives, runtime and backup evidence. Ordinary guarded panel mutations then return `recovery_required`, including when the operation's journal row has rotated away. There is no automatic guardian-driven recovery after SIGKILL or power loss; operator recovery is required. Do not delete the checkpoint to bypass that condition.

## Local verification and remaining acceptance

The isolated tests use real synthetic IPK archives and a compiled test daemon in private mount, network and PID namespaces. Only the opkg boundary is simulated. They cover normal and detached success, partial core failure, restoration of running and stopped states, changed owner settings, unavailable or incorrectly signed rollback inputs, a failed second preflight without unnecessary reinstall, missing new signed blobs, owner-path collisions, foreign dependency plans, rollback staging failure, rollback failure, inherited child-writer leases, excessive manager output, and a killed worker. The detached test changes the original updater source after preparation to prove use of the saved closure.

The package inventory reader also accepts all three normalized official 1.4.2 provider payloads produced by the existing package writer. A temporary fresh frontend and the actual panel payload writer also produced a 330-file inventory accepted by the reader; that check used a synthetic control record and was not a release artifact. Synthetic tests complement target-platform release acceptance; they do not by themselves establish deployment or publication readiness.

A separate private namespace check exercised actual Entware opkg `80503d94e356476250adaf1f669ee955ec26de76` (2025-11-05): paired upgrade and downgrade, failed core/panel preinst and panel postinst, dependency-checked old-package status normalization, conffile preservation, and inherited FD4 held by a postinst child. Exact dry-run transcripts are retained in `tests/fixtures/keenetic-opkg-plans.json`. This verifies the package-manager semantics on x64 synthetic packages; it does not substitute for the release packages and target-router acceptance.

The current production PHP `manager()`, `normalizeOldIntent()`, `versions()`, `foreign()` and snapshot/inventory code were then exercised directly against that real opkg in four isolated cases: normal pair, panel preinst failure, core preinst failure and panel postinst failure. All four restored the exact old package versions, healthy installed status, payloads and modified owner config. The compiled-daemon tests separately exercise service actor control and detached execution.
