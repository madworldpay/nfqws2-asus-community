# Загрузки · Build 164

[English](DOWNLOADS.en.md) · [Главная](README.md) · [Выпуск 164](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build164)

[Установка и обновление одной командой](README.md#install-command) · [Обновить через панель](PACKAGE-UPDATES.md#panel-update) · [Ручная установка](PACKAGE-UPDATES.md#manual-install) · [SCP / WinSCP](PACKAGE-UPDATES.md#scp)

Выберите один из пяти файлов по прошивке и архитектуре роутера.

Для первой установки Keenetic и Netcraze используйте [команду из краткой инструкции](QUICKSTART.md). Архивы в таблице обновляют Build 163 до 164 и содержат комплект для отката. [Как выбрать архив](PACKAGE-UPDATES.md#keenetic-163-to-164).

<a id="keenetic"></a>

| Платформа и архитектура | Скачать один файл |
| --- | --- |
| ASUS · AArch64 · Entware `aarch64-3.10` | [Скачать IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_aarch64-3.10.ipk) |
| ASUS · ARMv7 · Entware `armv7-2.6` / `armv7-3.2` | [Скачать IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_armv7.ipk) |
| OpenWrt 25.12 · `aarch64_cortex-a53` | [Скачать APK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-native_1.3.2-r164_aarch64_cortex-a53.apk) |
| Keenetic / Netcraze · `aarch64-3.10` | [Скачать архив](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-keenetic-netcraze-build164-offline_aarch64-3.10.tar.gz) |
| Keenetic / Netcraze · `mipsel-3.4` | [Скачать архив](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-keenetic-netcraze-build164-offline_mipsel-3.4.tar.gz) |

В Entware проверьте `/opt/bin/opkg print-architecture`. В OpenWrt сверьте выпуск и `DISTRIB_ARCH` в `/etc/openwrt_release`. Перед ручной установкой сверьте SHA-256 по файлу `SHA256SUMS` того же выпуска.

Для Keenetic Extra KN-1711 выберите `mipsel-3.4`. Оставьте подключённым действующий USB-накопитель Entware с ext4. [Что изменилось](CANDIDATE.md).

<a id="verify-download"></a>

## Как проверить файл на компьютере

Скачайте [SHA256SUMS](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/SHA256SUMS) и выбранный пакет в одну папку. Выполните в этой папке одну из команд ниже. Вместо `FILE` подставьте имя скачанного файла целиком. Сверьте все 64 символа с соответствующей строкой списка. Если хеш отличается, скачайте файл заново до установки.

| Система | Команда |
| --- | --- |
| Windows PowerShell | `Get-FileHash -Algorithm SHA256 -LiteralPath ".\FILE"` |
| Linux | `sha256sum "./FILE"` |
| macOS | `shasum -a 256 "./FILE"` |
