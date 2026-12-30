# Совместимая сборка DPI Detector для старого ARM

Это DPI Detector v5.0.0-alpha.22 из неизменённых исходников
[commit 92b83fd2e326bc4bc3c1e7532410dcc906073eff](https://github.com/Runnin4ik/dpi-detector/tree/92b83fd2e326bc4bc3c1e7532410dcc906073eff).
Алгоритмы и оригинальное меню сохранены. ARMv5TE и C-код для ARM926EJ-S
используют soft-float и не требуют VFP. Официальный ARMv7-файл на испытанном
RT-AC87U завершался с SIGILL.

Файл `dpi-detector-armv5te`: 4158232 байт, SHA256
`57ca2faa60951b562041e5d38e852b34384e39cf76cf92282cd17cd4172c8712`.
Лицензия MIT и авторство оригинала сохранены в `support/dpi-detector-MIT.txt`.
В ARM-IPK файл хранится как данные с режимом 0644. Исполняемая копия создаётся
только установкой по согласию. Для основного ABI `armv7-2.6` выбирается этот
файл, для `armv7-3.2` и `aarch64-3.10` — официальные скачиваемые файлы.
При установке alpha.22 поверх проверенной alpha.21 прежний файл и его маркер остаются для отката панели. Запуск из новой панели требует проверки alpha.22. Неизвестные контрольные суммы не дают права на запуск.

## Воспроизведение

Использованы Linux x86_64, Rust 1.101.0 с target `armv5te-unknown-linux-musleabi`
и Zig 0.13.0. Подготовьте чистый checkout указанного commit, локальные Cargo
dependencies по его Cargo.lock, toolchain Rust с установленным target и Zig.
Скрипт не скачивает зависимости и собирает `--offline --locked`.

```sh
python3 asus/dpi/legacy/build.py \
  --source /path/to/dpi-detector-source \
  --cargo-home /path/to/cargo-cache \
  --rustup-home /path/to/rustup \
  --zig /path/to/zig-0.13.0/zig \
  --target-dir /path/to/dpi-build \
  --output /path/to/dpi-detector-armv5te
```

Пути исходников и инструментов заменяются стабильными префиксами в бинарнике.
При несовпадении закреплённого SHA256 результат не сохраняется. Использованный
при проверке архив исходников имел SHA256
`32f137367183150c0603d1ebe187d341226015dbec88d1a0a673b83370380dbd`.
Все 365 файлов исходного дерева сверены с закреплённым коммитом. Две независимые сборки в чистых каталогах дали один и тот же SHA256.
