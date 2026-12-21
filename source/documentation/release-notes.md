# NFQWS2 COMMUNITY · Build 152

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

- **Багфиксы.** Исправлено отображение текущего DNS SmartDNS при активном профиле, в том числе после смены порта. Генератор корректно завершает долгий возврат исходной стратегии при отмене.

В каталоге 255 стратегий. После Build 151 добавлено 0, обновлено 0 (по всем авторам).

## Как обновиться

- [Через кнопку панели](https://github.com/madworldpay/nfqws2-asus-community/blob/build152/PACKAGE-UPDATES.md#panel-update)
- [Вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build152/PACKAGE-UPDATES.md#manual-install)
- [Передать пакет по SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build152/PACKAGE-UPDATES.md#scp)
- [Выбрать файл для своего роутера](https://github.com/madworldpay/nfqws2-asus-community/blob/build152/DOWNLOADS.md)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
