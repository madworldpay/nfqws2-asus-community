<a id="nfqws2-asus-community"></a>

# NFQWS2 COMMUNITY

[English](README.en.md)

[Последний выпуск](https://github.com/madworldpay/nfqws2-asus-community/releases/latest) · [Выбрать пакет](DOWNLOADS.md) · [Документация](#project-guides) · [Чат в Telegram](https://t.me/nfqws2AsusCommunityChat) · [Поддержать проект](#project-support)

<details>
<summary>Все ссылки проекта</summary>

**Установка** · [Какой пакет выбрать](DOWNLOADS.md) · [Быстрый старт](QUICKSTART.md) · [ASUS / Entware](INSTALL.md#asus-entware) · [Keenetic и Netcraze](INSTALL.md#keenetic) · [OpenWrt](OPENWRT.md) · [Что нового](CHANGELOG.md)

**Панель** · [Импорт](IMPORT.md) · [Стратегии](PRESETS.md) · [Подбор и оркестратор](docs/LOCAL-STRATEGY-PICKER.md) · [Профили устройств](docs/DEVICE-PROFILES.md) · [SmartDNS](SMARTDNS.md) · [MTProto](#telegram-proxy-guide) · [DPI Detector](DPI-DETECTOR.md)

**Справка** · [Совместимость](COMPATIBILITY.md) · [Обновления](PACKAGE-UPDATES.md) · [Диагностика](DIAGNOSTICS.md) · [Скриншоты](SCREENSHOTS.md#build150)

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

## Быстрый старт

<a id="install-command"></a>

### Установка и обновление одной командой

Вставьте весь блок в SSH-консоль роутера. Для ASUS, Keenetic и Netcraze сначала установите Entware. Для Keenetic и Netcraze используйте внешний USB-накопитель с ext4 и включите в родной админке компонент OPKG «Модули ядра подсистемы Netfilter». На OpenWrt установщик выберет нативный пакет.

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

Для Build 150 доступны пять вариантов. Выберите один файл под свою прошивку и архитектуру. Для OpenWrt 24.10, других архитектур OpenWrt 25.12 и Keenetic с MIPS big-endian доступна [Build 128](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build128).

[Файлы для ручной установки](DOWNLOADS.md) · [Обновить из панели](PACKAGE-UPDATES.md#panel-update) · [SCP / WinSCP](PACKAGE-UPDATES.md#scp)

<a id="внутри-панели"></a>

## Панель Build 150

Откройте адрес из вывода установщика. На Keenetic и Netcraze путь панели заканчивается на `/nfqws-community/`. В меню «С чего начать» выберите нужные функции. SmartDNS опционален.

[![Обзор панели Build 130](images/screenshots/build130-overview-light-ru.png)](SCREENSHOTS.md#build130)

[Снимки новых функций Build 150](SCREENSHOTS.md#build150) · [Панель на телефоне](SCREENSHOTS.md#mobile) · [Все изменения](source/documentation/release-notes.md)

<a id="что-умеет-панель"></a>

### Подбор стратегий (бета)

Роутер сам проверяет разные способы открыть нужные сайты. Вы можете сравнить готовые стратегии или поручить панели составить новую. Когда проверка закончится, можно сохранить и применить понравившийся вариант.

1. Откройте **«Подбор стратегий (бета)»** и выберите нужные сайты.
2. Нажмите **«Начать подбор»** и дождитесь окончания проверки.
3. Выберите результат. Проверьте видео или другие нужные функции и сохраните стратегию.

### Оркестратор (бета)

Если выбранный сайт периодически перестаёт открываться, оркестратор может попробовать другие готовые стратегии и запомнить рабочую. Это помогает, когда условия у провайдера меняются.

Откройте **«Оркестратор (бета)»**, выберите сайты и нажмите **«Запустить»**. Кнопка **«Остановить»** возвращает основные настройки.

Обе функции доступны в бета-пакете ASUS AArch64. [Подробнее о подборе и оркестраторе](docs/LOCAL-STRATEGY-PICKER.md).

### SmartDNS

Создавайте отдельные группы сайтов и назначайте им подходящие DNS-серверы. Можно проверить ответы, добавить резервный сервер и увидеть, какие адреса получены для каждого сайта. На поддерживаемых роутерах SmartDNS может автоматически передавать эти адреса NFQWS2, поэтому списки не надо постоянно обновлять вручную.

Откройте **«SmartDNS»**, добавьте группу сайтов и проверьте настройки. Затем включите SmartDNS и при необходимости настройте **«Привязку DNS-группы к стратегии»**. [Инструкция](SMARTDNS.md).

### Разные стратегии для разных устройств

1. Откройте **«Устройства»** на ASUS с Entware или OpenWrt. Нажмите строку устройства. Найти его можно по имени, IP или MAC.
2. Выберите стратегию. Можно заранее открыть каталог и посмотреть варианты. Повторите выбор для других устройств. Для возврата к основным настройкам выберите **«Общая стратегия»**.
3. Кнопка **«Применить»** сохраняет выбор. Чтобы правила сразу заработали, нажмите **«Перезапустить NFQWS2»** или **«Запустить NFQWS2»**. Обе кнопки запуска также сохраняют выбор.

[Профили устройств и ограничения](docs/DEVICE-PROFILES.md)

### Импорт и экспорт

**«Экспорт в файл»** сохраняет действующую стратегию, списки, исключения адресов и нужные ей файлы в одном JSON. Чтобы перенести её на другой роутер, выберите **«Импорт стратегий» → «Из файла» → «Применить»**. SmartDNS переносится по желанию. При экспорте отметьте **«Добавить настройки SmartDNS»**, при импорте — **«Импортировать SmartDNS в черновик»**. Текущие настройки DNS продолжат работать до отдельного подключения профиля. [Как перенести стратегию](IMPORT.md).

[Как пользоваться импортом](IMPORT.md) · [SmartDNS](SMARTDNS.md) · [Диагностика](DIAGNOSTICS.md)

### Недоступные IP на ASUS

У сайта бывает несколько IP. Если один из них не отвечает, приложение может долго ждать. Роутер проверяет адрес после двух сбоев за минуту. Если проверка подтверждает сбой, адрес исключается на 24 часа. Повторное подтверждение за 30 дней продлевает срок до 7 дней. Три успешные проверки подряд возвращают адрес раньше. Если IP единственный, запасного адреса нет.

Это опциональная функция ASUS. Она действует для выбранных устройств. Фильтр обычного DNS по UDP убирает адрес только при наличии альтернативы. DNS по TCP, DoH и DoT остаются без изменений.

### Перезапуск службы

Рядом с кнопкой перезапуска откройте **«Перезапуск по таймеру»**. Таймер перезапускает работающую службу NFQWS2. Роутер продолжает работать. Опция **«Включать NFQWS2 после сбоя»** даёт до трёх попыток запуска. Если вы остановили службу вручную, она останется выключенной.

<a id="telegram-proxy-guide"></a>

### Прокси Telegram

На ASUS с Entware откройте **MTProto для Telegram**, войдите с паролем администратора и нажмите **Установить на этот роутер**. Панель предложит ссылку для подключения после ответа Telegram через новый прокси. Для отдельного Linux-сервера сохраните скрипт, а для Docker выберите команду или стек Portainer. Для подключения вне дома нужен доступный извне адрес и порт.

Команду выполняйте на выбранном устройстве. Для Portainer выберите **Docker → Portainer**, затем **Stacks → Add stack → Web editor → Deploy the stack**; для запуска скрипта — **Docker → Терминал**. Без Docker нужен свободный TCP-порт 1024–65535 и запуск от root: на ASUS — Entware, на Linux — systemd, Python 3.8+ и python3-venv. Установщик не открывает межсетевой экран; доступ к выбранному порту настраивается отдельно. Локальная ссылка с IP роутера работает из его сети; при CGNAT внешний доступ по адресу провайдера без дополнительного решения недоступен.

Сохраните ссылку и конфигурацию до закрытия окна: панель не сохраняет сгенерированный ключ. **«Другой секрет»** меняет только текст будущей установки. Для установленного прокси используйте показанную команду диагностики; после установки проверьте сообщения и медиа в Telegram.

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
| Обновить программу | [Обновление](PACKAGE-UPDATES.md) |
| Разобраться с проблемой | [Диагностика](DIAGNOSTICS.md) · [DPI Detector](DPI-DETECTOR.md) |
| Проверить совместимость | [ASUS / Entware](COMPATIBILITY.md) · [Keenetic и Netcraze](COMPATIBILITY.md#keenetic) · [OpenWrt](OPENWRT.md) |
| Поделиться результатом | [Помощь проекту](CONTRIBUTING.md) |

[English](README.en.md)
