# NFQWS2 COMMUNITY · Build 156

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

- [Проверка YouTube](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/docs/LOCAL-STRATEGY-PICKER.md#youtube-check) — Проверяются API и сервер видео. Это помогает точнее выбирать стратегии для воспроизведения.
- [Два прогона по умолчанию](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/docs/LOCAL-STRATEGY-PICKER.md#search-runs) — Второй развивает удачные варианты первого и экономит время на повторном поиске.
- [Стабильность подбора](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/docs/LOCAL-STRATEGY-PICKER.md#picker-continuity) — Подбор переживает краткий сбой панели, сохраняя начатую работу.
- [Оркестратор и видео](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/docs/LOCAL-STRATEGY-PICKER.md#media-delivery) — На совместимых роутерах учёт видеоданных помогает избегать преждевременной смены стратегии.
- [Обновление OpenWrt](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.md#openwrt-153-update) — Исправлена блокировка обновления Build 153, переход на новые версии стал надёжнее.
- [Обновление Keenetic и Netcraze](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.md#keenetic-153-to-156) — Исправлены подготовка пакетов и запуск оркестратора. Упрощён переход со старой версии.
- Багфиксы.

В каталоге 255 стратегий. После Build 153 добавлено 0, обновлено 0 по всем авторам.

## Как обновиться

- [Через кнопку панели](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.md#panel-update)
- [Вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.md#manual-install)
- [Передать пакет по SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/PACKAGE-UPDATES.md#scp)
- [Выбрать файл для своего роутера](https://github.com/madworldpay/nfqws2-asus-community/blob/build156/DOWNLOADS.md)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
