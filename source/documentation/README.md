<a id="nfqws2-asus-community"></a>

Сведения по Build 128 находятся в [инструкции установки](INSTALL.md) и [описании выпуска](release-notes.md). Прежние снимки экрана и ссылки ниже относятся к Build 114.


# NFQWS2 COMMUNITY

[English](README.en.md)

[Последний выпуск](https://github.com/madworldpay/nfqws2-asus-community/releases/latest) · [Выбрать пакет](DOWNLOADS.md) · [Документация](#project-guides) · [Чат в Telegram](https://t.me/nfqws2AsusCommunityChat) · [Поддержать проект](#project-support)

<details>
<summary>Все ссылки проекта</summary>

**Установка** · [Какой пакет выбрать](DOWNLOADS.md) · [Быстрый старт](QUICKSTART.md) · [ASUS / Entware](INSTALL.md#asus-entware) · [Keenetic и Netcraze](INSTALL.md#keenetic) · [OpenWrt](OPENWRT.md) · [Что нового](CHANGELOG.md)

**Панель** · [Импорт](IMPORT.md) · [Стратегии](PRESETS.md) · [Профили устройств](docs/DEVICE-PROFILES.md) · [Подбор стратегий (бета)](docs/LOCAL-STRATEGY-PICKER.md) · [SmartDNS](SMARTDNS.md) · [MTProto](#telegram-proxy-guide) · [DPI Detector](DPI-DETECTOR.md)

**Справка** · [Совместимость](COMPATIBILITY.md) · [Обновления](PACKAGE-UPDATES.md) · [Диагностика](DIAGNOSTICS.md) · [Скриншоты](SCREENSHOTS.md#build114)

**Связь** · [Написать Фрэнку](https://t.me/Profy13) · [Сообщить об ошибке](https://github.com/madworldpay/nfqws2-asus-community/issues)

**Поддержать проект** · [ЮMoney](https://yoomoney.ru/to/4100119670967911) · [Boosty](https://boosty.to/madworldpay/donate) · [TRON (USDT)](#wallet-tron) · [Ethereum](#wallet-ethereum) · [Solana](#wallet-solana) · [Bitcoin](#wallet-bitcoin)

</details>

![NFQWS2 COMMUNITY](images/nfqws2-asus-community.png)

[![Последний выпуск](https://img.shields.io/github/v/release/madworldpay/nfqws2-asus-community?label=release)](https://github.com/madworldpay/nfqws2-asus-community/releases/latest)
[![GitHub Stars](https://img.shields.io/github/stars/madworldpay/nfqws2-asus-community?style=flat&logo=github)](https://github.com/madworldpay/nfqws2-asus-community/stargazers)
[![License: MIT](https://img.shields.io/badge/license-MIT-orange)](LICENSE)
[![ЮMoney](https://img.shields.io/badge/ЮMoney-4100119670967911-8B3FFD)](https://yoomoney.ru/to/4100119670967911)
[![Boosty · поддержать](https://img.shields.io/badge/Boosty-поддержать-F15F2C)](https://boosty.to/madworldpay/donate)
[![CloudTips](https://img.shields.io/badge/CloudTips-2F65F8)](https://pay.cloudtips.ru/p/0fc92e97)
[![Криптокошельки](https://img.shields.io/badge/%D0%9A%D1%80%D0%B8%D0%BF%D1%82%D0%BE%D0%BA%D0%BE%D1%88%D0%B5%D0%BB%D1%8C%D0%BA%D0%B8-6D5BD0)](#crypto-wallets)

NFQWS2 COMMUNITY — веб-панель для ASUSWRT-Merlin, OpenWrt, Keenetic и Netcraze. На ASUS, Keenetic и Netcraze используется Entware, для OpenWrt выпускаются нативные пакеты. NFQWS2 обрабатывает трафик прямо на роутере без VPN-туннеля.

## Что вы получаете

| Возможность | Что можно сделать |
| --- | --- |
| [Импорт стратегий](IMPORT.md) | Искать готовые пресеты Zapret2 Magisk, Zemidala, Flowseal и nfqws-menu и профили провайдеров по названию, автору и заметкам. Загружать свой JSON или конфиг Keenetic. Просматривать настройки и файлы перед применением. |
| [Профили устройств](docs/DEVICE-PROFILES.md) | На ASUS с Entware и OpenWrt использовать общую стратегию или назначать разные профили телефону, приставке и ПК. |
| [Подбор стратегий (бета)](docs/LOCAL-STRATEGY-PICKER.md) | Запускать несколько прогонов, сравнивать пронумерованные варианты и дорабатывать выбранные. |
| [SmartDNS](SMARTDNS.md) | Настраивать DNS для отдельных доменов в мастере ASUS с Entware и OpenWrt. На Keenetic и Netcraze с ARM64 панель запускает локальный резолвер, который выбирается в настройках DNS роутера. |
| [DPI Detector](DPI-DETECTOR.md) | Сравнивать доступность сервисов до и после изменений и скачивать TXT-отчёты. |
| [Прокси Telegram](#telegram-proxy-guide) | Устанавливать MTProto на ASUS с Entware, Linux или Docker. |

## Быстрый старт

### ASUSWRT-Merlin / Entware

**Если Entware уже работает в `/opt`, переходите к команде установки.**
На свежей ASUSWRT-Merlin сначала подготовьте Entware:

1. Подключите USB-накопитель с Linux-файловой системой — обычно ext4; ext2/ext3 также подходят. Перед форматированием сохраните нужные файлы с накопителя.
2. Включите SSH для локальной сети в **«Администрирование → Система»** и подключитесь к роутеру с учётной записью администратора ASUS.
3. В SSH выполните `amtm`, выберите `ep` и дождитесь завершения установки Entware.
4. Нажмите `e`, затем Enter, чтобы выйти из меню `amtm` обратно в ту же SSH-консоль. Проверьте Entware командой `/opt/bin/opkg print-architecture`.

<a id="install-command"></a>

### Установка одной командой

Вставьте блок целиком в SSH-консоль роутера. Одна команда выбирает пакет для ASUS с Entware, Keenetic или Netcraze с Entware и нативного OpenWrt.

На Keenetic или Netcraze включите компонент OPKG, выберите накопитель для Entware и дождитесь завершения её установки. Войдите по SSH в Entware как `root`. Установщик проверит прошивку и архитектуру Entware, установит подходящие панель и движок и покажет адрес панели. Панель использует штатную службу NFQWS2.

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

**Если нужна ручная установка ASUS:** скачайте IPK своей архитектуры и перенесите его через WinSCP/SCP
или сетевую папку флешки по Samba. [Ручная установка с примерами для Проводника](MANUAL-INSTALL.md).

**На ASUS уже стоит прежняя сборка?** Для обновления используйте ту же команду по SSH. [Что делать, если панель остановилась на проверке настроек](PACKAGE-UPDATES.md#installer-recovery).

### OpenWrt

Выполните ту же команду по SSH от имени `root`. Установщик выберет нативный пакет для вашей прошивки и архитектуры. [Установка на OpenWrt](OPENWRT.md).

### После установки

1. Откройте адрес панели, который показал установщик. На Keenetic и Netcraze используйте `http://<адрес-роутера>:90/nfqws-community/`.
2. Выберите **«С чего начать»** и укажите нужные устройства. На ASUS выполните проверку ARK, если она появится. [Настройка панели](USAGE.md).
3. Откройте **«Импорт стратегий → Стратегии»**, выберите профиль и нажмите **«Применить»**. Затем отдельно нажмите **«Запустить»** или **«Перезапустить»**. На поддерживаемых устройствах можно подключить SmartDNS. [Импорт](IMPORT.md) · [SmartDNS](SMARTDNS.md).
4. Проверьте сервис на нужном устройстве. Для видео проверьте воспроизведение и перемотку, для голоса — звонок. [Как читать отчёты Detector](DPI-DETECTOR.md).

На ASUS и OpenWrt после первой установки обработка выключена. На Keenetic и Netcraze панель подключается к установленной службе NFQWS2.

На ASUS войдите с учётной записью администратора роутера. Если панель не может прочитать системные учётные записи, доступен первоначальный резервный вход `root` с паролем `asus`. Ранее заданный отдельный пароль панели сохраняется при обновлении.

<a id="внутри-панели"></a>

## Как выглядит панель

[![Настройки NFQWS2 Build 114 на ASUS, тёмная тема](images/screenshots/build114-panel-dark-ru.png)](SCREENSHOTS.md#build114)

На широком экране разделы, версия и справка находятся в боковом меню. На узком или низком экране разделы открываются через горизонтальные вкладки. Нижняя панель по умолчанию свёрнута.

[Светлая тема и списки Build 114](SCREENSHOTS.md#build114) · [Мобильный вид и предыдущие версии](SCREENSHOTS.md#build99).

<a id="что-умеет-панель"></a>

## Настройка трафика и устройств

| Настройка | Варианты |
| --- | --- |
| Какие сайты | **List** использует ваш список доменов. **Auto** также пополняет его при проблемах с соединением. **All** обрабатывает подходящий трафик с учётом исключений. |
| Какие устройства | Все, только выбранные или все, кроме выбранных. На ASUS с Entware и OpenWrt разные стратегии назначаются в разделе **«Устройства»**. |

Порты и протоколы задаёт выбранная стратегия. Режим Auto пополняет список доменов. Рабочий вариант можно найти во вкладке **«Подбор стратегий (бета)»**. [Настройки панели](USAGE.md) · [Профили устройств](docs/DEVICE-PROFILES.md).

### Совместимость и диагностика

Результат стратегии зависит от сети и сервиса. На ASUS модуль ARK может мешать поступлению пакетов, а на OpenWrt стоит проверить ускорение трафика. Для выбора пакета сверяйте прошивку, архитектуру и поддержку ядра. [Совместимость](COMPATIBILITY.md) · [Диагностика](DIAGNOSTICS.md).

### Перезапуск службы

Значок **↻** перезапускает NFQWS2, а **⏱** открывает выбор интервала: 4, 12, 24 часа или от 1 до 168 часов вручную. Это может пригодиться устройствам с небольшим объёмом ОЗУ. Таймер перезапускает только работающую службу. Переключатель **«Восстанавливать службу»** разрешает до трёх попыток после сбоя с паузами 1, 5 и 15 минут; затем нужен ручной запуск. Обе функции изначально выключены. Ручная остановка имеет приоритет. На OpenWrt нужен работающий системный cron.

### Недоступные IP на ASUS

Вкладка **«Недоступные IP»** помогает сократить зависания, когда сервис выдаёт несколько адресов, а часть из них недоступна. После независимого подтверждения адрес исключается на **24 часа**, при повторном случае — на **7 дней**. Единичного тайм-аута или сбоя QUIC недостаточно. Функция включена по умолчанию; переключатель **«Запоминать недоступные адреса»** позволяет её отключить.

Если в обычном ответе DNS по UDP есть рабочие альтернативы, недоступный адрес убирается. Новые TCP/UDP-соединения к нему на порту **443** завершаются без долгого ожидания. В списке видны оставшийся срок и результат проверки; доступны **«Перепроверить»**, **«Убрать»** и **«Очистить список»**. Автопроверка возвращает адрес после трёх успешных проверок; проверки идут по очереди, не чаще раза в 15 минут для каждого IP. Кнопка перепроверки ставит проверку в очередь. Список хранится в `/opt/etc/nfqws2/ip-health/bans.json`; просматривать и очищать его удобнее в панели.

Устройства из исключений не затрагиваются. При остановке обработчика ограничения перестают действовать. **DNS по TCP, DoH и DoT не фильтруются; одновременная работа нескольких WAN не поддерживается.** В нативном OpenWrt эта функция пока недоступна. Подходящая стратегия NFQWS2 по-прежнему нужна.

<a id="telegram-proxy-guide"></a>

### Прокси Telegram

На ASUS с Entware откройте **MTProto для Telegram**, войдите с паролем администратора и нажмите **Установить на этот роутер**. Панель предложит ссылку для подключения после ответа Telegram через новый прокси. Для отдельного Linux-сервера сохраните скрипт, а для Docker выберите команду или стек Portainer. Для подключения вне дома нужен доступный извне адрес и порт.

Команду выполняйте на выбранном устройстве. Для Portainer выберите **Docker → Portainer**, затем **Stacks → Add stack → Web editor → Deploy the stack**; для запуска скрипта — **Docker → Терминал**. Без Docker нужен свободный TCP-порт 1024–65535 и запуск от root: на ASUS — Entware, на Linux — systemd, Python 3.8+ и python3-venv. Установщик не открывает межсетевой экран; доступ к выбранному порту настраивается отдельно. Локальная ссылка с IP роутера работает из его сети; при CGNAT внешний доступ по адресу провайдера без дополнительного решения недоступен.

Сохраните ссылку и конфигурацию до закрытия окна: панель не сохраняет сгенерированный ключ. **«Другой секрет»** меняет только текст будущей установки. Для установленного прокси используйте показанную команду диагностики; после установки проверьте сообщения и медиа в Telegram.

## Обновление и помощь

Начните с кнопки **«Проверить обновления»**. Если обновление из панели недоступно, запустите актуальный установщик по SSH или воспользуйтесь ручной установкой. С каждым выпуском доступны контрольные суммы и архив исходников. [Обновление через панель, вручную и по SCP/WinSCP](PACKAGE-UPDATES.md).

На Keenetic и Netcraze с опубликованной Build 112 можно перейти на Build 114 без подключения роутера к интернету. [Офлайн-архив для трёх архитектур Entware](https://github.com/madworldpay/nfqws2-asus-community/releases/download/build114/nfqws2-keenetic-netcraze-build114-offline.tar.gz) · [Ручная установка](PACKAGE-UPDATES.md#manual-install).

Чтобы поделиться стратегией или диагностикой, откройте **«Экспорт / поделиться»**. Проверьте выбранные файлы в предпросмотре перед сохранением или отправкой. [Руководство по экспорту](IMPORT.md).

Если нужна помощь, укажите платформу роутера, действия и точную ошибку. На поддерживаемых конфигурациях ASUS и OpenWrt **«Технический канал»** в панели даёт временный доступ администратора для согласованной диагностики. [Чат сообщества](https://t.me/nfqws2AsusCommunityChat) · [GitHub Issues](https://github.com/madworldpay/nfqws2-asus-community/issues) · [Диагностика](DIAGNOSTICS.md).

<a id="project-support"></a>

## Поддержать проект

Если хотите поддержать развитие NFQWS2 COMMUNITY, буду рад любой сумме.
Донаты помогают оплачивать ИИ-токены для разработки, а ваша поддержка
мотивирует меня выпускать обновления. Спасибо, что пользуетесь проектом!

[![ЮMoney](https://img.shields.io/badge/ЮMoney-4100119670967911-8B3FFD)](https://yoomoney.ru/to/4100119670967911)
[![Boosty · поддержать](https://img.shields.io/badge/Boosty-поддержать-F15F2C)](https://boosty.to/madworldpay/donate)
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
- [SmartDNS — pymumu](https://github.com/pymumu/smartdns) — DNS-резолвер.
- [tg-ws-proxy — Flowseal](https://github.com/Flowseal/tg-ws-proxy) и [Docker-сборка LordArrin](https://github.com/LordArrin/tg-ws-proxy-docker) — основа установки прокси для Telegram.

При исследовании способов обхода также используем материалы и инструменты
[blockcheckw](https://github.com/rcd27/blockcheckw),
[b4](https://github.com/DanielLavrushin/b4) и
[Flowseal/zapret-discord-youtube](https://github.com/Flowseal/zapret-discord-youtube).
Их упоминание не означает, что все функции этих проектов включены в пакет.

Наша ASUS-адаптация распространяется по [MIT](LICENSE). Сторонние компоненты сохраняют
свои лицензии и авторство.
[Авторство и лицензии компонентов](UPSTREAM.md) · [Полные уведомления](THIRD-PARTY-NOTICES.txt).

<a id="project-guides"></a>

## Документация

Начните с нужной задачи; основные действия уже приведены на самой странице инструкции.

| Задача | Инструкция |
| --- | --- |
| Установить или удалить | [Быстрый старт](QUICKSTART.md) · [Установка и удаление](INSTALL.md) |
| Выбрать файл для ручной установки | [Пакеты](DOWNLOADS.md) · [Установка IPK](MANUAL-INSTALL.md) |
| Настроить работу программы | [Панель и устройства](USAGE.md) · [Импорт и обмен профилями](IMPORT.md) |
| Выбрать готовую стратегию или DNS | [Каталог профилей](PRESETS.md) · [SmartDNS](SMARTDNS.md) |
| Подбор стратегий (бета) | [Запуск в панели и просмотр результатов](docs/LOCAL-STRATEGY-PICKER.md) |
| Обновить программу | [Обновление](PACKAGE-UPDATES.md) |
| Разобраться с проблемой | [Диагностика](DIAGNOSTICS.md) · [DPI Detector](DPI-DETECTOR.md) |
| Проверить совместимость | [ASUS / Entware](COMPATIBILITY.md) · [Keenetic и Netcraze](COMPATIBILITY.md#keenetic) · [OpenWrt](OPENWRT.md) |
| Поделиться результатом | [Помощь проекту](CONTRIBUTING.md) |

[English](README.en.md)
