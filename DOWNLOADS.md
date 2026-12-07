# Загрузки

**[Последний выпуск](https://github.com/madworldpay/nfqws2-asus-community/releases/latest)**

[Установить одной командой](QUICKSTART.md#install-command). Для ручного выбора файла используйте таблицу ниже.

| Где устанавливаете | Какой пакет выбрать |
| --- | --- |
| ASUSWRT / Merlin с готовой Entware | `nfqws2-asus_…_armv7.ipk` или `nfqws2-asus_…_aarch64-3.10.ipk` по архитектуре Entware |
| Keenetic или Netcraze с Entware | [Выбрать пакеты](#keenetic) по архитектуре установленной Entware |
| OpenWrt 24.10 | `nfqws2-native_ВЕРСИЯ_АРХИТЕКТУРА.ipk` по точному `DISTRIB_ARCH` |
| OpenWrt 25.12 | `nfqws2-native_ВЕРСИЯ_АРХИТЕКТУРА.apk` по точному `DISTRIB_ARCH`; подпись проверяется нативным установщиком OpenWrt |

Расширение нативного файла определяет серию OpenWrt, имя содержит архитектуру;
сверяйте их с `cat /etc/openwrt_release`. Модель ASUS сама по себе не определяет пакет:
на одной модели могут использоваться разные прошивки.

<a id="keenetic"></a>

## Keenetic и Netcraze

Панель использует службу `nfqws2-keenetic`. Нужны Entware и штатная веб-панель `nfqws-keenetic-web` версии `3.0.24` или новее.

Для офлайн-обновления с опубликованной панели `1.5.2+b112-5` скачайте один архив [`nfqws2-keenetic-netcraze-build114-offline.tar.gz`](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build114/nfqws2-keenetic-netcraze-build114-offline.tar.gz). Установщик сам выберет архитектуру Entware из упакованных IPK. [Ручная установка](PACKAGE-UPDATES.md#manual-install)

Для установки или перехода со старой ревизии запустите [универсальный установщик](README.md#install-command) по SSH. Он проверит пакеты и установит подходящую пару. Узнать архитектуру можно командой `opkg print-architecture`. Если рядом есть вариант с суффиксом `_kn`, используйте основную архитектуру без этого суффикса.

Выбирайте панель (префикс `nfqws2-keenetic-community_`) и службу (префикс `nfqws2-keenetic_`) из одной подписанной пары. Доступны архитектуры Entware `aarch64-3.10`, `mips-3.4` и `mipsel-3.4`. [Файлы последнего выпуска](https://github.com/madworldpay/nfqws2-asus-community/releases/latest#assets).

Для Extra KN-1711 производитель указывает MIPSEL. [Инструкция Keenetic для KN-1711 на английском](https://support.keenetic.com/carrier/kn-1711/en/20980-installing-the-entware-repository-on-a-usb-drive.html).

После установки откройте `http://<адрес-роутера>:90/nfqws-community/`.

## ASUS и OpenWrt

Для **ASUS/Entware** выберите IPK по архитектуре Entware:

| Архитектура Entware | Окончание имени файла |
|---|---|
| `armv7-2.6` / `armv7-3.2` | `_armv7.ipk` |
| `aarch64-3.10` | `_aarch64-3.10.ipk` |

Пакеты содержат NFQWS2 и панель на русском и английском языках. На ASUS SmartDNS устанавливается отдельно из панели. В пакетах OpenWrt SmartDNS уже есть, его можно включить в панели.

Сверяйте контрольные суммы с файлом `SHA256SUMS` из того же выпуска, что и пакет. [Файлы выпуска](https://github.com/madworldpay/nfqws2-asus-community/releases/latest#assets).
Архив исходников с окончанием `_source.tar.gz` находится рядом с IPK в каждом
выпуске. Для установленной версии выбирайте исходники из того же выпуска.
[Исходники в репозитории](source/).

[Документация проекта](README.md#project-guides).
