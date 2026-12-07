# Происхождение компонентов

Полные уведомления: [THIRD-PARTY-NOTICES.txt](THIRD-PARTY-NOTICES.txt).
[Состояние выпуска](DOWNLOADS.md).

## Лицензии компонентов

MIT в [LICENSE](LICENSE) относится к нашему коду адаптации. Сторонние компоненты
сохраняют свои лицензии и уведомления об авторских правах.

NFQWS2 Keenetic, WebUI Keenetic, zapret2 и DPI Detector сохраняют уведомления MIT.
BusyBox и модуль старого ядра используют GPLv2, библиотеки netfilter — GPLv2/LGPLv2.1.
lighttpd использует BSD-3-Clause. LuaJIT, musl, Rust и зависимости интерфейса
сохраняют собственные уведомления. SmartDNS использует GPLv3; версии для разных платформ описаны ниже.
Полный перечень авторства и условий сохранён в [THIRD-PARTY-NOTICES.txt](THIRD-PARTY-NOTICES.txt).

## Происхождение и изменения

Это самостоятельная community-адаптация для ASUS/Entware и OpenWrt, не официальный
пакет ASUS, Entware или авторов исходных проектов.

Для новой установки SmartDNS на ASUS и поддерживаемых Keenetic/Netcraze используется официальный [Release48.5](https://github.com/pymumu/smartdns/releases/tag/Release48.5). Действующая установка Release48.4 сохраняется при обновлении панели. Необязательные загружаемые бинарники закреплены в `source/project/support/smartdns-catalog.json`; штатные установочные/init-скрипты поставщика не выполняются. SmartDNS сохраняет GPLv3 и уведомления автора.

В **нативных пакетах OpenWrt** используются системные PHP, uhttpd и firewall4.
Комплектный SmartDNS взят из официальных пакетов OpenWrt: 1.2023.43 для 24.10
и 46.1 или 48.5 для 25.12, в зависимости от архитектуры. Компонент включается отдельно
в панели. Точные входы и SHA256 указаны в [smartdns-assets.json](https://github.com/madworldpay/nfqws2-asus-community/blob/main/source/project/openwrt/smartdns-assets.json).
Соответствующие исходники и снимки рецептов включены в архив выпуска:
[источники](https://github.com/madworldpay/nfqws2-asus-community/blob/main/source/metadata/openwrt-smartdns-sources.json),
[рецепты OpenWrt](https://github.com/madworldpay/nfqws2-asus-community/blob/main/source/recipes/openwrt-smartdns/README.md).
Нативные пакеты не включают модуль старого ядра ASUS или частный runtime Entware.

- `core/`: https://github.com/nfqws/nfqws2-keenetic — импорт коммита
  `afd9f6a8a1be6b7ca28afc722a1be81946c41c6b`, пакет v1.3.3; MIT, исходное авторство сохранено.
- `webui/`: https://github.com/nfqws/nfqws-keenetic-web — импорт коммита
  `c225df3`; MIT, исходное авторство сохранено. Интерфейс адаптирован для ASUS.
- Build 114 содержит zapret2 **1.0.8**, коммит
  `93fbe9af8110107f44b70dba1ee956a0902f65b6`, с двумя закреплёнными fastpath-патчами.
  Бинарники и соответствующие Lua связаны контрольными суммами в `source/project/core/engine-release.json`;
  проверенные входы движка из Build 110 сохранены без изменения. [Происхождение компонентов Build 114](source/metadata/build114-source.json).
- Финальные пакеты Keenetic/Netcraze используют скрипты и ресурсы **nfqws2-keenetic v1.5.2**, коммит
  `648e65a77e1cb593312048ae07fd5e8c43889838`, и указанный выше движок сообщества.
  Переходная панель сохраняет точное прежнее ядро `1.3.3+community108-1`.
  [Исходники поставщика](https://github.com/nfqws/nfqws2-keenetic/tree/648e65a77e1cb593312048ae07fd5e8c43889838). Уведомления MIT сохранены.
- Из Entware armv7sf-k3.2/aarch64-k3.10 взяты lighttpd 1.4.85-1 и mod_cgi той же версии
  (BSD-3-Clause). Устанавливаются по частным путям, без стандартного S80lighttpd.
  Исходники: https://github.com/lighttpd/lighttpd1.4/tree/lighttpd-1.4.85
  Рецепт Entware: https://github.com/Entware/entware-packages/tree/ba369d808393304d947df07b4c8d193b19de1513/net/lighttpd
  mod_rewrite и mod_setenv встроены в этот бинарник.
- Для Entware `armv7sf-k2.6` в ARMv7-пакет добавлены частные BusyBox
  1.36.1-1b и lighttpd/mod_cgi 1.4.71-1. Исходники:
  https://busybox.net/downloads/busybox-1.36.1.tar.bz2 и
  https://download.lighttpd.net/lighttpd/releases-1.4.x/lighttpd-1.4.71.tar.xz
  Исторический рецепт BusyBox, config и patches:
  https://github.com/Entware/Entware/tree/cb2ce7f6f062ed4342a686aa68d895d16ba91f64/package/utils/busybox
  https://github.com/Entware/Entware/blob/cb2ce7f6f062ed4342a686aa68d895d16ba91f64/configs/armv7-2.6.config
  Рецепт lighttpd:
  https://github.com/Entware/entware-packages/tree/473cdf322ba2ad0a50079ce85e110fcb3770943e/net/lighttpd
  Исходники BusyBox, конфигурации, патчи и рецепты Entware включены
  в архив исходников выпуска.
- Точные URL и SHA256 бинарных входов зафиксированы в `asus/assets.json`.
  Сборка отказывается использовать файл с несовпадающей контрольной суммой.
- BusyBox 1.38.0-5 из Entware (GPL-2.0) используется как частная оболочка
  и набор утилит только этой службы. Глобальные symlink Entware не меняются.
  Это устраняет зависимость от урезанной оболочки ASUS и ошибку первой установки
  стандартного BusyBox, чей preinst уже требует `/opt/bin/busybox`.
  Исходники BusyBox: https://busybox.net/downloads/busybox-1.38.0.tar.bz2
  Сборка Entware: https://github.com/Entware/Entware/tree/e5da3bb34ba6df7426aeccc82ba68555a913fe36/package/utils/busybox
- Уведомления о лицензиях frontend-зависимостей добавляются в объединённый пакет
  из установленных по `yarn.lock` модулей.

Изменения ASUS: отдельная служба, правила NFQUEUE, выбор WAN и клиентов,
проверка модели и возможностей ядра, восстановление через cru, отдельный
веб-сервер, аутентификация ASUS, отключение обновлений Keenetic и сборка IPK.
Из ASUS-версии удалена проверка доменов UI/API. IPv6 доступен отдельной
опцией, по умолчанию выключен; аргументы сохраняют upstream binding IPv4/IPv6.
Встроенные Lua входят в пакет; собственные адаптеры ASUS поставляются отдельно.
Способ поставки ARMv7-бинарника уточнён выше.
Личные имена и контакты владельца этого проекта в метаданные не добавляются.

Для точного RT-AC87U / Merlin 384.13_10 ARMv7-пакет содержит дополнительный
`nfnetlink_queue.ko` из Linux 2.6.36 GPLv2. Исходник `nfnetlink_queue.c` не
изменён: [Merlin commit 26e1f3f17a2f29ba7cb9013c67142f8a8c8adfd7](https://github.com/RMerl/asuswrt-merlin.ng/tree/26e1f3f17a2f29ba7cb9013c67142f8a8c8adfd7/release/src-rt-6.x.4708/linux/linux-2.6.36).
В проекте сохранены исходник, COPYING, конфигурация, Module.symvers, флаги
и рецепт воспроизведения в `asus/legacy/rt-ac87u-384.13_10/`.
Загрузчик сверяет модель, выпуск прошивки, архитектуру и штатные файлы;
проверки vermagic/MODVERSIONS не ослаблены. В AArch64-пакете этого модуля нет.

ASUS browser favicon: https://www.asus.com/favicon.ico (PNG supplied by ASUS; ASUS trademark belongs to ASUSTeK, no endorsement implied).

DPI Detector: https://github.com/Runnin4ik/dpi-detector, MIT. Необязательные бинарники закреплены на v5.0.0-alpha.21 / a09d03b58d452c71bd63a9b3d410713dd22049f6. Оригинальное уведомление — support/dpi-detector-MIT.txt; каталог URL, SHA256 и размеров — support/dpi-catalog.json. Для `armv7-2.6` ARM-пакет содержит совместимую ARMv5TE soft-float сборку тех же неизменённых исходников; алгоритмы не менялись. Файл поставляется неисполняемыми данными и активируется после согласия с проверкой SHA256, ELF и версии. Для `armv7-3.2` и AArch64 сохранены официальные скачиваемые файлы; postinst DPI не запускает. Рецепт и инструменты: `asus/dpi/legacy/README.md` и `build.py`.

Движок 1.0.8 и соответствующие Lua поставляются для всех поддерживаемых платформ. Два fastpath-патча зафиксированы в манифесте движка; эксперимент partial-SNI не включён. Сохранённые конфигурации по-прежнему должны пройти проверку движком.

## Библиотеки и дополнительные уведомления

Рецепт движка включает LuaJIT/OpenResty, musl, zlib и netfilter-библиотеки:
libmnl1.0.5 (LGPLv2.1), libnfnetlink1.0.2 и libnetfilter_queue1.0.5 (GPLv2).
Для совместимого DPI дополнены уведомления173 исходных Rust-зависимостей,
стандартной библиотеки Rust1.98.1 и musl из Zig0.13.0.
433 файла уведомлений frontend сохранены в IPK без изменения.

Полные LICENSE и THIRD-PARTY-NOTICES включены в IPK. Исторические движки поставщика 1.3.3 для всех семи семейств используют статическую zlib 1.4; её закреплённый исходный архив и проверка происхождения описаны в `source/recipes/nfqws2/README.md` и `source/metadata/engine-provenance.json`. Старый архив zlib 1.3.2 сохранён только для исторических исходных тестовых данных. Сохранены уведомления musl 1.2.5 и GCC 15.2.0 с Runtime Library Exception.

Архив исходников выпуска содержит код ASUS, исходники компонентов, конфигурации,
патчи и рецепты. Для модуля 87U повторена точная сборка; полная пересборка всех
внешних библиотек не заявляется. [Скачать исходники](DOWNLOADS.md).

## Снимки исходников Build 111

Для современных ARM Entware используются BusyBox **1.38.0-5**, lighttpd/mod_cgi **1.4.85-1** и PHP sockets **8.4.27-1**. Входы старой ветки armv7-2.6 сохранены отдельно. Точные исходные архивы, рецепты Entware, конфигурации и SHA-256 описаны в [source/recipes/entware-build111/README.md](source/recipes/entware-build111/README.md). Входы MTProto: [описание зависимостей](source/project/docs/MTPROTO-DEPENDENCIES.md).
