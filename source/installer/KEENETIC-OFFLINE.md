# Ручное обновление Keenetic и Netcraze

В архиве находятся панель `@PANEL@`, ядро `@CORE@` и подписанная пара отката. Исходная установка должна содержать панель `@PREVIOUS_PANEL@`, ядро `@PREVIOUS_CORE@` и рабочие зависимости Entware. Архитектуру `aarch64-3.10`, `mips-3.4` или `mipsel-3.4` установщик определит сам.

Сверьте SHA‑256 архива с `SHA256SUMS` на странице выпуска. Перенесите архив через SCP или WinSCP в `/opt/tmp`. В SSH Entware от имени root распакуйте архив в новый закрытый каталог и перейдите в созданную архивом папку:

```sh
work=$(mktemp -d /opt/tmp/nfqws-keenetic-offline.XXXXXXXX) || exit 1
tar -xzf /opt/tmp/nfqws2-keenetic-netcraze-build@BUILD@-offline.tar.gz -C "$work" || exit 1
cd "$work/nfqws2-keenetic-netcraze-build@BUILD@-offline" || exit 1
sh ./keenetic-offline-install.sh
```

Установка выполняется без Интернета. Установщик проверяет подписи и текущие версии, сохраняет настройки и восстанавливает прежнее состояние службы. При ошибке используется приложенная пара отката. Если соединение SSH прервётся, запустите ту же команду из распакованной папки, чтобы получить состояние операции. Результат отображается в консоли.

# Manual Keenetic and Netcraze update

The archive contains panel `@PANEL@`, core package `@CORE@` and the signed rollback pair. The starting installation must have panel `@PREVIOUS_PANEL@`, core package `@PREVIOUS_CORE@` and working Entware dependencies. The installer selects `aarch64-3.10`, `mips-3.4` or `mipsel-3.4` automatically.

Verify the archive against the release's `SHA256SUMS`. Transfer it to `/opt/tmp` with SCP or WinSCP. Over Entware SSH as root, run the commands above to extract it into a new private directory and start the update from the directory created by the archive.

The installer works offline. It verifies the signatures and installed versions, saves your settings and restores the previous service state. If the update fails, it uses the included rollback pair. If SSH disconnects, run the same command from the extracted directory to check the operation. The console reports the outcome.
