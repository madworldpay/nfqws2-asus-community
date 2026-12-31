# NFQWS2 COMMUNITY · Build 162

[English](https://github.com/madworldpay/nfqws2-asus-community/blob/main/source/documentation/release-notes.en.md)

## Установка и обновление одной командой по SSH

Вставьте весь блок в SSH-консоль роутера. Для ASUS, Keenetic и Netcraze сначала установите Entware. Для Keenetic и Netcraze используйте внешний USB-накопитель с ext4 и включите в родной админке OPKG «Модули ядра подсистемы Netfilter». Для OpenWrt установщик выберет пакет под прошивку.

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

**ASUS · На экране осталось 57%?** При замене файлов панель NFQWS2 временно отключается. Подождите несколько минут. Не перезагружайте роутер и не запускайте установку повторно. Если панель уже открывается, но виден старый экран, обновите страницу без кэша или очистите кэш браузера. Проверьте номер сборки и результат последней операции. [Пошаговая инструкция](https://github.com/madworldpay/nfqws2-asus-community/blob/main/PACKAGE-UPDATES.md#panel-reconnect)

## Что исправили

- **[Профили устройств на ASUS](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.md#profiles)**<br>
  После обновления правил сети группа оставалась видна, но её стратегия могла перестать работать. При запуске или очередной проверке NFQWS2 восстанавливает свои правила, если остались пустые цепочки без ссылок. Занятые и неизвестные цепочки служба не трогает.

- **[SmartDNS на ASUS](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.md#smartdns)**<br>
  После перезагрузки SmartDNS мог не запуститься из-за лишних прав на запись. Для подтверждённого профиля панель проверяет владельца файла и сверяет содержимое с резервной копией. Если всё совпадает, она сохраняет копию, убирает лишние права и снова проверяет DNS.

- **[Запуск профиля на ASUS и OpenWrt](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.md#selection)**<br>
  Если при запуске заменили активный пресет, движок заново проверит его. Повреждённый пресет не запустится. Если вы выбирали новый пресет, откройте его заново и подтвердите актуальную версию.

- **[Обновление по SSH](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.md#updates)**<br>
  Если подготовка занимала больше 15 секунд, открытая панель могла ошибочно сообщить об обрыве. Теперь она проверяет, работает ли установщик. Запускать команду повторно не нужно.

- **[Каталог](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/BUILD162.md#catalog)**<br>
  254 стратегии и 628 отдельных правил. По сравнению с Build 161 у каждого автора 0 добавленных и 0 обновлённых стратегий. Повторный импорт не нужен.

## Способы обновления

- [Обновить через панель](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/PACKAGE-UPDATES.md#panel-update)
- [Установить вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/PACKAGE-UPDATES.md#manual-install)
- [Передать через SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build162/PACKAGE-UPDATES.md#scp)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
