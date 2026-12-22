# Media observer build inputs

The optional conntrack observer's application source is in `../../project/asus/orchestrator-media/`. Its executable hashes, compiler versions and flags are in `bin/manifest.json` below that directory.

## AArch64 and MIPS

The executables use Go 1.27.5, with the standard library only. The Go source is available from the [go1.27.5 tree](https://go.googlesource.com/go/+/refs/tags/go1.27.5). The copy of the Go license and patent grant from the build compiler is included in `GO-LICENSE` and `GO-PATENTS`.

## ARMv7, including Merlin Linux 2.6.36

The ARMv7 implementation is C. It was built with GCC 4.5.3 from the publicly available [Merlin 384.13_10 source tree](https://github.com/RMerl/asuswrt-merlin.ng/tree/384.13_10), commit `26e1f3f17a2f29ba7cb9013c67142f8a8c8adfd7`, using the `brcm-arm-sdk/hndtools-arm-linux-2.6.36-uclibc-4.5.3` toolchain. The static runtime library supplied by that SDK identifies itself as uClibc 0.9.32.1. The upstream library release is included in `../../sources/uClibc-0.9.32.1.tar.xz` and its LGPL license in `UCLIBC-COPYING.LIB`. The SDK's library configuration is included in `uClibc_config.h`.

The full application source is available under `../../project/asus/orchestrator-media/legacy-observer.c`. The supplied ARM relocatable object `legacy-observer.o` can be linked with a compatible library using the selected ARM compiler, including a locally rebuilt version of the library.

From this directory, the original SDK can reproduce the shipped binary:

```sh
arm-linux-gcc -static -s legacy-observer.o -o armv7-observer -lrt
```

This relink command was verified byte-for-byte against the shipped executable.

| File | SHA-256 |
| --- | --- |
| `legacy-observer.c` | `b952fdd9d088735c708300be5083e095f5744382f6ec3829aa26da09620f9319` |
| `legacy-observer.o` | `85257e98bf98b0ded66d62762441249360588615e74f2c1d75b8e3b377db9423` |
| `armv7-observer` | `96b8a7791cbfecbaadce4dcc31bd90bb924d47f607d47713344d7a73c9ced19b` |
| `uClibc-0.9.32.1.tar.xz` | `42b61e894292023c06ae2da72cb59233da0ad13f970bd17f3fa08b54e9b3982c` |
| SDK `uClibc_config.h` | `d702a908bdb488b4f268f1a4d79ee5e58baad1b93f54b045b7e9939f9c50ff5c` |
