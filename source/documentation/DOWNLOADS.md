# Загрузки · Build 153

Выберите один из пяти файлов по прошивке и архитектуре роутера.
Для OpenWrt 24.10 выбирайте IPK, а для OpenWrt 25.12 — APK. Из [поддерживаемых вариантов OpenWrt](OPENWRT.md#какие-устройства-и-пакеты) в Build 153 входит только 25.12 для `aarch64_cortex-a53`. Для остальных вариантов OpenWrt и для Keenetic / Netcraze с `mips-3.4` (big-endian) используйте [Build 128](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build128).

[Установка и обновление одной командой](README.md#install-command) · [Ручная установка](PACKAGE-UPDATES.md#manual-install) · [SCP / WinSCP](PACKAGE-UPDATES.md#scp)

<a id="keenetic"></a>

| Платформа и архитектура | Скачать один файл |
| --- | --- |
| ASUS · AArch64 · Entware `aarch64-3.10` | [nfqws2-asus_1.3.2-asus6+b153_aarch64-3.10.ipk](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build153/nfqws2-asus_1.3.2-asus6%2Bb153_aarch64-3.10.ipk) |
| ASUS · ARMv7 · Entware `armv7-2.6` / `armv7-3.2` | [nfqws2-asus_1.3.2-asus6+b153_armv7.ipk](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build153/nfqws2-asus_1.3.2-asus6%2Bb153_armv7.ipk) |
| OpenWrt 25.12 · `aarch64_cortex-a53` | [nfqws2-native_1.3.2-r153_aarch64_cortex-a53.apk](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build153/nfqws2-native_1.3.2-r153_aarch64_cortex-a53.apk) |
| Keenetic / Netcraze · `aarch64-3.10` | [nfqws2-keenetic-netcraze-build153-offline_aarch64-3.10.tar.gz](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build153/nfqws2-keenetic-netcraze-build153-offline_aarch64-3.10.tar.gz) |
| Keenetic / Netcraze · `mipsel-3.4` | [nfqws2-keenetic-netcraze-build153-offline_mipsel-3.4.tar.gz](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build153/nfqws2-keenetic-netcraze-build153-offline_mipsel-3.4.tar.gz) |

В Entware проверьте `/opt/bin/opkg print-architecture`. В OpenWrt сверьте выпуск и `DISTRIB_ARCH` в `/etc/openwrt_release`. Перед ручной установкой сверьте SHA-256 по файлу `SHA256SUMS` того же выпуска.

Для Keenetic Extra KN-1711 подходит `mipsel-3.4`. Каждый архив рассчитан на переход с опубликованной Build 152 по SSH в Entware и включает файлы возврата. Используйте тот же внешний USB-накопитель с ext4. Собирать пару вручную не требуется. Для первой установки используйте общую команду.
