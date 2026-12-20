# NFQWS2 COMMUNITY · Build 151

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

- **Подбор стратегий (бета).** Во всех пяти пакетах панель теперь может сравнивать готовые стратегии и создавать новую. Установите DPI Detector, откройте «Подбор стратегий», выберите нужные сайты и запустите проверку. После проверки можно сохранить или применить подходящий вариант.
- **Оркестратор (бета).** Теперь доступен во всех пяти пакетах. Выберите сайты и запустите оркестратор. Он продолжит работать в фоне, при сбоях пробуя другие готовые стратегии. Нажмите «Остановить», чтобы вернуть основную стратегию.
- **Багфиксы.** Адаптированы обе функции для ASUS ARMv7, OpenWrt, Keenetic и Netcraze. Исправлен запуск оркестратора на медленных ASUS и после обновления со старой версии на Keenetic и Netcraze. Исправлена установка DPI Detector на старых ASUS ARMv7.

В каталоге 255 стратегий. После Build 150 добавлено 0, обновлено 0 (по всем авторам).

[Подбор и оркестратор](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/docs/LOCAL-STRATEGY-PICKER.md)

## Как обновиться

- [Через кнопку панели](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/PACKAGE-UPDATES.md#panel-update)
- [Вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/PACKAGE-UPDATES.md#manual-install)
- [Передать пакет по SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/PACKAGE-UPDATES.md#scp)
- [Выбрать файл для своего роутера](https://github.com/madworldpay/nfqws2-asus-community/blob/build151/DOWNLOADS.md)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
