# MTProto dependency selection

Verified on 2026-12-01 for the next Community candidate. Native and Docker
installations have independent immutable inputs. Updating the panel prepares
the new installer; an existing proxy is updated through its own Update action.

## Native Linux and Entware

- Upstream: [Flowseal tg-ws-proxy v1.12.0](https://github.com/Flowseal/tg-ws-proxy/releases/tag/v1.12.0).
- Source commit: `3fc8b9ee984fc36f52d59b2323735dc8d681864d`.
- [Exact source archive](https://codeload.github.com/Flowseal/tg-ws-proxy/tar.gz/3fc8b9ee984fc36f52d59b2323735dc8d681864d).
- Downloaded archive SHA-256: `4816eae1880ea9973835860e33ecee3a71dbb105822ea7ba3719f9b4d2fddafa`.

The installer checks this hash before extraction. It retains the existing port,
raw 32-hex secret, other configuration data and previous running/stopped state.
The client link still uses the `dd` prefix. FakeTLS remains optional upstream
functionality and is not enabled by this update.

The upstream CLI and existing native arguments are compatible. Runtime imports
add no external dependencies compared with the previous source pin. The AES
fallback module is unchanged. Upstream still selects `cryptography==46.0.5`
and `httpx[http2]==0.28.1` for its Linux image; the native installer retains
these selections and `certifi`. Entware retains its existing AES fallback and
vendored HTTP dependency workflow. No GUI dependencies are needed by the proxy.

## Docker and Portainer

The reviewed image is the existing provider's
[LordArrin container](https://github.com/LordArrin/tg-ws-proxy-docker), image
version **1.13.0**, containing proxy version **1.12.0**. It is not the native
source archive or a Flowseal-published image.

Pinned OCI index:
`lordarrin/tg-ws-proxy@sha256:61d266beed8b9a0a570ce58d7f3e43bceb1ba73efdd1bb56b5b8fe8dc0433e11`.

| Platform | Image manifest digest |
| --- | --- |
| linux/amd64 | `sha256:337c3deb48bcbfa10e971c74fc89dbbcd4c3d67338d70b32261ca3d29553138b` |
| linux/arm64 | `sha256:4d0b1bdaa45e23c154bd4c072c67c2d8bfb12e88633691a4a6f5a4cde7d964a6` |

The index, config and downloaded layers were checked against their digests.
Both architectures contain an executable `/sbin/tini`, the matching Python ELF,
and `/opt/venv/bin/python` resolving through `/usr/local/bin/python` to
`python3.15`. The working directory is `/app` and the existing launcher arguments
are accepted by the image's actual proxy parser. Active proxy source matches
Flowseal v1.12.0 except for the added `uvloop.install()` startup; two additional
modules are not imported by the launcher.

Actual installed metadata in both images: Python 3.15, uvloop 0.23.0,
cryptography 50.0.2, httpx 0.28.1, h2 4.4.1 and certifi 2026.10.23. These image
dependencies are independent of the native installer. The launcher continues
to override the image entrypoint, preserving explicit CLI arguments, log
redaction, WS/80 relay selection and the nonce-checked readiness probe.

## Verification scope

The pin regression failed on the old native download URL and the old Docker
pull target before the updates. Installer tests exercise generated shell,
secret/config preservation, stopped-service restoration, malformed state,
rollback and nonce readiness. The damaged-download regression verifies that a
hash failure leaves the existing configuration and running service untouched.

Relevant commands from the project directory:

```sh
python3 -m unittest discover -s tests -p 'test_mtproto_update_preservation.py' -v
python3 -m unittest discover -s tests -p 'test_mtproto_native_runtime.py' -v
node tests/test_mtproto_install.mjs
```

These tests use temporary files, synthetic service/Docker tools and local
fixtures. OCI inspection does not start a container. Before release, test the
exact candidate through the supported normal install/update workflow, including
real Telegram nonce readiness, retained connection settings and rollback.
Static archive and OCI checks do not replace that runtime verification.
