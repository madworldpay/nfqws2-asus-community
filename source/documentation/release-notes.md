# NFQWS2 COMMUNITY · Build 150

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

- **Подбор стратегий (бета, ASUS AArch64).** Панель сравнивает готовые варианты или составляет новые. Откройте «Подбор стратегий», выберите нужные сайты, запустите проверку и дождитесь результата. Вы сами выбираете и сохраняете подходящий вариант.
- **Оркестратор (бета, ASUS AArch64).** При повторных сбоях пробует другие стратегии для выбранного сайта и запоминает удачный вариант. Откройте «Оркестратор», выберите сайты и нажмите «Запустить». Кнопка «Остановить» возвращает основные настройки.
- **SmartDNS.** Можно создать группу сайтов, проверить DNS-серверы и добавить резервный. На поддерживаемых роутерах SmartDNS передаёт адреса сайтов в NFQWS2 и автоматически обновляет их. Настройте это во вкладке SmartDNS.
- **Перенос стратегий.** «Экспорт в файл» сохраняет действующую стратегию вместе со списками, исключениями адресов и нужными файлами. Импортируйте этот JSON на другом роутере. SmartDNS переносится по желанию.
- **Багфиксы.** Исправлены запуск NFQWS2, обновления, диагностика и работа на разных прошивках. Для RT-AC87U с Merlin 384.13_10 используется пакет ASUS ARMv7.

В каталоге 255 стратегий. После Build 130 новых и обновлённых стратегий нет (0 у всех авторов).

С наступающим Новым годом! Спасибо всем, кто пользуется проектом, тестирует его и помогает сообществу.

[Подбор и оркестратор](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/docs/LOCAL-STRATEGY-PICKER.md) · [Инструкция SmartDNS](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/SMARTDNS.md)

## Как обновиться

- [Через кнопку панели](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/PACKAGE-UPDATES.md#panel-update)
- [Вручную](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/PACKAGE-UPDATES.md#manual-install)
- [Передать пакет по SCP или WinSCP](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/PACKAGE-UPDATES.md#scp)
- [Выбрать файл для своего роутера](https://github.com/madworldpay/nfqws2-asus-community/blob/build150/DOWNLOADS.md)

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)
