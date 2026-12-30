# Локальная диагностика SNI для ASUS AArch64

Основной DPI Detector остаётся официальным. Вспомогательный файл нужен только для локального подбора. В группе 4 он добавляет к счётчикам не более 24 пар ASN и имени из уже полученного результата. Служебная метка без SNI пропускается. Имена не включаются в очищенный отчёт. Исходный код и лицензия MIT приведены в [описании зависимости](../../../UPSTREAM.md).

## Как воспроизвести

Возьмите чистое дерево [DPI Detector alpha.22](https://github.com/Runnin4ik/dpi-detector/tree/92b83fd2e326bc4bc3c1e7532410dcc906073eff), Rust 1.101.0 с целью `aarch64-unknown-linux-musl`, Zig 0.13.0 и локальные зависимости по Cargo.lock. Патч затрагивает только сериализацию результата и её заполнение. Для окончательной компоновки используется rust-lld.

```sh
patch --fuzz=0 -p1 -d /path/to/clean-tree < asus/dpi/sni/sni.patch
python3 asus/dpi/sni/build.py --source /path/to/clean-tree \
  --cargo-home /path/to/cargo-cache --rustup-home /path/to/rustup \
  --zig /path/to/zig-0.13.0/zig --target-dir /path/to/build \
  --output /path/to/dpi-detector-arm64-sni
```

Сборка работает без сети. Скрипт проверяет SHA256 до сохранения файла. Размер 4 379 888 байт, SHA256 `f0bb6c1d0aa80c4ffb28e3e605ee7737909282fe2f9777c25d6bc3a15779d793`.
