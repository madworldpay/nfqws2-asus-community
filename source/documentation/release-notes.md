# NFQWS2 COMMUNITY · Build 164

[English](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/source/documentation/release-notes.en.md)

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

## Что нового в Build 164

[Режим стратегии](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.md#updates) Автоподбор сохраняет выбранный режим. Панель показывает действующий режим после смены стратегии.

[Импорт без дублей](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.md#import) При импорте панель убирает повторные ссылки на один файл с одинаковым назначением внутри правила.

[ASUS RT-AX86U Pro](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.md#asus) Исправили распознавание модели, проверку DNS со Stubby и проверку прав техканала на прошивке с разделом только для чтения.

[Профили автоподбора](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.md#profiles) Если сетевой каталог устарел или недоступен, панель использует встроенные профили.

[DPI Detector](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.md#detector) Сохранённые отчёты доступны и в небольшом окне браузера.

[Каталог](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.md#catalog) 254 готовые стратегии. С Build 163 новых нет, обновлены 2 у zapretdiscordyoutube/magisk-zapret2. У остальных авторов 0 новых и 0 обновлений. Отдельно 679 правил, из них 51 новое.

Если используете одну из двух игровых стратегий, сохраните свои правки и [повторите импорт](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/BUILD164.md#catalog).

## Способы обновления

- [Обновить через панель](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/PACKAGE-UPDATES.md#panel-update)
- [Установить вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/PACKAGE-UPDATES.md#manual-install)
- [Передать через SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build164/PACKAGE-UPDATES.md#scp)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
