# NFQWS2 COMMUNITY · Build 163

[English](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/source/documentation/release-notes.en.md)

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

[Оценка сборки](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/BUILD163.md#feedback) · Обе оценки работают и в панели без пароля. К сообщению о проблеме можно добавить комментарий. Исправлена ошибка 503 при отправке оценки на ASUS со штатной ссылкой /opt.


## Что исправили

[Ход обновления](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/BUILD163.md#updates) · Если панель временно недоступна, окно сохраняет последний подтверждённый этап и показывает время ожидания. При переходе с 162 действует старое окно. Если оно остановилось на 57 %, не запускайте установку повторно.

[Обновление DPI Detector](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/BUILD163.md#detector) · Для установленной через панель alpha.21 появится кнопка «Обновить DPI Detector». Перед заменой панель проверит файл и запуск alpha.22. При обрыве скачивания прежняя версия останется на месте.

[Каталог](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/BUILD163.md#catalog) · 254 стратегии и 628 отдельных правил. По сравнению с Build 162 у каждого автора добавлено 0, обновлено 0.

## Способы обновления

- [Обновить через панель](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/PACKAGE-UPDATES.md#panel-update)
- [Установить вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/PACKAGE-UPDATES.md#manual-install)
- [Передать через SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build163/PACKAGE-UPDATES.md#scp)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
