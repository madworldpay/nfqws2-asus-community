# NFQWS2 COMMUNITY · Build 153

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

- [Активная стратегия в шапке](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.md#active-strategy) — нажмите на название, чтобы найти её в импорте или сохранить в файл.
- [Общая навигация](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.md#navigation) — вкладки и верхние кнопки доступны при работе с инструментами.
- [Резервный VPN](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.md#reserve-vpn) — использование существующего подключения для подтверждённо недоступных адресов сайтов.
- [Автопроверка стратегии](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.md#automatic-check) — настраиваемый период, по умолчанию 30 дней.
- [Автоматическое применение улучшений](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.md#auto-apply) — по желанию, с проверкой и возвратом при ухудшении.
- [Ростелеком · Дальний Восток](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/docs/STRATEGY-AUTOMATION.md#catalog-update) — обновлена стратегия провайдера.
- Багфиксы.

В каталоге 255 стратегий. После Build 152 добавлено 0, обновлено 1 (автор `nfqws2-asus-community`).

## Как обновиться

- [Через кнопку панели](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/PACKAGE-UPDATES.md#panel-update)
- [Вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/PACKAGE-UPDATES.md#manual-install)
- [Передать пакет по SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/PACKAGE-UPDATES.md#scp)
- [Выбрать файл для своего роутера](https://github.com/madworldpay/nfqws2-asus-community/blob/build153/DOWNLOADS.md)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
