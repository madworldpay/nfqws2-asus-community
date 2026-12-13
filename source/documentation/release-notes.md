# NFQWS2 Community · Build 128

## Установка и обновление одной командой

Вставьте блок целиком в SSH-консоль роутера. Установщик выбирает и проверяет пакет для ASUS с Entware, OpenWrt, Keenetic или Netcraze. Для ASUS, Keenetic и Netcraze сначала подготовьте Entware.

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

## Что изменилось

- **Панель.** На компьютере сохранено прежнее расположение элементов панели из Build 127. На телефоне боковое меню оставляет больше места для настроек. Поддержать проект теперь можно через CloudTips в меню поддержки.
- **Импорт стратегий.** Готовая стратегия применяется одной кнопкой, а сохранённые поиск и позиция помогают продолжить выбор с того же места. Панель отдельно сообщает о сохранении настроек и перезапуске службы, чтобы было понятно, когда можно проверять результат. Свои файлы можно загрузить в этом же окне. На Keenetic и Netcraze исправлен импорт 31 стратегии Community, чтобы эти карточки можно было применить прямо из каталога.
- **SmartDNS.** При применении стратегии сохраняется выбранный профиль DNS. На ASUS и OpenWrt, где DNS настроен через панель, после трёх ошибок проверки возвращается прежний DNS, чтобы роутер снова мог получать адреса сайтов. На ASUS исправлено восстановление после перезагрузки, обновления и прерванного удаления. Резервные копии SmartDNS сохраняются для восстановления настроек.
- **Обновление и возврат версии.** Панель показывает, прошла ли установка и сохранились ли настройки. На ASUS при наличии сохранённой копии можно вернуться к предыдущей версии через панель. На ASUS AArch64 можно отдельно сменить версию NFQWS2 или SmartDNS, если требуется изменить только одну программу. На ASUS исправлены две причины сбоев обновления MTProto: старая версия Entware могла не поддерживать нужную функцию, а в некоторых прошивках недоступны сетевые пространства имён. Порт, ключ и настройки сохраняются, поэтому действующие ссылки подключения остаются прежними.
- **Проверка роутера.** На одном экране видны состояние NFQWS2 и SmartDNS, нагрузка и время проверки. Так проще увидеть, какие службы работают и насколько свежи данные.
- **Проверка адресов.** Ping запускается и в версиях BusyBox, которые принимают интервал только в целых секундах.
- **Пакеты для роутеров.** OpenWrt 25.12 получает SmartDNS 48.5-r1 на десяти архитектурах, а OpenWrt 24.10 использует 1.2023.43-r1. Для Keenetic и Netcraze обновлена служба. Установщик выбирает совместимый пакет, чтобы его было проще установить на конкретный роутер.
- **Entware на Keenetic и Netcraze.** Для установки используйте внешний USB-накопитель с ext4. При штатном обновлении подходит текущая флешка. Если установщик сообщает о неподходящих правах системных каталогов, для переноса нужна отдельная флешка с ext4. Сохраните старую для возврата. [Инструкция для Keenetic и Netcraze](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/INSTALL.md#keenetic).

## Стратегии в каталоге

В комплекте 254 стратегии и 683 отдельных правила. По сравнению с Build 114 добавлено 7 стратегий Zemidala, обновлено 0, удалено 0. Новые стратегии входят в пакет, поэтому их можно выбрать даже при недоступном GitHub. Спасибо Zemidala за стратегии!

## Другие способы установить или обновить

- [Обновление с Build 114 штатной кнопкой панели](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/PACKAGE-UPDATES.md#panel-update). На Keenetic и Netcraze сначала подготовьте подписанные пакеты по инструкции.
- [Ручная установка пакета](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/PACKAGE-UPDATES.md#manual-install).
- [Передача пакета через SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/PACKAGE-UPDATES.md#scp).
- [Выбор пакета для роутера](https://github.com/madworldpay/nfqws2-asus-community/blob/build128/DOWNLOADS.md).

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
