# Quick start

[Русский](QUICKSTART.md) · [Home](README.en.md) · [Build 163](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build163)

[First install](#install-command) · [First sign-in](#first-login) · [Update with device profiles](PACKAGE-UPDATES.en.md#device-mode) · [Manual downloads](DOWNLOADS.en.md)

<a id="install-command"></a>

## Install with one command

Paste this block into the router’s SSH shell. The same command selects the package for ASUS with Entware, Keenetic or Netcraze with Entware, and native OpenWrt.

Set up Entware first on ASUS, Keenetic and Netcraze. OpenWrt uses a native APK. If the panel already works, use the [panel update](PACKAGE-UPDATES.en.md#panel-update).

```sh
(
  umask 077
  nfqws_dir=/tmp/nfqws2-install.$$
  mkdir "$nfqws_dir" || exit 1
  trap 'rm -rf "$nfqws_dir"' 0
  nfqws_url=https://raw.githubusercontent.com/madworldpay/nfqws2-asus-community/main/install.sh
  if [ -x /opt/bin/opkg ]; then
    PATH=/opt/bin:$PATH
    if ! command -v curl >/dev/null && ! command -v uclient-fetch >/dev/null; then
      /opt/bin/opkg update && /opt/bin/opkg install curl ca-bundle || exit 1
    fi
  fi
  { curl -fL --proto '=https' --proto-redir '=https' --connect-timeout 10 --max-time 60 "$nfqws_url" -o "$nfqws_dir/install.sh" ||
    uclient-fetch -T 20 -O "$nfqws_dir/install.sh" "$nfqws_url"; } &&
  sh "$nfqws_dir/install.sh"
)
```

The installer selects a compatible build automatically. For a manual installation, check your firmware and architecture in the [download table](DOWNLOADS.en.md).

<a id="first-login"></a>

### First panel sign-in

Open the address printed by the installer from a device on your home network. After updating, check for **Build 163** in the panel. If the panel goes offline or stays at 57%, [wait and check the result](PACKAGE-UPDATES.en.md#panel-reconnect).

On ASUS, use the router administrator account. On OpenWrt, use the OpenWrt root account. An existing panel password still works.

On Keenetic and Netcraze sign in with the **Entware** administrator account (usually `root`). Verify it using Entware SSH. Change it with `passwd` there. The panel has no separate password button on this platform. Check that the Entware drive is mounted and its SSH service is available if you cannot sign in.

**Separate panel password over SSH on ASUS and OpenWrt.** After installation, save this version’s universal installer on the router as `install.sh`. In an interactive root SSH session, open its directory and run the following command.

```sh
sh install.sh --panel-password
```

Use the login name shown. Enter the same password twice. The terminal hides your input. Use 12 to 72 bytes. Some characters take more than one byte. The panel switches to its own password and existing sessions require sign-in again. Your router password stays the same. Skip this step during routine upgrades. On Keenetic and Netcraze this command explains how to use the Entware administrator account.

## ASUSWRT-Merlin / Entware

For a router running ASUSWRT-Merlin.

### 1. Install

**If Entware is already working in `/opt`, continue with the installation command.**
On a fresh ASUSWRT-Merlin installation, prepare Entware first:

1. Connect a USB drive with a Linux filesystem — normally ext4; ext2/ext3 also work. Save any files you need before formatting the drive.
2. Enable SSH for the local network under **Administration → System**, then connect to the router using your ASUS administrator account.
3. Run `amtm` over SSH, choose `ep` and wait for Entware installation to finish.
4. Press `e`, then Enter, to leave `amtm` and return to the same SSH shell. Check Entware with `/opt/bin/opkg print-architecture`.

[Run the common installation command](#install-command) in that SSH shell. On ASUS, first installation leaves processing off. Updates preserve the previous service state.

**Manual installation:** instead of the command above, download the IPK and transfer it
using WinSCP/SCP or copy it into a USB network share through Samba.
[Step-by-step transfer and installation, including Windows File Explorer](MANUAL-INSTALL.en.md).

### 2. Configure

**ASUS panel login:** use your router administrator username and password.
If the panel cannot read the ASUS system credentials, it automatically enables the
fallback login: **username `root`, password `asus`**.
A separate panel password set earlier is preserved during updates; use that password.
Use **Change password** to set your own panel password.

1. Open `http://ROUTER_IP:90`.
2. Open **ARK check**. If the module is loaded, follow the preparation steps, including the backup, and reboot the router manually. If it is disabled or absent, continue to the next step.

   If you prepared ARK before, check which features are on now. When a previously disabled feature returns, select **Prepare again** and review the list before confirming. **Restore backup** may turn several ASUS features back on at once, including intrusion detection. If the panel reports a conflict, review your settings in AiProtection. [How to prepare again](CANDIDATE.en.md#ark).

3. Keep automatic WAN selection or choose an interface. Select the devices. Choose a strategy from the catalog or open your JSON file. Save the settings.
4. For site → DNS rules, install the separate utility: **SmartDNS → Install → choose DNS servers and sites → Check profile → Connect → confirm**.
5. Start or restart NFQWS2. Test the required services from a selected client.

**Getting started** shows completed and unfinished setup steps. **?** explains fields.
Select **Export to file** to save the strategy. On the other router select **Import strategies → From file**, open the JSON and click **Apply**. [How to include SmartDNS](IMPORT.en.md).

### 3. If you need to roll back

Save diagnostics first. In SmartDNS, click **Restore previous DNS**;
to stop traffic processing, run:

```sh
/opt/etc/init.d/S51nfqws2 stop
```

## Keenetic and Netcraze

Use an external ext4 USB drive for Entware. If Entware is already working, keep the current drive. For a first installation, enable OPKG and its **Kernel modules for Netfilter** component, select the drive and wait for Entware to finish installing.

Connect to the Entware SSH shell as `root` and [run the shared command](#install-command). The installer checks the firmware and Entware architecture and prints the panel address. Open `http://<router-address>:90/nfqws-community/` on your LAN.

Build 163 supports `aarch64-3.10` and `mipsel-3.4`. For offline updates, download [one archive for your architecture](DOWNLOADS.en.md#keenetic).

On a fresh installation the command verifies the stock IPKs and stages them in a temporary directory to preserve ownership of existing Entware directories. If the stock engine and web interface already meet the version requirements, only the community panel is installed.

## OpenWrt

OpenWrt does not need Entware. The Build 163 APK is for OpenWrt 25.12 with `DISTRIB_ARCH=aarch64_cortex-a53`.

Connect over SSH as `root` and [run the common installation command](#install-command).

The installer selects a native package for your OpenWrt version and architecture,
verifies the signature and SHA256, then prints the panel address.

For manual file selection, use the [OpenWrt procedure](OPENWRT.en.md#choose-a-package-manually).

1. Open `http://ROUTER_IP:90`. The default login uses the OpenWrt `root` account; you can change the panel password separately.
2. Keep automatic WAN selection. Choose the devices and a strategy, save and start NFQWS2.
3. If the profile includes DNS, open SmartDNS: **Install → Check profile → Connect → confirm the result**.
4. Test the required services from a selected device. If the panel warns about traffic acceleration, follow its flow offloading guidance.

Reserve selected device addresses in **LuCI → Network → DHCP and DNS → Static leases**.
To stop, use the panel button or `/etc/init.d/nfqws2-native stop`;
to restore DNS, use **Restore previous DNS** in SmartDNS.

[Device compatibility and OpenWrt specifics](OPENWRT.en.md).

[Project documentation](README.en.md#documentation).
