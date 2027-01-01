<a id="nfqws2-asus-community"></a>

# NFQWS2 COMMUNITY

[English](README.en.md) · [Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat) · [Все инструкции](#project-guides) · [Поддержать проект](#project-support)

<img align="right" width="120" src="images/nfqws2-asus-community.png" alt="NFQWS2 COMMUNITY">

**Обход DPI на домашнем роутере.** В одной веб-панели можно подобрать стратегию для провайдера, задать разные настройки для телевизора и телефона, проверить DNS и передачу видео. NFQWS2 работает на роутере без VPN-туннеля.

[![Последний выпуск](https://img.shields.io/github/v/release/madworldpay/nfqws2-asus-community?label=release)](https://github.com/madworldpay/nfqws2-asus-community/releases/latest)
[![GitHub Stars](https://img.shields.io/github/stars/madworldpay/nfqws2-asus-community?style=flat&logo=github)](https://github.com/madworldpay/nfqws2-asus-community/stargazers)
[![License: MIT](https://img.shields.io/badge/license-MIT-orange)](LICENSE)

**[Установить по SSH](#install-command)** · [Обновить через панель](PACKAGE-UPDATES.md#panel-update) · [Скачать пакет](DOWNLOADS.md) · [Скриншоты](SCREENSHOTS.md#build160) · [Найти код ошибки](DIAGNOSTICS.md#report-158)

<br clear="all">

## Что нового в Build 164

Добавили поддержку **ASUS RT-AX86U Pro** с Asuswrt-Merlin (`RT-AX86U_PRO` в прошивке). Для Entware `aarch64-3.10` подходит **ASUS AArch64**. На этом роутере [проверили переход с 162 на тестовую 164](COMPATIBILITY.md#rt-ax86u-pro). [Что вошло в выпуск](BUILD164.md#asus).

- [Автоподбор](BUILD164.md#updates) сохраняет режим Auto, List или «Всё». После смены стратегии панель показывает действующий режим. Если сетевой каталог устарел или недоступен, подбор [использует встроенные профили](BUILD164.md#profiles).
- [Импорт](BUILD164.md#import) убирает повторные ссылки на один список в пределах правила, сохраняя разные назначения. Если дубли уже записаны, сделайте резервную копию и повторите импорт.
- В [DPI Detector](BUILD164.md#detector) сохранённые отчёты доступны и на небольшом экране. Прокрутите окно вниз.

[Обзор Build 164](BUILD164.md#overview) · [Изменения в каталоге](BUILD164.md#catalog) · [Выпуск на GitHub](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build164) · [История выпусков](CHANGELOG.md#build164)

<a id="routers"></a>

## Совместимость с Build 164

Для первой установки на Keenetic и Netcraze используйте [команду по SSH](#install-command). Два архива в таблице предназначены для обновления с Build 163.

| Роутер или платформа | Архитектура | Скачать |
| --- | --- | --- |
| [**ASUS RT-AX86U Pro**](COMPATIBILITY.md#rt-ax86u-pro) | `aarch64-3.10` | [ASUS AArch64 · IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_aarch64-3.10.ipk) |
| ASUS ROG Rapture GT-BE19000AI | `aarch64-3.10` | [ASUS AArch64 · IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_aarch64-3.10.ipk) |
| [ASUS RT-AC87U](COMPATIBILITY.md#rt-ac87u) | `armv7-2.6` | [ASUS ARMv7 · IPK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-asus_1.3.2-asus6%2Bb164_armv7.ipk) |
| [OpenWrt 25.12](OPENWRT.md) | `aarch64_cortex-a53` | [OpenWrt · APK](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-native_1.3.2-r164_aarch64_cortex-a53.apk) |
| [Netcraze Ultra NC-1812](COMPATIBILITY.md#keenetic) | `aarch64-3.10` | [Архив · 163 → 164](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-keenetic-netcraze-build164-offline_aarch64-3.10.tar.gz) |
| [Keenetic Extra KN-1711](COMPATIBILITY.md#keenetic) | `mipsel-3.4` | [Архив · 163 → 164](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build164/nfqws2-keenetic-netcraze-build164-offline_mipsel-3.4.tar.gz) |

Для другой модели [сверьте прошивку и архитектуру](COMPATIBILITY.md). Пакет ASUS ARMv7 также рассчитан на Entware `armv7-3.2`. У ASUS и Netcraze бывает одинаковая архитектура, но пакеты у них разные.

**[Как выбрать пакет](DOWNLOADS.md)** · [Что проверили на роутерах и на стенде](COMPATIBILITY.md#build164-checks) · [Проверка обновления и отката](CANDIDATE.md#checks)

## Быстрый старт

<a id="install-command"></a>

### Установка и обновление одной командой

- **ASUS** — предварительно [установите Entware](INSTALL.md#asus-entware).
- **Keenetic и Netcraze** — установите Entware на внешний USB-накопитель с ext4 и включите в родной админке компонент OPKG «Модули ядра подсистемы Netfilter». [Инструкция](INSTALL.md#keenetic).
- **OpenWrt 25.12** · нативный APK для `aarch64_cortex-a53`. Entware не требуется. [Проверить платформу](OPENWRT.md).

Вставьте весь блок в SSH-консоль роутера. Установщик определит платформу и выберет пакет.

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

Для [первого входа](QUICKSTART.md#first-login) откройте адрес из вывода установщика. На Keenetic и Netcraze используйте учётную запись администратора **Entware**.

### Если программа уже установлена

В панели нажмите **«Проверить обновления» → «Подготовить пакет» → «Установить обновление»**. Войдите снова и сверьте Build в шапке. Если время ожидания вышло, проверьте последнюю операцию перед повторной попыткой.

На ASUS и OpenWrt с панелью 158 и новее при обновлении можно оставить «По устройствам». При переходе с 156 [сверьтесь с подсказкой старой панели](PACKAGE-UPDATES.md#device-mode).

**[Панель отключилась при обновлении или показывает 57%?](PACKAGE-UPDATES.md#panel-reconnect)** Оставьте вкладку открытой и подождите несколько минут. Не запускайте вторую установку. Если панель открылась со старым экраном, обновите страницу без кэша. Проверьте результат последней операции.

Команду выше можно использовать, если панель была недоступна ещё до обновления и установка не запущена. [Инструкция по обновлению](PACKAGE-UPDATES.md#panel-update) · [Ручная установка](PACKAGE-UPDATES.md#manual-install) · [SCP / WinSCP](PACKAGE-UPDATES.md#scp).

<a id="внутри-панели"></a>

## Знакомство с панелью

1. Откройте адрес из вывода установщика. На Keenetic и Netcraze путь панели заканчивается на `/nfqws-community/`.
2. В меню **«С чего начать»** пройдите настройку. Откройте каталог стратегий и выберите подходящий вариант.
3. Сохраните настройки, запустите NFQWS2 и проверьте нужные сайты с телефона, компьютера или телевизора.

[Работа с панелью](USAGE.md) · [Все скриншоты](SCREENSHOTS.md)

<a id="что-умеет-панель"></a>

## Возможности

### Активная стратегия и автоматизация

Название действующей стратегии в шапке помогает сразу найти её в импорте. В разделе «Автоматизация» можно выбрать резервный VPN, настроить периодическую проверку и разрешить применение проверенных улучшений.

[Активная стратегия](docs/STRATEGY-AUTOMATION.md#active-strategy) · [Навигация](docs/STRATEGY-AUTOMATION.md#navigation) · [Резервный VPN](docs/STRATEGY-AUTOMATION.md#reserve-vpn) · [Автопроверка](docs/STRATEGY-AUTOMATION.md#automatic-check) · [Автоприменение](docs/STRATEGY-AUTOMATION.md#auto-apply)

### 254 готовые стратегии

В комплект уже входят готовые стратегии и варианты для разных провайдеров, включая Zemidala, Flowseal, nfqws-menu и Zapret2 Magisk. После установки каталог работает и без доступа к GitHub. [В отдельной библиотеке 679 правил](BUILD164.md#catalog).

Откройте **«Импорт стратегий → Стратегии»**, найдите нужный вариант, нажмите **«Применить»** и запустите или перезапустите NFQWS2. Можно вернуть штатную стратегию из настроек панели.

[Каталог стратегий](PRESETS.md) · [Как выбрать и применить](IMPORT.md#zapret2)

### Подбор стратегий (бета)

Помогает найти рабочую стратегию под вашу сеть. Встроенный генератор составляет новые варианты из совместимых сочетаний. Можно также поручить роутеру сравнить готовые стратегии. Для подбора установите DPI Detector через панель, если утилиты ещё нет.

1. Откройте **«Подбор стратегий (бета)»** и выберите **«Сравнить готовые стратегии»** или **«Создать новую стратегию»**.
2. Укажите нужные сервисы, нажмите **«Начать подбор»** и дождитесь всех проверок.
3. Выберите результат, проверьте видео или другие нужные функции на своих устройствах. Дайте проигрывателю набрать буфер.
4. Примените или сохраните удачную стратегию. Можно продолжить поиск с несколькими результатами.

По завершении подбора роутер возвращает исходную стратегию. Вы сами выбираете, какой вариант сохранять.

Генератор по умолчанию делает два прогона. При выборе YouTube также проверяются API и сервер доставки видео для вашего подключения. [Проверка YouTube](docs/LOCAL-STRATEGY-PICKER.md#youtube-check) · [Количество прогонов](docs/LOCAL-STRATEGY-PICKER.md#search-runs) · [Стабильность подбора](docs/LOCAL-STRATEGY-PICKER.md#picker-continuity).

### Оркестратор (бета)

Помогает при повторных сбоях выбранных сайтов. Примените основную стратегию, а оркестратор при необходимости попробует другие готовые цепочки для новых соединений и запомнит удачные варианты.

1. Откройте **«Оркестратор (бета)»**.
2. В **«Изменить сайты и стратегии»** укажите сайты. Для начала используйте **«Автоматический выбор»** кандидатов.
3. Нажмите **«Запустить»** и пользуйтесь сервисами как обычно. Оркестратор продолжит работать в фоне. Кнопка **«Остановить»** возвращает основную стратегию.

Подбор и оркестратор доступны во всех пяти пакетах Build 164 из таблицы совместимости. Обе функции экспериментальные, результат зависит от провайдера и устройства. [Подробная инструкция](docs/LOCAL-STRATEGY-PICKER.md).

На совместимых роутерах оркестратор учитывает, продолжают ли поступать данные в длинных видеосоединениях. [Проверка воспроизведения](docs/LOCAL-STRATEGY-PICKER.md#media-delivery). [Двухминутная проверка](BUILD160.md#playback) показывает, поступали ли данные на устройство. Сколько секунд видео осталось в буфере, видит сам проигрыватель.

| Подбор стратегий · снимок 156 | Оркестратор · снимок 156 |
| --- | --- |
| [![Настройки подбора](images/screenshots/build156-picker-ru.png)](images/screenshots/build156-picker-ru.png) | [![Настройки оркестратора](images/screenshots/build156-orchestrator-ru.png)](images/screenshots/build156-orchestrator-ru.png) |

### SmartDNS

Позволяет выбирать DNS-серверы для отдельных сайтов и остальных запросов, в том числе защищённые DNS (DoH и DoT). Это помогает получать нужные адреса сайтов и совместно использовать DNS и NFQWS2.

1. Откройте **«SmartDNS»**, добавьте серверы и создайте отдельную **Категорию DNS** для нужных сайтов.
2. Проверьте ответы, при необходимости добавьте резервный сервер и включите SmartDNS.
3. На поддерживаемых роутерах настройте **«Привязку DNS-группы к стратегии»**. Новые адреса появятся автоматически, старые исчезнут после истечения срока их действия.

SmartDNS подключается по желанию. На ASUS и OpenWrt есть мастер подключения DNS. На поддерживаемых Keenetic и Netcraze с Entware укажите SmartDNS отдельно в настройках DNS роутера. [Настройка, проверка и возврат прежнего DNS](SMARTDNS.md).

### Разные стратегии для разных устройств

Например, можно назначить свою стратегию телевизору, компьютеру или телефону. Функция доступна на ASUS с Entware и OpenWrt.

1. В разделе **«Устройства»** найдите нужное устройство по имени, IP или MAC.
2. Выберите стратегию. Для возврата к основным настройкам выберите **«Общая стратегия»**.
3. Нажмите **«Применить»**. Кнопки запуска и перезапуска NFQWS2 также сохраняют выбор и сразу включают его.

[Профили устройств и ограничения](docs/DEVICE-PROFILES.md)

### Импорт и экспорт

Переносите свою стратегию между ASUS, OpenWrt, Keenetic и Netcraze в одном JSON-файле. В него входят списки, явно заданные исключения адресов и необходимые файлы стратегии.

- На исходном роутере сохраните настройки и нажмите **«Экспорт в файл»**.
- На другом роутере откройте **«Импорт стратегий → Из файла»**, выберите JSON, нажмите **«Применить»** и перезапустите NFQWS2.
- SmartDNS переносится по желанию. Отметьте **«Добавить настройки SmartDNS»** при экспорте и **«Импортировать SmartDNS в черновик»** при импорте. Подключите профиль DNS отдельно, когда будете готовы.

[Инструкция по переносу стратегии](IMPORT.md)

### DPI Detector

Проверьте доступность сайтов и работу DNS на своей сети. Кнопка **DPI Detector** открывает терминал диагностики и отдельную **«Проверку сервисов»**. Результаты можно скачать в TXT и использовать для сравнения стратегий.

[Как запускать проверки и читать результаты](DPI-DETECTOR.md)

### Недоступные IP на ASUS

У сайта бывает несколько IP. Если один из них не отвечает, приложение может долго ждать. Роутер проверяет адрес после двух сбоев за минуту. Если проверка подтверждает сбой, адрес исключается на 24 часа. Повторное подтверждение за 30 дней продлевает срок до 7 дней. Три успешные проверки подряд возвращают адрес раньше. Если IP единственный, запасного адреса нет.

Эта функция доступна на ASUS. Она действует для выбранных устройств. Фильтр обычного DNS по UDP убирает адрес только при наличии альтернативы. DNS по TCP, DoH и DoT остаются без изменений.

### Перезапуск службы

Рядом с кнопкой перезапуска откройте **«Перезапуск по таймеру»**. Таймер перезапускает работающую службу NFQWS2. Роутер продолжает работать. Опция **«Включать NFQWS2 после сбоя»** даёт до трёх попыток запуска. Если вы остановили службу вручную, она останется выключенной.

<a id="telegram-proxy-guide"></a>

### Прокси Telegram

На ASUS, Keenetic и Netcraze с Entware войдите как администратор. Откройте **«Прокси для Telegram» → «Без Docker» → Entware**. Выберите свободный TCP-порт от 1024 и нажмите **«Установить на этот роутер»**. После ответа Telegram откройте ссылку подключения. [Обновление с сохранением порта](CANDIDATE.md#mtproto) · [Окно настройки](SCREENSHOTS.md#telegram).

<details>
<summary>Подробная установка MTProto</summary>

Команду выполняйте на выбранном устройстве. Для Portainer выберите **Docker → Portainer**, затем **Stacks → Add stack → Web editor → Deploy the stack**; для запуска скрипта — **Docker → Терминал**. Для ручной установки без Docker нужен свободный TCP-порт 1024–65535 и запуск от root: на ASUS, Keenetic и Netcraze понадобится Entware, на Linux — systemd, Python 3.8+ и python3-venv. Установщик не открывает межсетевой экран; доступ к выбранному порту настраивается отдельно. Локальная ссылка с IP роутера работает из его сети; при CGNAT внешний доступ по адресу провайдера без дополнительного решения недоступен.

Сохраните ссылку для подключения в закрытом месте. Для управляемого прокси выберите «Обновить» в панели. Для ручной установки сохраните сгенерированный скрипт отдельно. Проверьте отправку сообщений и загрузку медиа в Telegram.

</details>

<a id="project-guides"></a>

## Документация

[Итоги проекта к Build 160](BUILD160.md#overview) · [Проверка DNS](DPI-DETECTOR.md#dns-results) · [Подбор под свою сеть](docs/LOCAL-STRATEGY-PICKER.md)

| Задача | Инструкция |
| --- | --- |
| Установить или удалить | [Быстрый старт](QUICKSTART.md) · [Установка и удаление](INSTALL.md) |
| Скачать пакет и установить вручную | [Пакеты](DOWNLOADS.md) · [Ручная установка](MANUAL-INSTALL.md) |
| Настроить программу и устройства | [Работа с панелью](USAGE.md) · [Профили устройств](docs/DEVICE-PROFILES.md) |
| Настроить автоматику и резервный VPN | [Активная стратегия и автоматизация](docs/STRATEGY-AUTOMATION.md) |
| Подобрать или перенести стратегию | [Каталог стратегий](PRESETS.md) · [Подбор и оркестратор](docs/LOCAL-STRATEGY-PICKER.md) · [Импорт и экспорт](IMPORT.md) |
| Настроить DNS | [SmartDNS](SMARTDNS.md) |
| Обновить программу | [Обновление](PACKAGE-UPDATES.md) |
| Установить прокси Telegram | [Entware и обновление](CANDIDATE.md#mtproto) · [Настройка в панели](SCREENSHOTS.md#telegram) |
| Разобраться с проблемой | [Диагностика](DIAGNOSTICS.md) · [DPI Detector](DPI-DETECTOR.md) |
| Проверить совместимость | [ASUS / Entware](COMPATIBILITY.md) · [Keenetic и Netcraze](COMPATIBILITY.md#keenetic) · [OpenWrt](OPENWRT.md) |
| Проверить обновление и вернуть настройки | [Что проверяли](CANDIDATE.md#checks) · [Обновление с профилями устройств](PACKAGE-UPDATES.md#device-mode) · [Коды ошибок](CANDIDATE.md#diagnostics) |
| Посмотреть интерфейс и историю изменений | [Скриншоты](SCREENSHOTS.md) · [Изменения](CHANGELOG.md) · [Примечания к выпуску](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build164) |
| Помочь проекту | [Как помочь](CONTRIBUTING.md) |

Обсудить настройки с другими пользователями можно в [чате сообщества](https://t.me/nfqws2AsusCommunityChat). Для ошибок используйте [GitHub Issues](https://github.com/madworldpay/nfqws2-asus-community/issues). [Написать Фрэнку](https://t.me/Profy13).

<a id="project-support"></a>

## Поддержать проект

Если хотите поддержать развитие NFQWS2 COMMUNITY, буду рад любой сумме.
Донаты помогают оплачивать ИИ-токены для разработки, а ваша поддержка
мотивирует меня выпускать обновления. Спасибо, что пользуетесь проектом!

[![ЮMoney](https://img.shields.io/badge/ЮMoney-4100119670967911-8B3FFD)](https://yoomoney.ru/to/4100119670967911)
[![Boosty · поддержать](https://img.shields.io/badge/Boosty-поддержать-F15F2C)](https://boosty.to/madworldpay/donate)
[![CloudTips](https://img.shields.io/badge/CloudTips-2F65F8)](https://pay.cloudtips.ru/p/0fc92e97)
[![Криптокошельки](https://img.shields.io/badge/%D0%9A%D1%80%D0%B8%D0%BF%D1%82%D0%BE%D0%BA%D0%BE%D1%88%D0%B5%D0%BB%D1%8C%D0%BA%D0%B8-6D5BD0)](#crypto-wallets)
· [Написать Фрэнку о других способах поддержки](https://t.me/Profy13)

<a id="crypto-wallets"></a>

### Криптокошельки

| Сеть | Валюта | Адрес |
| --- | --- | --- |
| <a id="wallet-tron"></a>TRON · TRC20 | USDT | `TUZf9Ap4Z47FZdmpavtPdqMTsxfSD2cELA` |
| <a id="wallet-ethereum"></a>Ethereum | ETH · USDT / USDC (ERC20) | `0xb2acf70b01394617e52e5d1e0b25256429fcb4da` |
| <a id="wallet-solana"></a>Solana | SOL · USDC | `92AfAH7YfobQC4RTDv1pSQY6og9DVDKhqcAWZ4RM6XsF` |
| <a id="wallet-bitcoin"></a>Bitcoin | BTC | `1C1VXdi5JaEiHYJaTPWXcHwxwxok1dBJwn` |

Выбирайте сеть, указанную рядом с адресом.

Отзывы, рабочие стратегии и помощь другим участникам тоже очень ценны.

## Благодарности

Спасибо авторам проектов, на которых основана адаптация и её дополнительные возможности:

- [NFQWS2 Keenetic](https://github.com/nfqws/nfqws2-keenetic) и [WebUI Keenetic](https://github.com/nfqws/nfqws-keenetic-web) — основа порта и веб-интерфейса.
- [zapret2 — bol-van](https://github.com/bol-van/zapret2) — движок nfqws2 и Lua-механизмы обхода.
- [Anonym-tsk/zapret2](https://github.com/Anonym-tsk/zapret2/tree/tls-reasm-fastpath) — доработки TLS fastpath, адаптированные в сборках.
- [DPI Detector — Runnin4ik](https://github.com/Runnin4ik/dpi-detector) — самостоятельный инструмент диагностики доступности и DNS.
- [SmartDNS — pymumu](https://github.com/smartdns/smartdns) — DNS-резолвер.
- [tg-ws-proxy — Flowseal](https://github.com/Flowseal/tg-ws-proxy) и [Docker-сборка LordArrin](https://github.com/LordArrin/tg-ws-proxy-docker) — основа установки прокси для Telegram.

При исследовании способов обхода также используем материалы и инструменты
[blockcheckw](https://github.com/rcd27/blockcheckw),
[b4](https://github.com/DanielLavrushin/b4) и
[Flowseal/zapret-discord-youtube](https://github.com/Flowseal/zapret-discord-youtube).
Их упоминание не означает, что все функции этих проектов включены в пакет.

Наша ASUS-адаптация распространяется по [MIT](LICENSE). Сторонние компоненты сохраняют
свои лицензии и авторство.
[Авторство и лицензии компонентов](UPSTREAM.md) · [Полные уведомления](THIRD-PARTY-NOTICES.txt).

[English](README.en.md)
