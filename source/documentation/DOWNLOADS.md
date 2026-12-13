# Загрузки

Сведения по Build 128 находятся в [инструкции установки](INSTALL.md) и [описании выпуска](release-notes.md). Прежние снимки экрана и ссылки ниже относятся к Build 114.


**[Последний выпуск](https://github.com/madworldpay/nfqws2-asus-community/releases/latest)**

[Установить одной командой](QUICKSTART.md#install-command). Для ручного выбора файла используйте таблицу ниже.

| Где устанавливаете | Какой пакет выбрать |
| --- | --- |
| ASUSWRT / Merlin с готовой Entware | `nfqws2-asus_…_armv7.ipk` или `nfqws2-asus_…_aarch64-3.10.ipk` по архитектуре Entware |
| Keenetic или Netcraze с Entware | [Выбрать один архив](#keenetic) по архитектуре Entware |
| OpenWrt 24.10 | `nfqws2-native_ВЕРСИЯ_АРХИТЕКТУРА.ipk` по точному `DISTRIB_ARCH` |
| OpenWrt 25.12 | `nfqws2-native_ВЕРСИЯ_АРХИТЕКТУРА.apk` по точному `DISTRIB_ARCH`; подпись проверяется нативным установщиком OpenWrt |

Расширение нативного файла определяет серию OpenWrt, имя содержит архитектуру;
сверяйте их с `cat /etc/openwrt_release`. Модель ASUS сама по себе не определяет пакет:
на одной модели могут использоваться разные прошивки.

<a id="keenetic"></a>

## Keenetic и Netcraze

Для установки и обновления через интернет запустите [универсальный установщик](README.md#install-command) по SSH в Entware. Он сам выберет файлы для роутера.

Для обновления с Build 114 до Build 128 без интернета скачайте один архив под свою архитектуру Entware. На роутере должна стоять опубликованная пара Build 114 с её штатным движком и работающими зависимостями Entware. Узнать её можно командой `opkg print-architecture`. Если есть строка с суффиксом `_kn`, используйте основную архитектуру.

| Архитектура Entware | Архив Build 128 |
| --- | --- |
| `aarch64-3.10` | [Скачать архив](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build128/nfqws2-keenetic-netcraze-build128-offline_aarch64-3.10.tar.gz) |
| `mips-3.4` | [Скачать архив](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build128/nfqws2-keenetic-netcraze-build128-offline_mips-3.4.tar.gz) |
| `mipsel-3.4` | [Скачать архив](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build128/nfqws2-keenetic-netcraze-build128-offline_mipsel-3.4.tar.gz) |

Для Keenetic Extra KN-1711 подходит MIPSEL. Перенесите архив на роутер и выполните [шаги ручного обновления](PACKAGE-UPDATES.md#manual-install). Панель после установки доступна по адресу `http://<адрес-роутера>:90/nfqws-community/`.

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
[Исходники в репозитории](../).

[Документация проекта](README.md#project-guides).
