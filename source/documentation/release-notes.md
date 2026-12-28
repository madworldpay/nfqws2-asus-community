# NFQWS2 COMMUNITY · Build 158

[Инструкция на русском](https://github.com/madworldpay/nfqws2-asus-community/blob/main/CANDIDATE.md) · [English guide](https://github.com/madworldpay/nfqws2-asus-community/blob/main/CANDIDATE.en.md) · [Актуальные снимки 158](https://github.com/madworldpay/nfqws2-asus-community/blob/main/SCREENSHOTS.md#build158)

**Перед переходом с 156** сохраните настройки. Если панель требует общий режим, [переключите его по запросу старой версии](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PACKAGE-UPDATES.md#device-mode). Кнопку обновления проверили с публичной версии 156 на четырёх роутерах. На Extra после тайм-аута откройте панель заново и проверьте версию перед повторной попыткой. Для OpenWrt проверили APK в изолированной среде ARM64. [Подробности проверки](https://github.com/madworldpay/nfqws2-asus-community/blob/main/CANDIDATE.md#checks).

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

- [Восстановление правил на Keenetic и Netcraze](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#keenetic-rule-recovery)
- [Сохранение профилей устройств при обновлении](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#devices)
- [Как узнать, что мешает импорту](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#profile-import)
- [Что входит в экспорт](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#export)
- [Проверка файлов OpenWrt перед обновлением](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#openwrt)
- [Установка MTProto на Entware](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#mtproto)
- [Вход и отключение пароля](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#access)
- [Настройка SmartDNS](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#dns)
- [Повторная подготовка ARK с резервной копией](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#ark-check)
- [Как скопировать код ошибки для поддержки](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#diagnostics)
- [Изменения в каталоге](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#catalog)

В «Импорте» оставили одну [стратегию Дом.ру v2](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PRESETS.md#стратегии-по-провайдерам), обновили правила для YouTube и Instagram. Теперь в списке 254 стратегии. По сравнению с Build 156 у nfqws2-asus-community добавлено 0, обновлено 1, убрано 1. У остальных авторов изменений нет.

## Способы обновления

- [Обновить через панель](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PACKAGE-UPDATES.md#panel-update)
- [Установить вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PACKAGE-UPDATES.md#manual-install)
- [Передать через SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/PACKAGE-UPDATES.md#scp)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
