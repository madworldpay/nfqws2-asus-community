# Historical ASUS SmartDNS source for Build 112

This note records the SmartDNS Live source overlay prepared for the ASUS AArch64 and ARMv7 Build 112 packages. The [historical Build 112 manifest](metadata/asus-smartdns-build112.json) records the package and helper fingerprints. For Build 114, see the [source manifest](metadata/build114-source.json) and the [ASUS SmartDNS sources](project/asus/smartdns/).

The parent-path fix calculates ancestors within the shell and retries a failed metadata lookup once after 20 ms. A successful result still has to pass the directory type, ownership, and permissions checks. The installer and the rest of the SmartDNS runtime were carried forward from the candidate.

The retained `project/asus/build.py` predates the SmartDNS Live package overlay. The ASUS release archives were packed using the existing candidate payload and this source correction, with POSIX USTAR headers for the stock Build 111 updater. The manifest records the exact package digests and the per-architecture digests of the carried-forward native `stat-proof` and `live-process-owner` helpers. Corresponding source and compiler provenance for those two helpers is unavailable in the retained source tree.
