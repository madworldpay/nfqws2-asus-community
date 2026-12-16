# Патч поставщика для zapret2

Для Build 129 используется [zapret2 1.0.9](https://github.com/bol-van/zapret2/tree/7ed891086e276c9b749825d4d4b4d4e23180a593).
Поставщик [nfqws2-keenetic 1.5.4](https://github.com/nfqws/nfqws2-keenetic/tree/c879bccdbed30c9f482dda4d625c63bd8018961c)
применяет [один патч](https://github.com/nfqws/nfqws2-keenetic/blob/c879bccdbed30c9f482dda4d625c63bd8018961c/patches/001-tls-reasm-fastpath.patch).

В каталоге хранится точная копия `001-tls-reasm-fastpath.patch`.
Её SHA-256 равен `30068d09a7a73b91288c56b54f9c6338db6a6fd42ab5b1225d4c58bbb76a0925`. При проверке этот файл
применяется к чистым исходникам зафиксированной версии с нулевым допуском.
Поставляемые двоичные файлы уже включают правку.

Версия, коммиты и контрольные суммы записаны в [манифесте движка](../engine-release.json).
При смене версии заново сверьте исходники, набор патчей, исполняемые файлы и библиотеки Lua.
