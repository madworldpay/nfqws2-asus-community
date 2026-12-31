<a id="build163"></a>
<a id="build162"></a>
<a id="build161"></a>
<a id="build160"></a>
<a id="build159"></a>
<a id="build158"></a>

# Build 163 · Features and upgrade checks

**[Build 163 highlights](BUILD163.en.md#overview)** · [Update progress](BUILD163.en.md#updates) · [Video check](BUILD160.en.md#playback) · [DPI Detector alpha.22](BUILD160.en.md#detector) · [Feedback](BUILD160.en.md#feedback) · [Frank and the tree](BUILD160.en.md#sidebar)

[Upgrade from 162](PACKAGE-UPDATES.en.md#panel-update) · [Upgrade from 156](#from-156) · [Test coverage](#checks) · [Error codes](#diagnostics) · [Русский](CANDIDATE.md)

If an interrupted SmartDNS setup blocks an update on ASUS, check the router DNS and finish recovery in the panel. You can also see where a profile uses a file before replacing it.

- [Resume an update after SmartDNS setup stopped on ASUS](SMARTDNS.en.md#dns-recovery)
- [See where a profile uses a file](IMPORT.en.md#profile-files)
- [Keenetic and Netcraze installer checks for web package 3.1.5](UPSTREAM.en.md#entware-web)

## Features carried over from Build 158

[Get a package](DOWNLOADS.en.md) · [Update](PACKAGE-UPDATES.en.md#panel-update) · [Screenshots](SCREENSHOTS.en.md#build160) · [All changes](CHANGELOG.md#build163)

<a id="keenetic-rule-recovery"></a>

## Rule recovery on Keenetic and Netcraze

At startup the service checks whether its rules survived a network table rebuild. If the router removed them, the service makes up to five attempts one second apart. A successful first check adds no delay. A late network event cannot restart a service you stopped.

<a id="catalog"></a>

## Strategy catalog

Build 163 includes **254 strategies and 628 individual rules**. The catalog matches Build 162. Each author has zero additions and zero updates. The provider section has one [Дом.ру v2 strategy](PRESETS.en.md#provider-strategies).

<a id="profile-import"></a>

## Profile import

You can apply a strategy on its own while SmartDNS checks its settings. The panel waits up to 0.4 seconds for a brief write in another tab to finish. Click Apply once.

If the import includes DNS or an earlier transaction may need to restore DNS settings, open SmartDNS. Confirm the changes or wait for rollback, then prepare the import again. Resolve any DNS conflict first. Package updates also block writes. Import keeps running jobs intact.

<a id="devices"></a>

## Device profiles

On ASUS and OpenWrt with panel 158 or later, leave **Per device** enabled. Let any profile changes finish, then prepare the package. Check assignments, saved strategies and the draft after updating. If your old panel blocks the download, follow [the previous version instructions](#from-156).

Keenetic and Netcraze hide the device profiles tab. If profile files are present, the panel backs up assignments, the draft, the last working version and saved strategies before updating. If a new profile appears or a link replaces a file, recovery stops. For `recovery_required`, keep the error code and operation ID. Check the backup before retrying the update.

<a id="openwrt"></a>

## OpenWrt update checks

The panel now recognizes the orchestrator helper when recording the installed package before replacement. It can detect changes to that file. If an older panel stopped while checking files, [check the installed version over SSH](PACKAGE-UPDATES.en.md#openwrt-package-state).

<a id="mtproto"></a>

## MTProto on Entware

Sign in as an administrator. Open **Telegram proxy → Without Docker**, select **Entware**, enter the router address and choose an unused TCP port of 1024 or higher. Select **Install on this router**. After Telegram replies through the proxy, open the link on your phone. Confirm that you can connect and send a message.

Choose **Update on this router** for an installation managed by the panel. It keeps the port and secret. If the panel cannot manage an existing third-party proxy, keep it on its original port and test the new one on a different port. [View the dialog](SCREENSHOTS.en.md#telegram).

If the action is unavailable, check your panel build, administrator sign-in and Entware installation. Leave the existing proxy running while testing a free port. Keep the Telegram link and secret private.

<a id="access"></a>

## Sign-in

[Which account to use](QUICKSTART.en.md). On ASUS and OpenWrt, select Disable password and confirm. Blank fields alone do not change access.

<a id="dns"></a>

## SmartDNS

On Keenetic and Netcraze, installing the utility and selecting the clients’ resolver are separate steps. [Check both tested devices and restore previous settings](SMARTDNS.en.md).

<a id="ark-check"></a>

## ARK

In Build 156 an active backup blocked another preparation. Restore returns ASUS settings from that backup and can turn several protection features back on at once.

Open the ARK check. If a previously disabled switch has returned to its original state, choose **Prepare again**. Review the features that will be turned off before confirming. The panel retains the first backup. To re-enable ASUS features, choose **Restore backup** and review the list first. If another switch became active or its value changed, the panel reports a conflict. Compare the settings with ASUS. If all switches are already off but ARK is still loaded, reboot from the ASUS interface and check again.

On Merlin 3006.102.10 check the two-way IPS setting in AiProtection. After changing ASUS settings, refresh the ARK check. Firmware version alone cannot establish what caused a switch to change.

<a id="export"></a>

## Export

Check the JSON contents before saving. For SmartDNS the panel identifies the active profile, draft or previous file. Repeat export if the profile changed after review. Device assignments require their own settings backup. [SmartDNS](SMARTDNS.en.md) · [Export example](SCREENSHOTS.en.md#build160).

<a id="generator"></a>

## Generator and orchestrator

Before starting, check the selected strategy against its packaged Lua files. For `incompatible_lua`, compare the entire set with the installed engine. Back up custom files first. For `port_not_intercepted`, check whether the TCP and UDP lists cover the required protocol port. The panel listening port is a separate setting.

<a id="checks"></a>

## How we tested Build 163

In a virtual ASUS AArch64 environment we checked installation, user changes through rollback and the router’s own DNS over UDP and TCP. We also checked settings restoration on both ASUS architectures and isolated firewall recovery logic for both Keenetic and Netcraze packages. Physical router results in the [compatibility table](COMPATIBILITY.en.md) cover Build 162.

Bench tests covered 162 → 163 → 162 → 163 with profiles, drafts and lists preserved. OpenWrt 25.12 APK replacement and the update scripts were tested separately in isolation. We did not use physical OpenWrt hardware. A service restart alone does not establish a package rollback. We also tested removal and reinstallation for all five targets on the bench.

<a id="diagnostics"></a>

## Diagnostics

Open **Error codes** in the panel. Enter the code with or without brackets. For example, `download_failed` indicates a failed download. Check the section because several services can use the same code. Include the section and code when searching the forum. [Search example](SCREENSHOTS.en.md#build160).

In the update dialog choose **Copy error**. The report separates the original failure, operation result and current error. If the cause is unknown, keep the stage and operation ID if present. Older reports may lack an ID. Review the text before posting and keep full installer logs private.

For a console failure such as `[install_download]`, copy the code including its brackets. The equivalent panel update step uses `download_failed`. The fallback `install_unknown` means the installer has no confirmed cause. Check installed version and service state first.

For SmartDNS, compare the last job ID with the current request. For package rollback, keep the first failure and the recovery outcome. You can refresh status without starting another installation.

<!-- error-catalog -->
| Section | Code | Next step |
|---|---|---|
| Update | `auth_required` | Sign in again, then repeat the action you need. Installation is never retried automatically. |
| Update | `busy` | Another operation is in progress. Wait for it to finish. |
| Update | `channel_auth_failed` | Update source authentication failed. Check the channel settings and keep the token private. |
| Update | `channel_unconfigured` | Update source is unset. Check the channel and that this package belongs to the release. |
| Update | `consent_required` | Review the changes in the panel and confirm the operation explicitly. |
| Update | `core_start_failed` | The package was installed. Check whether NFQWS2 started. |
| Update | `core_stop_failed` | The service could not be stopped during the update. Keep the operation log. |
| Update | `csrf_failed` | Select “Refresh sign-in”, then repeat the action you wanted. |
| Update | `dependency_change` | Check package dependencies. On OpenWrt, check that the feeds and modules match the running kernel. On Entware, check component versions with opkg. |
| Update | `dns_permissions_changed` | The router could not verify DNS file permissions. The update stopped before replacing the package. |
| Update | `dns_preparation_interrupted` | SmartDNS setup stopped before the service started. Open SmartDNS and select “Check DNS and finish recovery”. After a successful check, retry update preparation. |
| Update | `dns_restore_failed` | Could not restore the router’s DNS. Check its status in SmartDNS. |
| Update | `dns_restore_required` | Finish setting up SmartDNS or restore the router’s previous DNS before updating. |
| Update | `dns_resume_stop_failed` | A background DNS task could not be stopped for the update. Try again later. |
| Update | `download_failed` | Package download failed. Check connectivity, router time, access to the download site and temporary space. Retry preparation. |
| Update | `download_hash` | The downloaded file failed verification. Select “Prepare package” again. |
| Update | `download_redirect` | A download redirect was rejected. Check the update source and router clock. |
| Update | `download_size` | Download size failed verification. Check free space and fetch the file again from the same release. |
| Update | `experimental_runtime_active` | Wait for the device profile operation to finish, then prepare the update again. |
| Update | `https_unavailable` | HTTPS is unavailable. Check time, trusted certificates and HTTPS support. |
| Update | `install_failed` | The router could not install the package. Copy the error for support. |
| Update | `insufficient_space` | Not enough free space. The service has not been stopped. |
| Update | `intent_mismatch` | The service state differs from the requested state. Check its current status and saved startup setting. |
| Update | `interrupted` | The operation was interrupted. Check the installed version and service status before retrying. |
| Update | `invalid_channel` | Check the update channel and select an available source again. |
| Update | `invalid_manifest` | The package manifest is invalid. Fetch the signed manifest again from the same release. |
| Update | `invalid_package` | Package validation failed. Check the format and architecture against the release and download a fresh copy. |
| Update | `invalid_request` | The request parameters were rejected. Refresh the page and select the action again. |
| Update | `invalid_response` | The panel received an unexpected response. Check the operation status and installed version before retrying. |
| Update | `invalid_signature` | Signature verification failed. Stop installation and check the file, signature and release key together. |
| Update | `invalid_state` | The operation state could not be verified. Refresh status before retrying. |
| Update | `invalid_transition` | This action is invalid at the current stage. Refresh status and check the available actions. |
| Update | `launch_failed` | The background task did not start. Check memory, temporary storage and service availability. |
| Update | `missing_dependencies` | Install the missing Entware components required by this release. |
| Update | `missing_operation` | The operation record is missing. Verify the installed version and panel status before retrying. |
| Update | `opkg_busy` | The package manager is busy. Wait until it finishes and refresh status. Keep its lock in place. |
| Update | `output_limit` | Output exceeded the limit. Reduce the requested data or keep the code and stage of the operation. |
| Update | `package_reader_unavailable` | The package could not be read. Check the platform archive tools and package manager. |
| Update | `pending_packages` | Entware has another installation to finish. Finish it and check for updates again. |
| Update | `recovery_required` | Automatic recovery stopped. Check the router status before trying again. Copy the error details for support. |
| Update | `release_changed` | The release changed after the check. Check the version and prepare the package again. |
| Update | `request_conflict` | The ID belongs to another request. Check the original operation before starting a new one. |
| Update | `request_failed` | The panel is temporarily unavailable. Status checks will resume; installation is never repeated automatically. |
| Update | `rollback_failed` | Could not confirm recovery of the previous package. Copy the error details for support. |
| Update | `rollback_metadata_unavailable` | Rollback details are unavailable. Save the settings and locate a verified copy of the previous package. |
| Update | `rollback_target_unsupported` | No verified return path for this target. Check the version and platform against the recovery guide. |
| Update | `rollback_unavailable` | The backup could not be saved. Installation stopped before the package was replaced. |
| Update | `runtime_changed` | Runtime conditions changed after preparation. Check services and prepare the package again. |
| Update | `runtime_limit` | Execution exceeded its limit. Check the current step and outcome before retrying. |
| Update | `settings_changed` | Settings or files changed during preparation. Select “Prepare package” again. |
| Update | `signature_unavailable` | Signature verification is unavailable. Check the trusted key and verification tools before retrying. |
| Update | `stale_execution` | The result belongs to a previous run. Refresh the current operation status. |
| Update | `stale_request` | The request is stale. Reopen the operation and review its parameters. |
| Update | `stale_revision` | The channel has a different release. Check for updates again. |
| Update | `timed_out` | This update step exceeded its time limit. |
| Update | `unsupported_abi` | No matching package for this architecture and system libraries. Check the ABI against the platform table. |
| Update | `unsupported_package` | Incompatible package format. Check the package type and package manager version. |
| Update | `unsupported_runtime` | Check firmware, Entware architecture and required commands. |
| Update | `unsupported_version` | The version is outside the supported range. Check the installed version and upgrade path. |
| Update | `update_not_succeeded` | A successful update is unconfirmed. Verify the version and services and keep the operation ID. |
| Update | `update_rolled_back` | The previous NFQWS2 package was restored after the update failed. |
| Update | `version_mismatch` | The installed package version does not match the selected update. |
| Update | `web_health_failed` | The panel could not be verified after installation. |
| Update | `web_start_failed` | The web panel could not be started after installation. |
| Update | `web_stop_failed` | The panel could not be stopped for the update. Installation has not started. |
| ARK | `apply_failed` | Preparation failed. Original settings were restored and the backup is available. |
| ARK | `backup_active` | ARK settings changed after preparation. Compare the enabled items in the table with AiProtection. Keep any changes you made deliberately. The panel stopped the retry and retained the original backup. |
| ARK | `backup_failed` | The backup could not be saved. Check the Entware drive. Any existing backup is still available. |
| ARK | `backup_foreign` | This backup belongs to another router and cannot be restored here. |
| ARK | `backup_invalid` | The backup is damaged. Changes are blocked, and the backup file is still available. |
| ARK | `backup_missing` | No backup is available to restore. |
| ARK | `busy` | Another operation is running. Close and reopen this dialog. |
| ARK | `invalid_action` | Unknown operation. |
| ARK | `read_failed` | Cannot read settings. Close and reopen this dialog. |
| ARK | `recovery_required` | Preparation and recovery stopped. The backup is available. Select “Restore from backup”. |
| ARK | `request_failed` | No response. The operation may have completed; reopen the dialog to check. |
| ARK | `restore_conflict` | An affected setting was changed by the owner. Restore stopped to avoid overwriting it. |
| ARK | `restore_failed` | Restore did not finish. The backup is available. Check the drive and try again. |
| ARK | `runtime_unknown` | ARK state is unknown. Preparation is unavailable; verified backup restoration remains available. |
| ARK | `stale` | Settings changed after the dialog opened. Close and reopen it. |
| SmartDNS | `auth_required` | Sign in again, then repeat the action you need. Installation is never retried automatically. |
| SmartDNS | `baseline_unavailable` | Could not verify that the router can restore its previous DNS. Open “Router checks” and review the current DNS settings. |
| SmartDNS | `busy` | Another operation is in progress. Wait for it to finish and refresh the status. |
| SmartDNS | `candidate_unhealthy` | DNS operation is unconfirmed. Check both services and device boot time. Keep the last working settings snapshot. |
| SmartDNS | `category_route_overlap` | This domain overlaps another DNS rule. Use a more specific domain or turn off subdomains for this entry. |
| SmartDNS | `conflict` | DNS state changed after the check. Compare current settings to the last saved state. |
| SmartDNS | `consent_required` | Review the changes in the panel and confirm the operation explicitly. |
| SmartDNS | `csrf_failed` | Select “Refresh sign-in”, then repeat the action you wanted. |
| SmartDNS | `dns_context_unknown` | The active DNS setup is unknown. Check the original service before switching. |
| SmartDNS | `dns_permissions_changed` | The router could not verify DNS file permissions. The update stopped before replacing the package. |
| SmartDNS | `dns_restart_failed` | The router did not confirm the DNS change. Refresh status before trying again. |
| SmartDNS | `dns_restore_failed` | The router did not confirm that its previous DNS was restored. |
| SmartDNS | `dns_unconfirmed` | The router’s usual DNS did not answer the check. The SmartDNS version was preserved. |
| SmartDNS | `dns_validation_failed` | Could not check or connect SmartDNS. Your settings were saved. Check the router state; see diagnostics for details. |
| SmartDNS | `download_hash` | The downloaded file failed verification. Select “Prepare package” again. |
| SmartDNS | `download_size` | Download size failed verification. Check free space and fetch the file again from the same release. |
| SmartDNS | `engine_changed` | The SmartDNS version has already changed. Refresh the status. |
| SmartDNS | `engine_previous_restored` | The router restored the original SmartDNS version and verified that it works. |
| SmartDNS | `engine_requires_stopped` | Restore the router’s usual DNS and wait for SmartDNS checks to finish before changing the version. |
| SmartDNS | `engine_restore_required` | SmartDNS recovery has not been confirmed. Refresh the status to see the result. |
| SmartDNS | `engine_rollback_unavailable` | The verified previous SmartDNS version is unavailable. |
| SmartDNS | `existing_dns_rules` | The current DNS settings need attention before a new profile can be connected. Your draft is saved. |
| SmartDNS | `guard_unavailable` | DNS recovery monitoring is unavailable. Check startup services and state storage. |
| SmartDNS | `hook_conflict` | The current DNS settings need attention before a new profile can be connected. Your draft is saved. |
| SmartDNS | `hook_permissions` | The DNS script has unsafe write permissions. If available, select “Fix permissions and retry the check”. |
| SmartDNS | `https_unavailable` | HTTPS is unavailable. Check time, trusted certificates and HTTPS support. |
| SmartDNS | `insufficient_memory` | Not enough memory to run the check. Retry later or use a smaller profile. Router DNS was not switched. |
| SmartDNS | `insufficient_space` | Not enough free space. The service has not been stopped. |
| SmartDNS | `invalid_clock` | Check the router clock and time synchronization before retrying. |
| SmartDNS | `invalid_config` | The configuration was rejected. Review the draft settings and run the preview again. |
| SmartDNS | `invalid_configuration` | Could not check or connect SmartDNS. Your settings were saved. Check the router state; see diagnostics for details. |
| SmartDNS | `invalid_link_group` | The link group is invalid. Reload the list and check the group members. |
| SmartDNS | `invalid_package` | Package validation failed. Check the format and architecture against the release and download a fresh copy. |
| SmartDNS | `invalid_profile` | Check this field and required profile settings. |
| SmartDNS | `invalid_request` | The request parameters were rejected. Refresh the page and select the action again. |
| SmartDNS | `invalid_response` | The panel received an unexpected response. Check the operation status and installed version before retrying. |
| SmartDNS | `invalid_state` | The current DNS settings need attention before a new profile can be connected. Your draft is saved. |
| SmartDNS | `launch_failed` | The background task did not start. Check memory, temporary storage and service availability. |
| SmartDNS | `native_fallback_unavailable` | Could not verify that the router can restore its previous DNS. Open “Router checks” and review the current DNS settings. |
| SmartDNS | `no_address` | No address was returned. Check the name and DNS reply with the active profile. |
| SmartDNS | `not_checked` | No check has run yet. Start the check and wait for its result. |
| SmartDNS | `not_installed` | The service is not installed. Check package availability for this model and install it from the panel. |
| SmartDNS | `old_unhealthy` | DNS operation is unconfirmed. Check both services and device boot time. Keep the last working settings snapshot. |
| SmartDNS | `output_limit` | Output exceeded the limit. Reduce the requested data or keep the code and stage of the operation. |
| SmartDNS | `port_busy` | The port is busy. Identify which service uses it and choose a free port. |
| SmartDNS | `previous_dns_unconfirmed` | Previous DNS response is unconfirmed. Check its availability before restoring. |
| SmartDNS | `primary_dns_unverified` | Could not verify that the router can restore its previous DNS. Open “Router checks” and review the current DNS settings. |
| SmartDNS | `recovery_required` | SmartDNS recovery has not been confirmed. Refresh the status to see the result. |
| SmartDNS | `recovery_unavailable` | The current DNS settings need attention before a new profile can be connected. Your draft is saved. |
| SmartDNS | `request_conflict` | The ID belongs to another request. Check the original operation before starting a new one. |
| SmartDNS | `request_failed` | The panel could not read the current status. Check your connection to the router and select “Refresh status”. |
| SmartDNS | `restore_required` | Restore previous DNS before replacing a connected profile. Your draft is kept. |
| SmartDNS | `routing_lost` | The DNS route was lost. Check the connection and saved routing rules. |
| SmartDNS | `routing_unknown` | Could not verify DNS routes. Check current rules and the selected connection. |
| SmartDNS | `runtime_stop_failed` | The router did not confirm that its previous DNS was restored. |
| SmartDNS | `stale_baseline` | Settings changed since the last check, or the preview expired. Check the profile again. |
| SmartDNS | `stale_boot` | DNS operation is unconfirmed. Check both services and device boot time. Keep the last working settings snapshot. |
| SmartDNS | `stale_draft` | Settings changed since the last check, or the preview expired. Check the profile again. |
| SmartDNS | `stale_preview` | Settings changed since the last check, or the preview expired. Check the profile again. |
| SmartDNS | `stale_state` | Settings changed since the last check, or the preview expired. Check the profile again. |
| SmartDNS | `stop_unavailable` | Could not confirm shutdown. Check the current process, wait for the stop result and keep the job ID. |
| SmartDNS | `storage_unavailable` | State storage is unavailable. Verify that storage is mounted and writable. |
| SmartDNS | `target_dns_unconfirmed` | The target DNS is unconfirmed. Check it before switching clients. |
| SmartDNS | `timed_out` | The router did not confirm the change in time. Check whether the panel shows the previous DNS was restored. |
| SmartDNS | `unsupported_abi` | No matching package for this architecture and system libraries. Check the ABI against the platform table. |
| SmartDNS | `unsupported_binary` | The executable is incompatible. Check the target architecture and package source. |
| SmartDNS | `unsupported_link_strategy` | This link method is unsupported. Check available choices in the panel. |
| SmartDNS | `unsupported_runtime` | Check firmware, Entware architecture and required commands. |
| SmartDNS | `unverified` | DNS operation is unconfirmed. Check both services and device boot time. Keep the last working settings snapshot. |
| SmartDNS | `validation_failed` | Could not check or connect SmartDNS. Your settings were saved. Check the router state; see diagnostics for details. |
| SmartDNS | `write_failed` | Write was not confirmed. Check space and directory permissions, then reload the saved data. |
| MTProto | `already_installed` | The proxy is already installed. Choose “Update” to keep its current port and secret. |
| MTProto | `busy` | The router is busy. Check the status after the other operation finishes. |
| MTProto | `forbidden` | Sign in as an administrator to manage the proxy on this router. |
| MTProto | `interrupted` | The operation was interrupted. Check the proxy status. |
| MTProto | `invalid_request` | The request parameters were rejected. Refresh the page and select the action again. |
| MTProto | `invalid_state` | The operation state could not be verified. Refresh status before retrying. |
| MTProto | `launch_failed` | The background task did not start. Check memory, temporary storage and service availability. |
| MTProto | `link_unavailable` | The proxy settings changed. The old connection link is unavailable. |
| MTProto | `not_managed` | The panel found no installation it can update. You can update an existing proxy via SSH. |
| MTProto | `proxy_action` | Cannot determine the action. Generate the command again for the selected platform. |
| MTProto | `proxy_credentials` | Stored service credentials failed validation. Check the format locally. Keep the secret private. |
| MTProto | `proxy_docker` | Check Docker CLI and the daemon on the host. |
| MTProto | `proxy_no_reply` | No Telegram reply. Check the clock, connectivity and previous service state. |
| MTProto | `proxy_owner` | Could not confirm the previous managed instance. Verify the service or container name and owner. Keep its files. |
| MTProto | `proxy_port` | Check the existing service port and the allowed range for the selected mode. |
| MTProto | `proxy_previous` | The previous settings are ambiguous or unsupported. Review the original settings before making changes. |
| MTProto | `proxy_root` | This command requires administrative access on the selected device. Check your console privileges. |
| MTProto | `proxy_runtime` | Check which setup matches your platform. Entware requires mounted storage. Linux service mode needs systemd. |
| MTProto | `proxy_stopped` | The container stopped. Check container status and its local log. Remove secrets from any report. |
| MTProto | `proxy_stopping` | The process is still running. Refresh its status and check the shutdown log. |
| MTProto | `proxy_tools` | Check that the tool named in the message is installed on the system running the command. |
| MTProto | `recovery_required` | Recover the proxy before continuing. |
| MTProto | `request_conflict` | The ID belongs to another request. Check the original operation before starting a new one. |
| MTProto | `rollback_unavailable` | The previous version is unavailable. Check the current proxy status. |
| MTProto | `service_unavailable` | The proxy service is unavailable. Check its status on the router. |
| MTProto | `source_changed` | The proxy settings changed. Check its current status. |
| MTProto | `telegram_unreachable` | Telegram did not reply through the new proxy. Installation failed. |
| MTProto | `unauthorized` | Sign in as an administrator to manage the proxy on this router. |
| MTProto | `unsupported_runtime` | Direct installation is unavailable (unsupported_runtime). Check the panel package version, opkg, BusyBox and PHP CGI in Entware. Keenetic and Netcraze require aarch64-3.10 or mipsel-3.4. |
| MTProto | `update_unsupported` | You can update this proxy installation manually via SSH. |
| IP health | `action_unknown` | The action result could not be confirmed. Status has been requested again; the action was not repeated. |
| IP health | `busy` | The service is busy. Check pending jobs and wait until it is free. |
| IP health | `clock_unavailable` | The router clock could not be read. Check time synchronization. |
| IP health | `controller_stale` | Background status is stale. Refresh status and verify the service is running. |
| IP health | `core_stopped` | The core service is stopped. Check its status before repeating diagnostics. |
| IP health | `forbidden` | Refresh the session, then repeat the action you need. Actions are never retried automatically. |
| IP health | `insufficient_space` | Not enough free space. The service has not been stopped. |
| IP health | `invalid_request` | The request parameters were rejected. Refresh the page and select the action again. |
| IP health | `invalid_response` | The panel received incomplete data. Select “Refresh status”. |
| IP health | `invalid_state` | The operation state could not be verified. Refresh status before retrying. |
| IP health | `missing_dependencies` | Install the missing Entware components required by this release. |
| IP health | `not_found` | The result is missing. Refresh the checks and select an available entry. |
| IP health | `output_limit` | Output exceeded the limit. Reduce the requested data or keep the code and stage of the operation. |
| IP health | `queue_in_use` | The queue is in use. Identify the owner and wait for the current check to finish. |
| IP health | `request_failed` | Could not load IP status. Check the connection and refresh. |
| IP health | `socket_preparing` | The check is still being prepared. Wait for the current job. |
| IP health | `socket_setup_failed` | Cannot open the service connection. Check the component and permissions. |
| IP health | `socket_unavailable` | The service connection is unavailable. Check background process status. |
| IP health | `sockets_artifact_invalid` | Component verification failed. Check the files and hashes. |
| IP health | `sockets_baseline_changed` | Component state changed during preparation. Check its version again. |
| IP health | `sockets_install_failed` | Component installation failed. Check installation storage and free space. |
| IP health | `sockets_launch_failed` | The helper process did not start. Check executable permissions. |
| IP health | `sockets_path_conflict` | Another file occupies this path. Identify its owner before replacing it. |
| IP health | `sockets_php_unsupported` | A required PHP feature is missing. Check PHP version and extensions. |
| IP health | `sockets_probe_failed` | The socket component check failed. Verify the version and service log. |
| IP health | `sockets_recovery_required` | Recovery is incomplete. Check the service and previous component backup before retrying. |
| IP health | `sockets_storage_full` | Storage is full. Check free space in the installation directory. |
| IP health | `sockets_unprepared` | Prepare the socket component first and wait for completion. |
| IP health | `stale_revision` | The list changed. Current status has been reloaded; review it before repeating the action. |
| IP health | `storage_unavailable` | State storage is unavailable. Verify that storage is mounted and writable. |
| IP health | `timed_out` | This update step exceeded its time limit. |
| IP health | `timeout` | The router did not reply in time. Refresh status to try again. |
| IP health | `unauthorized` | Sign in to the panel again to load IP status. |
| IP health | `unavailable` | The component is unavailable. Check installation and service status. |
| IP health | `unsupported_abi` | No matching package for this architecture and system libraries. Check the ABI against the platform table. |
| IP health | `unsupported_runtime` | Check firmware, Entware architecture and required commands. |
| IP health | `unsupported_version` | The version is outside the supported range. Check the installed version and upgrade path. |
| Sharing | `additional_directives_omitted` | Additional directives were omitted. Check the export contents before sharing. |
| Sharing | `busy` | Another operation is in progress. Wait for it to finish. |
| Sharing | `file_too_large` | The file exceeds 256 KiB. |
| Sharing | `forbidden` | The session changed. Reload the page and try again. |
| Sharing | `identity_unavailable` | The installation code is unavailable. You can send without linking to previous reports. |
| Sharing | `incomplete_reason_required` | Attach missing files or explain the incomplete contribution. |
| Sharing | `insufficient_space` | Not enough storage. Delete unneeded results and try again. |
| Sharing | `invalid_dns_resource` | Check selected DNS and site fields. |
| Sharing | `invalid_dpi` | Measurement validation failed. Rebuild the report using the available data. |
| Sharing | `invalid_proof` | The preview expired. Prepare it again; recollect diagnostics if necessary. |
| Sharing | `invalid_request` | The request parameters were rejected. Refresh the page and select the action again. |
| Sharing | `invalid_resource` | Check selected files and copy sizes. |
| Sharing | `invalid_share` | The shared object is invalid. Prepare a new preview and check the selected sections. |
| Sharing | `invalid_strategy` | Check the purpose, provider and selected blocks. A field may exceed its size limit. |
| Sharing | `output_limit` | Selected materials exceed the size limit. Select fewer items. |
| Sharing | `private_dns_url` | Remove passwords or tokens from the shared DoH URL. |
| Sharing | `resource_unavailable` | The resource is unavailable. Check that the selected file exists before creating a new copy. |
| Sharing | `source_changed` | The source changed. Refresh the list and select it again. |
| Sharing | `source_unavailable` | Source unavailable. Select an available source and review the preview. |
| Sharing | `strategy_scope_incomplete` | Another block contains a global Lua initializer. Select all blocks or export the full configuration to preserve its order and dependencies. |
| Sharing | `strategy_unavailable` | The saved config could not be read. |
| Sharing | `unauthorized` | Sign in to the panel again. |
| Sharing | `unavailable` | The action could not be completed. Try again; if it persists, save any available diagnostics. |
| Sharing | `unresolved_group` | A required group is missing. Check group names in the source and panel. |
| Sharing | `unsafe_strategy` | The strategy copy contains credentials or unsupported syntax. Remove these from the sending copy or refresh it from config. |
| Sharing | `unsupported_config` | This config copy could not be parsed safely. Try sharing individual blocks. |
| Sharing | `unsupported_report` | This original format cannot be safely converted for sending. You can still view and download it locally. |
| Installer | `install_accountcheck` | The router or package state could not be determined. Check model, architecture and package manager status. Keep the failed step. |
| Installer | `install_backup` | Could not create a verified backup. Check free space and backup directory permissions. |
| Installer | `install_busy` | Installer is busy or could not acquire its lock. Check background tasks and wait for any active operation to finish. |
| Installer | `install_cancel` | Installation was cancelled. To proceed, launch the installer again and read the prompt. |
| Installer | `install_config` | The installer could not verify the original configuration. Save your settings and review the last change. |
| Installer | `install_confirm` | Panel replacement was not confirmed. Run the saved installer from an interactive terminal. |
| Installer | `install_conflict` | A conflicting package was detected. Review installed components, save settings and select a compatible set. |
| Installer | `install_dependencies` | Dependencies are unavailable. Check the firmware version and package repositories. |
| Installer | `install_download` | The installer could not download a file. Check the clock, network connection and access to the source. |
| Installer | `install_entware` | Entware or the storage is unavailable. Check the drive, write access to /opt and opkg availability. |
| Installer | `install_file` | A file could not be read, copied or sized safely. Check storage access, bundle completeness and permissions. |
| Installer | `install_hash` | File verification failed. Get a fresh set from one release and verify its signature. |
| Installer | `install_index` | Could not update the package index. Check repository access and the system version before retrying. |
| Installer | `install_lock` | Update directory or lock validation failed. Check file type, owner and permissions. |
| Installer | `install_memory` | Insufficient RAM. Close unused tasks and check available memory again. |
| Installer | `install_newer` | A newer version is installed. Check the package versions. Use a verified rollback path to return. |
| Installer | `install_offline_files` | Check offline bundle contents and permissions. Extract the original archive into a private directory again. |
| Installer | `install_opkg` | The opkg installation was not confirmed. Check package status and the first failure in its log. Avoid forcing installation. |
| Installer | `install_panel_auth` | Could not verify or save the panel login. Check ownership, permissions and free space. Close other password dialogs. |
| Installer | `install_panel_input` | Passwords differ or do not meet the length requirement. Enter the same password twice, 12 to 72 bytes without control characters. |
| Installer | `install_panel_setup` | Panel sign-in setup stopped. Look up the preceding code. If none appeared, check PHP and the SSH terminal. |
| Installer | `install_panel_tty` | Use an interactive SSH terminal. Run sh install.sh --panel-password without a pipe. Run stty echo if characters remain hidden. |
| Installer | `install_pending` | A previous package operation is incomplete. Check installed package status and the recovery log. |
| Installer | `install_php` | Check PHP availability and ensure that its extensions match the installed runtime version. |
| Installer | `install_platform` | Platform compatibility was not confirmed. Check model, operating system, architecture and package format. |
| Installer | `install_previous` | The previous installation or migration path could not be confirmed. Verify the starting version, package set and upgrade path. |
| Installer | `install_release` | No unambiguous release package match. Verify the release inventory and architecture before installation. |
| Installer | `install_restore` | Settings restoration is unconfirmed. Keep the backups and log. Verify settings and package versions before retrying. |
| Installer | `install_result` | Completion was not confirmed. Verify package versions and services. Keep the failed stage and avoid starting a second installer concurrently. |
| Installer | `install_root` | Installation requires root privileges. Check your SSH account. |
| Installer | `install_signature` | Cannot verify the signature, trusted key or repository verification settings. Check the source and keys. Keep signature checks enabled. |
| Installer | `install_space` | At least 128 MB of free space in Entware is required for installation and data preservation. Check the /opt filesystem. |
| Installer | `install_stage` | Preparation failed. Check temporary storage, permissions and files from the same release. |
| Installer | `install_start` | The service did not start after installation. Check package state and startup log. |
| Installer | `install_state` | Service or package state changed during preparation. Check running status and version before retrying. |
| Installer | `install_stop` | Could not confirm service shutdown. Check whether the process is still running. |
| Installer | `install_temp` | Cannot create the temporary directory. Check available space and write permissions. |
| Installer | `install_tools` | A required tool is unavailable. Use the package manager to check its presence and operation. |
| Installer | `install_unknown` | The installer stopped. Check the last message and the installed version. Confirm the outcome before retrying. |
| Installer | `install_usage` | Invalid arguments. Compare the command and bundle path with the instructions for your platform. |
| Installer | `install_verify` | File verification did not finish. Check that the file and checksum tool are available. |
| Profiles | `incompatible_lua` | Compare the library set and order. Back up your local files first. |
| Profiles | `invalid_dns_resource` | Check the selected DNS source, or deselect SmartDNS to export without it. |
| Profiles | `port_not_intercepted` | Check the relevant strategy's TCP or UDP port list. |
| Profiles | `source_changed` | The data changed. Open the preview again. |
| Profiles | `unsupported_runtime` | Check firmware, Entware architecture and required commands. |
| Sign in | `auth_unconfigured` | Cannot read sign-in settings. On Keenetic and Netcraze check Entware administrator access. On ASUS and OpenWrt check password configuration. |
| Sign in | `password_disable_confirmation_required` | Empty fields do not disable the password. Choose the separate action and confirm it explicitly. |
| Sign in | `platform_profile_unavailable` | The Entware installation profile is unavailable. Check storage and verify the installed panel and service package pair. |
| Import | `addon_scope_incompatible` | The add-on does not match the current plan. Compare source profile and selected add-on versions before retrying. |
| Import | `busy` | Settings are locked for writing. Check other panel tabs and prepare the import again in a few seconds. |
| Import | `catalog_changed` | The catalog has changed. Refresh the list and select the preset again. |
| Import | `catalog_http` | Catalog unavailable or unverified. Check version, clock, certificates and source access. Retain the current copy until the new one is verified. |
| Import | `catalog_invalid` | Preset verification failed. Refresh the list and select it again. |
| Import | `catalog_limit` | The preset exceeds the size limit. Choose another one. |
| Import | `catalog_runtime` | Catalog unavailable or unverified. Check version, clock, certificates and source access. Retain the current copy until the new one is verified. |
| Import | `catalog_signature` | Catalog signature verification failed. Try again later. |
| Import | `catalog_timeout` | The server did not respond in time. Retry the download. |
| Import | `catalog_tls` | Catalog unavailable or unverified. Check version, clock, certificates and source access. Retain the current copy until the new one is verified. |
| Import | `catalog_unavailable` | The catalog is unavailable. Try again later or choose a JSON file from your computer. |
| Import | `catalog_version` | Update the package to use this preset. |
| Import | `duplicate_import_category` | The selection includes duplicates of one category. Keep one export each for the strategy, files, or DNS. |
| Import | `empty_dns_selection` | Nothing is selected for transfer. Return to the list and select the needed entries. |
| Import | `empty_selection` | Nothing is selected for transfer. Return to the list and select the needed entries. |
| Import | `file_conflict` | File names overlap. Compare incoming and existing versions in the preview before saving. |
| Import | `file_too_large` | One file is too large. Choose a smaller file and try importing again. |
| Import | `forbidden` | Session or preview expired. Refresh the page and prepare the import again. |
| Import | `hash_mismatch` | A file failed integrity or format checks. Verify the original and checksum before upload. |
| Import | `import_dns_apply` | SmartDNS is applying settings. Wait for it to finish, then prepare the import again. |
| Import | `import_dns_check` | SmartDNS is checking settings. Wait for the result, then prepare the import again. |
| Import | `import_dns_confirm` | SmartDNS needs confirmation. Open SmartDNS and confirm the changes or wait for automatic rollback. Then prepare the import again. |
| Import | `import_dns_conflict` | SmartDNS detected conflicting settings. Open SmartDNS and resolve the conflict before importing. |
| Import | `import_dns_lock` | SmartDNS is busy. Prepare the import again in a few seconds. |
| Import | `import_dns_rollback` | SmartDNS is restoring the previous settings. Wait for it to finish, then prepare the import again. |
| Import | `import_limit` | Choose up to five JSON files, at most 4 MiB in total. |
| Import | `import_not_ready` | Return to preview and check what is missing before saving. |
| Import | `import_update` | A package update is blocking the import. Check its status in Updates. |
| Import | `incomplete_analysis` | Some data could not be analyzed. Review omitted items and the source bundle before applying. |
| Import | `insufficient_space` | Not enough space for the backup and selected files. Free space and prepare the import again. |
| Import | `invalid_addon_source` | The selected add-on changed or failed verification. Refresh add-ons, select it again and preview again. |
| Import | `invalid_blob` | A file failed integrity or format checks. Verify the original and checksum before upload. |
| Import | `invalid_config_key` | The setting name or file path is invalid. Check that part of the source settings and create a fresh export. |
| Import | `invalid_dns_profile` | Content validation failed. Open the preview and compare the data format with the current version. |
| Import | `invalid_dns_resource` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `invalid_file_name` | The setting name or file path is invalid. Check that part of the source settings and create a fresh export. |
| Import | `invalid_import` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `invalid_import_config` | Content validation failed. Open the preview and compare the data format with the current version. |
| Import | `invalid_import_ports` | Check the port numbers and ranges in the import file. |
| Import | `invalid_import_selection` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `invalid_proof` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `invalid_resource` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `invalid_response` | The panel received an incomplete reply. Retry the check. |
| Import | `invalid_share` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `invalid_state` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `invalid_strategy` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `invalid_torrent_sites_source` | This option requires a general profile from the list. Load the profile again: it has changed or the catalog is unavailable. |
| Import | `keenetic_limit` | The strategy text exceeds 64 KiB. Paste only the required strategy arguments. |
| Import | `lua_trust` | Trust validation failed. Stop and verify the source and integrity of the file. |
| Import | `missing_file` | A required component is missing. Reopen the original bundle and check dependencies in the preview. |
| Import | `missing_shared` | A required component is missing. Reopen the original bundle and check dependencies in the preview. |
| Import | `no_importable_data` | These JSON files contain only diagnostics or DPI. Choose strategies, files or DNS to import. |
| Import | `output_limit` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `package_resource_unavailable` | A required component is missing. Reopen the original bundle and check dependencies in the preview. |
| Import | `private_dns_url` | Remove the password or token from the DNS server address in your import file. |
| Import | `profile_import_incomplete` | Some data could not be analyzed. Review omitted items and the source bundle before applying. |
| Import | `request_conflict` | This request was already used for different data. Prepare the import again. |
| Import | `resource_unavailable` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `restore_required` | Other edits were found after an interruption. Automatic writes stopped to preserve them. The import journal needs checking. |
| Import | `shared_impact` | This selection affects shared data. Review dependencies and other affected entries. |
| Import | `source_changed` | Config, file or DNS draft changed. Prepare the import again. |
| Import | `stale_draft` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `stale_preview` | Router data changed after the preview. Prepare the import again. |
| Import | `stale_state` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `storage_unavailable` | Storage is unavailable. Check the drive and Entware, then retry the check. |
| Import | `strategy_unavailable` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `supplement_plan_incompatible` | The add-on does not match the current plan. Compare source profile and selected add-on versions before retrying. |
| Import | `torrent_sites_incompatible` | The add-on does not match the current plan. Compare source profile and selected add-on versions before retrying. |
| Import | `unauthorized` | Sign in to the panel first. |
| Import | `unavailable` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `unresolved_blob` | A required component is missing. Reopen the original bundle and check dependencies in the preview. |
| Import | `unresolved_file` | A required component is missing. Reopen the original bundle and check dependencies in the preview. |
| Import | `unresolved_identity` | A required component is missing. Reopen the original bundle and check dependencies in the preview. |
| Import | `unresolved_import_variable` | A required component is missing. Reopen the original bundle and check dependencies in the preview. |
| Import | `unsafe_import` | Trust validation failed. Stop and verify the source and integrity of the file. |
| Import | `unsafe_strategy` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `unsupported_config` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `unsupported_import_argument` | An argument contains whitespace inside a single value. Adapt it manually before importing. |
| Import | `unsupported_import_config` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Import | `unsupported_import_version` | This JSON format is unsupported. Choose a file exported from the panel with a strategy, files, or DNS settings. |
| Import | `unsupported_keenetic_strategy` | Could not convert this format. Paste an NFQWS2 text strategy without shell commands. |
| Import | `unsupported_report` | Unable to read or prepare the data. Check the chosen JSON and retry. |
| Report | `busy` | Another collection is in progress. Try again later. |
| Report | `forbidden` | Session or request-origin validation failed. Reload the panel. |
| Report | `invalid` | The server returned an invalid diagnostic file. Download cancelled. |
| Report | `save_failed` | Could not save the file. Choose another location or try again. |
| Report | `timeout` | Collection did not finish within the time limit. Try again. |
| Report | `unauthorized` | Your session expired. Sign in again. |
| Report | `unavailable` | Could not collect the report. Check the panel connection and try again. |
| Package rollback | `auth_required` | Sign in again, then repeat the action you need. Installation is never retried automatically. |
| Package rollback | `busy` | The service is busy. Check pending jobs and wait until it is free. |
| Package rollback | `consent_required` | Review the changes in the panel and confirm the operation explicitly. |
| Package rollback | `csrf_failed` | Select “Refresh sign-in”, then repeat the action you wanted. |
| Package rollback | `insufficient_space` | Not enough free space. The service has not been stopped. |
| Package rollback | `interrupted` | The operation was interrupted. Check the installed version and service status before retrying. |
| Package rollback | `invalid_request` | The request parameters were rejected. Refresh the page and select the action again. |
| Package rollback | `invalid_response` | The panel received an unexpected response. Check the operation status and installed version before retrying. |
| Package rollback | `invalid_state` | The operation state could not be verified. Refresh status before retrying. |
| Package rollback | `launch_failed` | The background task did not start. Check memory, temporary storage and service availability. |
| Package rollback | `recovery_required` | Check the router status before updating again. |
| Package rollback | `request_conflict` | The ID belongs to another request. Check the original operation before starting a new one. |
| Package rollback | `request_failed` | Could not confirm the result of the request. |
| Package rollback | `rollback_failed` | Could not confirm recovery of the previous package. Copy the error details for support. |
| Package rollback | `rollback_unavailable` | No suitable rollback set. Check the version and saved packages. |
| Package rollback | `settings_changed` | Settings or files changed during preparation. Select “Prepare package” again. |
| Package rollback | `signature_unavailable` | Signature verification is unavailable. Check the trusted key and verification tools before retrying. |
| Package rollback | `stale_request` | The request is stale. Reopen the operation and review its parameters. |
| Package rollback | `stale_revision` | The previous build changed. Check the available version. |
| Platform and services | `checkpoint_unavailable` | Installation state or checkpoint is unconfirmed. Check both package versions and the previous operation log. |
| Platform and services | `invalid_arguments` | The invocation parameters could not be verified. Use the standard action and retain the stage if the issue recurs. |
| Platform and services | `invalid_core_compatibility` | Core compatibility is unconfirmed. Verify core and panel versions, platform and package architecture. |
| Platform and services | `invalid_core_environment` | Core compatibility is unconfirmed. Verify core and panel versions, platform and package architecture. |
| Platform and services | `invalid_inherited_descriptor` | The invocation parameters could not be verified. Use the standard action and retain the stage if the issue recurs. |
| Platform and services | `invalid_ipv4_address` | Check the address or hostname format. Use a separate port field when available. |
| Platform and services | `invalid_output_limit` | The invocation parameters could not be verified. Use the standard action and retain the stage if the issue recurs. |
| Platform and services | `invalid_picker_assets` | Input bundle verification failed. Check catalog version, file inventory and preview results. |
| Platform and services | `invalid_platform_path` | Path, ownership or permission validation failed. Compare file locations with the package for this platform. |
| Platform and services | `invalid_platform_profile` | The platform profile failed validation. Check the installed panel package and the profile file permissions. |
| Platform and services | `invalid_service_action` | The manager rejected the command. Refresh service status and choose an action supported on this platform. |
| Platform and services | `manager_unsettled` | Installation state or checkpoint is unconfirmed. Check both package versions and the previous operation log. |
| Platform and services | `package_preflight_failed` | Package preflight failed. Check APK or IPK format, system release and availability of dependencies. |
| Platform and services | `service_state_unverified` | Service state is unexpected or unconfirmed. Refresh status and check the process and startup mode. |
| Platform and services | `unmapped_platform_path` | Path, ownership or permission validation failed. Compare file locations with the package for this platform. |
| Platform and services | `unsafe_core_path` | Path, ownership or permission validation failed. Compare file locations with the package for this platform. |
| Platform and services | `unsafe_panel_file` | Path, ownership or permission validation failed. Compare file locations with the package for this platform. |
| Platform and services | `unsafe_platform_profile` | The platform profile failed validation. Check the installed panel package and the profile file permissions. |
| Platform and services | `unsupported_manager_command` | The manager rejected the command. Refresh service status and choose an action supported on this platform. |
| Platform and services | `unsupported_scheduler` | The system scheduler does not support this schedule. Check startup mode and scheduler availability. |
| Background jobs | `actuator_stop_failed` | Could not confirm shutdown. Check the current process, wait for the stop result and keep the job ID. |
| Background jobs | `admission_busy` | The job could not be admitted. Check active jobs and previous run status before retrying. |
| Background jobs | `admission_closed` | The job could not be admitted. Check active jobs and previous run status before retrying. |
| Background jobs | `admission_exists` | The job could not be admitted. Check active jobs and previous run status before retrying. |
| Background jobs | `admission_mismatch` | The job could not be admitted. Check active jobs and previous run status before retrying. |
| Background jobs | `all_mode_not_supported` | The selected all-items mode is unsupported for these settings. Check the limits of this panel version. |
| Background jobs | `concurrency_budget_unavailable` | The job exceeded a limit or available resources are unknown. Check job limits and free memory. |
| Background jobs | `custom_dns_answer_too_large` | The list or address validation reply was rejected. Check input format and limits. Keep private addresses out of reports. |
| Background jobs | `custom_dns_failed` | The list or address validation reply was rejected. Check input format and limits. Keep private addresses out of reports. |
| Background jobs | `custom_non_public_address` | The list or address validation reply was rejected. Check input format and limits. Keep private addresses out of reports. |
| Background jobs | `detector_failed` | The check did not finish. Open job status and keep the last completed stage and ID. |
| Background jobs | `detector_stop_failed` | Could not confirm shutdown. Check the current process, wait for the stop result and keep the job ID. |
| Background jobs | `dns_context_changed` | Conditions changed after preparation. Refresh the preview and compare the parameters again. |
| Background jobs | `empty` | No entries remained after input validation. Check the fields and warnings. |
| Background jobs | `guard_lost` | The check lost its lock. Check the current job and actual service status before retrying. |
| Background jobs | `incomparable_result` | Comparable results are missing. Check which measurements actually ran and their status. |
| Background jobs | `incompatible_config` | Incompatible configuration. Review the last verified configuration and compare service versions. |
| Background jobs | `input_too_long` | Input exceeds the size limit. Review field limits and retry with fewer entries. |
| Background jobs | `invalid_admission` | The job could not be admitted. Check active jobs and previous run status before retrying. |
| Background jobs | `invalid_config_path` | The setting name or file path is invalid. Check that part of the source settings and create a fresh export. |
| Background jobs | `invalid_custom_targets` | The list or address validation reply was rejected. Check input format and limits. Keep private addresses out of reports. |
| Background jobs | `invalid_domain` | Check the address or hostname format. Use a separate port field when available. |
| Background jobs | `invalid_synthesis_recipe` | Input bundle verification failed. Check catalog version, file inventory and preview results. |
| Background jobs | `orchestrator_active` | Another mode is active. Check its state and save current assignments before making changes. |
| Background jobs | `picker_resource_limit` | The job exceeded a limit or available resources are unknown. Check job limits and free memory. |
| Background jobs | `plan_changed` | Conditions changed after preparation. Refresh the preview and compare the parameters again. |
| Background jobs | `resource_inventory_incomplete` | Some data could not be analyzed. Review omitted items and the source bundle before applying. |
| Background jobs | `service_check_failed` | Service state is unexpected or unconfirmed. Refresh status and check the process and startup mode. |
| Background jobs | `service_failed` | Service state is unexpected or unconfirmed. Refresh status and check the process and startup mode. |
| Background jobs | `service_start_failed` | Service startup is unconfirmed. Check process status and the first startup error. |
| Background jobs | `service_state_unknown` | Service state is unexpected or unconfirmed. Refresh status and check the process and startup mode. |
| Background jobs | `service_stop_failed` | Could not confirm shutdown. Check the current process, wait for the stop result and keep the job ID. |
| Background jobs | `service_stopped` | Service state is unexpected or unconfirmed. Refresh status and check the process and startup mode. |
| Background jobs | `split_mode_active` | Another mode is active. Check its state and save current assignments before making changes. |
| Background jobs | `supplement_dependencies_incomplete` | Some data could not be analyzed. Review omitted items and the source bundle before applying. |
| Background jobs | `supplement_incompatible` | The add-on does not match the current plan. Compare source profile and selected add-on versions before retrying. |
| Background jobs | `supplement_portable_incompatible` | The add-on does not match the current plan. Compare source profile and selected add-on versions before retrying. |
| Background jobs | `synthesis_payload_unavailable` | Input bundle verification failed. Check catalog version, file inventory and preview results. |
| Background jobs | `synthesis_rule_limit` | The job exceeded a limit or available resources are unknown. Check job limits and free memory. |
| Background jobs | `synthesis_unverified` | Input bundle verification failed. Check catalog version, file inventory and preview results. |
| Background jobs | `too_many_hosts` | Input exceeds the size limit. Review field limits and retry with fewer entries. |
| Background jobs | `too_many_lines` | Input exceeds the size limit. Review field limits and retry with fewer entries. |
| Background jobs | `unresolved_profile_resource` | A required component is missing. Reopen the original bundle and check dependencies in the preview. |
| Background jobs | `vpn_policy_conflict` | Backup connection state is unconfirmed. Review its status, saved route and previous recovery result. |
| Background jobs | `vpn_recovery_required` | Backup connection state is unconfirmed. Review its status, saved route and previous recovery result. |
| Background jobs | `vpn_unavailable` | Backup connection state is unconfirmed. Review its status, saved route and previous recovery result. |
| Background jobs | `youtube_not_tested` | Comparable results are missing. Check which measurements actually ran and their status. |
| Network checks | `cancelled` | The check was cancelled. Start another check to obtain a new result. |
| Network checks | `deadline` | The check reached its time limit. Verify the device clock and keep the last completed stage. |
| Network checks | `header_limit` | Input exceeds the size limit. Review field limits and retry with fewer entries. |
| Network checks | `helper_unavailable` | The check session is unavailable. Refresh the page and check the job list. |
| Network checks | `incomplete_body` | Response incomplete or connection closed. Keep stage and time. This alone does not establish a cause. |
| Network checks | `invalid_catalog` | Catalog unavailable or unverified. Check version, clock, certificates and source access. Retain the current copy until the new one is verified. |
| Network checks | `invalid_certificate` | Format or certificate validation failed. Check panel version, file set and system time. |
| Network checks | `invalid_chunk` | Response incomplete or connection closed. Keep stage and time. This alone does not establish a cause. |
| Network checks | `invalid_http` | Response incomplete or connection closed. Keep stage and time. This alone does not establish a cause. |
| Network checks | `missing_job` | The check session is unavailable. Refresh the page and check the job list. |
| Network checks | `missing_terminal` | The check session is unavailable. Refresh the page and check the job list. |
| Network checks | `probe_failed` | The check did not finish. Open job status and keep the last completed stage and ID. |
| Network checks | `quic_close` | Response incomplete or connection closed. Keep stage and time. This alone does not establish a cause. |
| Network checks | `remove_failed` | Deletion is unconfirmed. Refresh the list and verify the report directory permissions. |
| Network checks | `reports_not_removed` | Deletion is unconfirmed. Refresh the list and verify the report directory permissions. |
| Network checks | `result_unavailable` | Result missing or belongs to a different check. Verify the ID and refresh completed jobs. |
| Network checks | `root_required` | Required permissions are unconfirmed. Check the startup method and service account. |
| Network checks | `terminal_failed` | The check did not finish. Open job status and keep the last completed stage and ID. |
| Network checks | `unclassified` | The reply could not be classified. Keep the stage and the check ID when available. |
| Network checks | `unsupported_privileges` | Required permissions are unconfirmed. Check the startup method and service account. |
| Network checks | `untrusted_download` | Trust validation failed. Stop and verify the source and integrity of the file. |
| Network checks | `workflow_changed` | Result missing or belongs to a different check. Verify the ID and refresh completed jobs. |
| Support | `alias_kind` | This selection affects shared data. Review dependencies and other affected entries. |
| Support | `channel_setup_unavailable` | The support channel is unset or unavailable. Check connection status and access expiry. |
| Support | `delivery_unknown` | Delivery is unconfirmed. Check channel history before retrying to avoid duplicate messages. |
| Support | `invalid_bundle` | Content validation failed. Open the preview and compare the data format with the current version. |
| Support | `invalid_invitation` | Invitation or key validation failed. Verify expiry, owner and local file permissions. Keep access details private. |
| Support | `invalid_key` | Invitation or key validation failed. Verify expiry, owner and local file permissions. Keep access details private. |
| Support | `invalid_schema` | Format or certificate validation failed. Check panel version, file set and system time. |
| Support | `key_conflict` | Invitation or key validation failed. Verify expiry, owner and local file permissions. Keep access details private. |
| Support | `network` | Review the report network fields and regenerate it with the selected sections. |
| Support | `not_configured` | The support channel is unset or unavailable. Check connection status and access expiry. |
| Support | `truncated` | The report was shortened. Select fewer sections when rebuilding it and check the resulting size. |
| Support | `unsafe_key_file` | Invitation or key validation failed. Verify expiry, owner and local file permissions. Keep access details private. |
<!-- /error-catalog -->

<a id="from-156"></a>

## Upgrading from Build 156

Save your settings and wait for any active jobs to finish. Start with the [panel update](PACKAGE-UPDATES.en.md#panel-update). If the older panel asks for Common mode, follow [the per-device migration instructions](PACKAGE-UPDATES.en.md#device-mode). For `download_failed`, [check package access](DIAGNOSTICS.en.md#report-158). [Update manually](PACKAGE-UPDATES.en.md#manual-install).
