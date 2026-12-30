# Происхождение компонентов

[English](UPSTREAM.en.md) · [Главная](README.md) · [Выпуск 160](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build160)

В Build 160 для диагностики выбран [DPI Detector alpha.22](https://github.com/Runnin4ik/dpi-detector/releases/tag/v5.0.0-alpha.22). [Как читать результаты DNS](DPI-DETECTOR.md#dns-results).

<a id="entware-web"></a>
## Веб-пакет Keenetic и Netcraze

В Build 160 для новой установки Keenetic и Netcraze выбран [штатный веб-пакет 3.1.5](https://github.com/nfqws/nfqws-keenetic-web/releases/tag/v3.1.5). Перед установкой проверяется SHA-256 архива. Изменённую владельцем стартовую страницу установщик сохраняет и останавливает замену.

[Проверенные модели](COMPATIBILITY.md) · [Состав исходников 160](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/source/metadata/build160-source.json) · [Авторы и лицензии](THIRD-PARTY-NOTICES.txt)

В Build 160 пара Keenetic/Netcraze использует Community core `1.6.2+community158-1` на основе [nfqws2-keenetic v1.6.2](https://github.com/nfqws/nfqws2-keenetic/releases/tag/v1.6.2), коммит `65bf522639ab2bf7e295cdbac47b59177ba92805`. Версия панели — `1.6.2+b160-6`. Движок остаётся на проверенном zapret2 1.0.9 и Lua поставщика 1.5.4. Архив исходников — `source/sources/provider162-source.tar.gz`. Ниже сохранены сведения о предыдущих версиях.

Подбор и оркестратор используют штатный интерфейс выполнения цепочек Zapret 2. При разработке также изучалась идея автоматического подбора из [Zapret GUI 22.0.0.9](https://github.com/zapret-discordyoutube/zapretgui/releases/tag/22.0.0.9).


Версии компонентов и их происхождение зафиксированы ниже.
Полные уведомления: [THIRD-PARTY-NOTICES.txt](THIRD-PARTY-NOTICES.txt).
[Состояние выпуска](DOWNLOADS.md).

Это самостоятельная экспериментальная адаптация для ASUS, не официальный
пакет ASUS, Entware или авторов исходных проектов.

Для новой установки SmartDNS на ASUS и поддерживаемых Keenetic/Netcraze используется официальный
[Release48.5](https://github.com/smartdns/smartdns/releases/tag/Release48.5).
Действующий SmartDNS [Release48.4](https://github.com/smartdns/smartdns/releases/tag/Release48.4)
сохраняется при обновлении панели. Размеры и SHA-256 пакетов ARM, AArch64 и MIPSel,
движка и библиотек закреплены в `source/project/support/smartdns-catalog.json`.
Панель загружает бинарные файлы после согласия пользователя. Штатные init/UI
и установочные скрипты пакета не выполняются. Лицензия движка — GPLv3.
[Исходный код 48.5](https://github.com/smartdns/smartdns/tree/Release48.5).
Пакеты SmartDNS для OpenWrt закреплены отдельно в `source/project/openwrt/smartdns-assets.json`.

Для кандидата OpenWrt 25.12 на Cortex-A53 заново сверили [SmartDNS 48.5-r1](https://downloads.openwrt.org/releases/25.12.6/packages/aarch64_cortex-a53/packages/smartdns-48.5-r1.apk) с подписанными индексами OpenWrt. Редакция и версия сохранились. В исполняемом файле изменились восемь байтов даты и времени сборки. Обе контрольные суммы обновлены в исходниках кандидата. В изолированной среде с эмуляцией ARM64 проверены запуск, ответы A и AAAA и повторный запуск. На физическом роутере ещё нужна проверка.

- `core/`: https://github.com/nfqws/nfqws2-keenetic — импорт коммита
  `afd9f6a8a1be6b7ca28afc722a1be81946c41c6b`, пакет v1.3.3; MIT, исходное авторство сохранено.
- `webui/`: https://github.com/nfqws/nfqws-keenetic-web — импорт коммита
  `c225df3`; MIT, исходное авторство сохранено. Интерфейс адаптирован для ASUS.
- Текущая служба Keenetic/Netcraze основана на версии 1.6.2, указанной выше. Закреплённые Lua взяты из [`nfqws2-keenetic 1.5.4`](https://github.com/nfqws/nfqws2-keenetic/releases/tag/v1.5.4) (`c879bccdbed30c9f482dda4d625c63bd8018961c`). Движок сообщества основан на zapret2 1.0.9. Точные IPK и контрольные суммы указаны в `source/project/keenetic/build.py`, движок и Lua — в `source/project/core/engine-release.json`.
  [Исходный код zapret2 1.0.9](https://github.com/bol-van/zapret2/tree/7ed891086e276c9b749825d4d4b4d4e23180a593).
  Community использует отдельную панель. Для современной пары штатная веб-панель
  Keenetic устанавливается отдельно. Чистая установка получает штатную версию 3.1.4, существующие установки поддерживаются с версии 3.0.24.
- Из Entware armv7sf-k3.2/aarch64-k3.10 взяты lighttpd 1.4.85-1 и mod_cgi той же версии
  (BSD-3-Clause). Устанавливаются по частным путям без стандартного S80lighttpd.
  [Исходники lighttpd](https://download.lighttpd.net/lighttpd/releases-1.4.x/lighttpd-1.4.85.tar.xz).
  [Рецепт Entware](https://github.com/Entware/entware-packages/tree/ba369d808393304d947df07b4c8d193b19de1513/net/lighttpd).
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
- BusyBox 1.38.0-5 из Entware armv7sf-k3.2/aarch64-k3.10 (GPL-2.0) используется как частная оболочка
  и набор утилит только этой службы. Глобальные symlink Entware не меняются.
  Это устраняет зависимость от урезанной оболочки ASUS и ошибку первой установки
  стандартного BusyBox, чей preinst уже требует `/opt/bin/busybox`.
  [Исходники BusyBox](https://www.busybox.net/downloads/busybox-1.38.0.tar.bz2).
  [Рецепт Entware](https://github.com/Entware/Entware/tree/e5da3bb34ba6df7426aeccc82ba68555a913fe36/package/utils/busybox).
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
изменён: [Merlin commit 26e1f3f17a2f29ba7cb9013c67142f8a8c8adfd7](https://github.com/Asuswrt-Merlin/asuswrt-merlin.ng/tree/26e1f3f17a2f29ba7cb9013c67142f8a8c8adfd7/release/src-rt-6.x.4708/linux/linux-2.6.36).
В проекте сохранены исходник, COPYING, конфигурация, Module.symvers, флаги
и рецепт воспроизведения в `asus/legacy/rt-ac87u-384.13_10/`.
Загрузчик сверяет модель, выпуск прошивки, архитектуру и штатные файлы;
проверки vermagic/MODVERSIONS не ослаблены. В AArch64-пакете этого модуля нет.

ASUS browser favicon: https://www.asus.com/favicon.ico (PNG supplied by ASUS; ASUS trademark belongs to ASUSTeK, no endorsement implied).

DPI Detector: https://github.com/Runnin4ik/dpi-detector, MIT. Необязательные бинарники закреплены на v5.0.0-alpha.22 / 92b83fd2e326bc4bc3c1e7532410dcc906073eff. Оригинальное уведомление — support/dpi-detector-MIT.txt; каталог URL, SHA256 и размеров — support/dpi-catalog.json. Для `armv7-2.6` ARM-пакет содержит совместимую ARMv5TE soft-float сборку тех же неизменённых исходников; алгоритмы не менялись. Файл поставляется неисполняемыми данными и активируется после согласия с проверкой SHA256, ELF и версии. Для `armv7-3.2` и AArch64 сохранены официальные скачиваемые файлы; postinst DPI не запускает. Рецепт и инструменты: `asus/dpi/legacy/README.md` и `build.py`.

Для ASUS и нативного OpenWrt движок и Lua взяты из
[zapret2 1.0.9](https://github.com/bol-van/zapret2/releases/tag/v1.0.9)
(`7ed891086e276c9b749825d4d4b4d4e23180a593`), с патчем поставщика
для совместимости с аппаратным ускорением. Точные хеши архива, движков,
Lua и патчей указаны в `core/engine-release.json`.
Повторное указание одного файла списков одного типа в одном профиле
считается ошибкой, как и в 1.0.7.
Публичные шаблоны пакетов сохраняют отдельно проверенное происхождение от 1.0.6.

## Библиотеки и дополнительные уведомления

Рецепт движка включает LuaJIT/OpenResty, musl, zlib и netfilter-библиотеки:
libmnl1.0.5 (LGPLv2.1), libnfnetlink1.0.2 и libnetfilter_queue1.0.5 (GPLv2).
Для совместимого DPI дополнены уведомления 173 исходных Rust-зависимостей,
стандартной библиотеки Rust 1.98.1 и musl из Zig 0.13.0.
433 файла уведомлений frontend сохранены в IPK без изменения.

Полные LICENSE и THIRD-PARTY-NOTICES включены в IPK. Историческое дополнение
содержит точные уведомления zlib1.3.2, musl1.2.5 и GCC15.2.0 с Runtime Library
Exception. Версии сверены по официальному журналу сборки и закреплённым инструментам.

В прежних движках nfqws2-keenetic v1.3.3 / zapret2 v1.0.7 используется zlib 1.4;
это подтверждено для всех семи семейств в [официальной сборке поставщика](https://github.com/nfqws/nfqws2-keenetic/actions/runs/41995173819).
Соответствующий исходник v1.4 (`99623ef7097352da7993ba614161fd6a311e046e`)
добавлен в `source/sources/zlib-1.4.tar.gz`; manifest и SHA256 — в
`source/metadata/source-inputs.json`. Точное уведомление zlib 1.4 добавлено
в THIRD-PARTY-NOTICES. Архив 1.3.2 и историческое дополнение сохранены
для происхождения предыдущего движка и тестовых fixtures.

Архив исходников выпуска содержит код ASUS, исходники компонентов, конфигурации,
патчи и рецепты. Для модуля 87U повторена точная сборка; полная пересборка всех
внешних библиотек не заявляется. [Скачать исходники](DOWNLOADS.md).

## Нативный OpenWrt

Нативный APK использует системные PHP, uhttpd и firewall4 OpenWrt.
Комплектный SmartDNS взят из официальных пакетов OpenWrt для поддерживаемого выпуска (GPL-3.0-or-later). Бинарники сохранены без
изменения; пользователь включает компонент отдельно в панели. Точные входы
и SHA256: `openwrt/smartdns-assets.json`. Соответствующие исходники, снимки
рецептов и инструкция сборки включены в `source/sources/` и
`source/recipes/openwrt-smartdns/` архива выпуска. Полные лицензии движков и
уведомления frontend-зависимостей также входят в нативный пакет.
