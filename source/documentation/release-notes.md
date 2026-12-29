# NFQWS2 COMMUNITY · Build 159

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

- [Как обновить ASUS после прерванной настройки SmartDNS](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/SMARTDNS.md#dns-recovery)
- [Где используется файл профиля](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/IMPORT.md#profile-files)
- [Как установщик проверяет веб-пакет 3.1.5 на Keenetic и Netcraze](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/UPSTREAM.md#entware-web)

В каталоге 254 стратегии. По сравнению с Build 158 у каждого автора добавлено 0, обновлено 0, удалено 0.

[Результаты проверки](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/CANDIDATE.md#checks)

## Способы обновления

- [Обновить через панель](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/PACKAGE-UPDATES.md#panel-update)
- [Установить вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/PACKAGE-UPDATES.md#manual-install)
- [Передать через SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/PACKAGE-UPDATES.md#scp)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
