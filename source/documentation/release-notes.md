# NFQWS2 COMMUNITY · Build 160

[English](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/source/documentation/release-notes.en.md)

## Установка и обновление одной командой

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

## Что нового

**Build 160 · 254 стратегии и 628 отдельных правил.**

[С 20 октября по 30 декабря](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.md#overview) выпустили пакеты для пяти платформ, добавили подбор стратегий на роутере и диагностику DNS. В 2027 году расширим каталог.

- [Проверка видео](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.md#playback) — за две минуты покажет паузы и возобновления передачи на выбранное устройство.
- [Оценка сборки](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.md#feedback) — можно оценить версию или сообщить о проблеме.
- [Фрэнк и ёлка](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.md#sidebar) — гирлянда горит при работающей службе, звезда сообщает об обновлении.
- [DPI Detector 5.0.0-alpha.22](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/BUILD160.md#detector) — повторяет DNS-запрос при потере первого ответа.

Каталог с Build 159 без изменений. У каждого автора 0 добавлений и 0 обновлений. Удалений нет.

## Способы обновления

- [Обновить через панель](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/PACKAGE-UPDATES.md#panel-update)
- [Установить вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/PACKAGE-UPDATES.md#manual-install)
- [Передать через SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build160/PACKAGE-UPDATES.md#scp)

[Новогоднее обращение автора к сообществу](https://t.me/nfqws2AsusCommunityChat/4/1940)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
