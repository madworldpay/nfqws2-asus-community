# Изменения

[Чат сообщества в Telegram](https://t.me/nfqws2AsusCommunityChat)

<a id="build161"></a>

## Build 161 · Окно обновления

[Выпуск и файлы](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build161) · [Что изменилось](BUILD161.md#overview) · [Как обновиться](PACKAGE-UPDATES.md#panel-update) · [English](BUILD161.en.md#overview)

- [Проверка обновлений](BUILD161.md#updates) больше не сдвигает окно и сохраняет введённый отзыв, пока панель ищет новую версию.
- В [инструкциях](BUILD161.md#guides) уточнили выбор пакета, первый вход и возврат к прежней сборке.
- В [каталоге](BUILD161.md#catalog) 254 стратегии и 628 отдельных правил. По сравнению со 160 у каждого автора 0 добавлений и 0 изменений.

<a id="build160"></a>

## Build 160 · 254 стратегии и 628 отдельных правил

[Выпуск и файлы](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build160) · [Итоги с 20 октября по 30 декабря](BUILD160.md#overview) · [Проверки](CANDIDATE.md#checks) · [English](BUILD160.en.md#overview)

- [Проверка видео по устройству](BUILD160.md#playback) показывает паузы и возобновления передачи за две минуты.
- [Отзыв об установленной сборке](BUILD160.md#feedback) можно отправить прямо в окне обновления.
- [DPI Detector 5.0.0-alpha.22](BUILD160.md#detector) повторяет запрос DNS после потери первого ответа.
- [Гирлянда и звезда](BUILD160.md#sidebar) показывают состояние службы и доступность обновления.

В каталоге 254 стратегии и отдельно 628 правил. С Build 159 у каждого автора 0 добавленных и 0 обновлённых стратегий. Удалений нет.

<a id="build159"></a>

## Build 159

[Выпуск и файлы](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build159) · [Что проверили](https://github.com/madworldpay/nfqws2-asus-community/blob/build159/CANDIDATE.md#checks) · [English](BUILD159.en.md)

- [Как обновить ASUS после прерванной настройки SmartDNS](SMARTDNS.md#dns-recovery)
- [Где используется файл профиля](IMPORT.md#profile-files)
- [Как установщик проверяет веб-пакет 3.1.5 на Keenetic и Netcraze](UPSTREAM.md#entware-web)

В каталоге 254 стратегии. По сравнению с Build 158 у каждого автора добавлено 0, обновлено 0, удалено 0.

<a id="build158"></a>

## Build 158

[Выпуск и файлы](https://github.com/madworldpay/nfqws2-asus-community/releases/tag/build158) · [Переход с 156](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md#from-156) · [Возможности Build 158](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.md) · [English](https://github.com/madworldpay/nfqws2-asus-community/blob/build158/CANDIDATE.en.md)

- [Восстановление правил на Keenetic и Netcraze](CANDIDATE.md#keenetic-rule-recovery)
- [Сохранение профилей устройств при обновлении](CANDIDATE.md#devices)
- [Как узнать, что мешает импорту](CANDIDATE.md#profile-import)
- [Что входит в экспорт](CANDIDATE.md#export)
- [Проверка файлов OpenWrt перед обновлением](CANDIDATE.md#openwrt)
- [Установка MTProto на Entware](CANDIDATE.md#mtproto)
- [Вход и отключение пароля](CANDIDATE.md#access)
- [Настройка SmartDNS](CANDIDATE.md#dns)
- [Повторная подготовка ARK с резервной копией](CANDIDATE.md#ark-check)
- [Как скопировать код ошибки для поддержки](CANDIDATE.md#diagnostics)
- [Изменения в каталоге](CANDIDATE.md#catalog)

<a id="build156"></a>

## Build 156

- [Проверка YouTube](docs/LOCAL-STRATEGY-PICKER.md#youtube-check) — Проверяются API и сервер видео. Это помогает точнее выбирать стратегии для воспроизведения.
- [Два прогона по умолчанию](docs/LOCAL-STRATEGY-PICKER.md#search-runs) — Второй развивает удачные варианты первого и экономит время на повторном поиске.
- [Стабильность подбора](docs/LOCAL-STRATEGY-PICKER.md#picker-continuity) — Подбор переживает краткий сбой панели, сохраняя начатую работу.
- [Оркестратор и видео](docs/LOCAL-STRATEGY-PICKER.md#media-delivery) — На совместимых роутерах учёт видеоданных помогает избегать преждевременной смены стратегии.
- [Обновление OpenWrt](PACKAGE-UPDATES.md#openwrt-153-update) — Исправлена блокировка обновления Build 153, переход на новые версии стал надёжнее.
- [Обновление Keenetic и Netcraze](PACKAGE-UPDATES.md#keenetic-153-to-156) — Исправлены подготовка пакетов и запуск оркестратора. Упрощён переход со старой версии.
- Багфиксы.
- В каталоге 255 стратегий. После Build 153 добавлено 0, обновлено 0 по всем авторам.

<a id="build153"></a>

## Build 153

- [Активная стратегия в шапке](docs/STRATEGY-AUTOMATION.md#active-strategy) — нажмите на название, чтобы найти её в импорте или сохранить в файл.
- [Общая навигация](docs/STRATEGY-AUTOMATION.md#navigation) — вкладки и верхние кнопки доступны при работе с инструментами.
- [Резервный VPN](docs/STRATEGY-AUTOMATION.md#reserve-vpn) — использование существующего подключения для подтверждённо недоступных адресов сайтов.
- [Автопроверка стратегии](docs/STRATEGY-AUTOMATION.md#automatic-check) — настраиваемый период, по умолчанию 30 дней.
- [Автоматическое применение улучшений](docs/STRATEGY-AUTOMATION.md#auto-apply) — по желанию, с проверкой и возвратом при ухудшении.
- [Ростелеком · Дальний Восток](docs/STRATEGY-AUTOMATION.md#catalog-update) — обновлена стратегия провайдера.
- Багфиксы.
- В каталоге 255 стратегий. После Build 152 добавлено 0, обновлено 1 (автор `nfqws2-asus-community`).

<a id="build152"></a>

## Build 152

- Багфиксы. Исправлено отображение текущего DNS SmartDNS при активном профиле, в том числе после смены порта.
- Исправлено завершение генератора на медленных роутерах. После отмены восстанавливается исходная стратегия.
- В каталоге 255 стратегий. Добавлено 0, обновлено 0 по всем авторам.

<a id="build151"></a>

## Build 151

- Подбор стратегий и оркестратор (бета) доступны во всех пяти пакетах выпуска.
- Адаптированы обе функции для ASUS ARMv7, OpenWrt, Keenetic и Netcraze.
- Исправлен запуск оркестратора на Keenetic и Netcraze после обновления со старой версии.
- Исправлен запуск оркестратора при закрытых системных каталогах Entware.
- Оркестратор дожидается запуска службы на медленных роутерах ASUS.
- Исправлена установка DPI Detector на старых ASUS ARMv7.
- В каталоге 255 стратегий. Добавлено 0, обновлено 0 по всем авторам.

<a id="build150"></a>

## Build 150

- Подбор стратегий на ASUS AArch64: сравнение готовых вариантов, поиск новых сочетаний и сохранение результата.
- Оркестратор на ASUS AArch64: после повторных сбоев пробует другие цепочки и запоминает удачные для сайта. Обе функции в бета-версии.
- SmartDNS: отдельные группы сайтов, проверка DNS-серверов, резервные серверы и автоматическая передача адресов группе NFQWS2. Старые адреса исчезают автоматически.
- Импорт и экспорт: исправлено сохранение явных IP-исключений и перенос стратегии между платформами.
- Улучшения запуска и обновления на ASUS, Keenetic, Netcraze и OpenWrt. Для RT-AC87U с Merlin 384.13_10 включена поддержка нужной очереди пакетов.
- В каталоге 255 стратегий. Добавлено 0, обновлено 0 по всем авторам.

С наступающим Новым годом! Спасибо за поддержку проекта и помощь сообществу.
