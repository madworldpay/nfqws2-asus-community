# Private build feedback

Build only this directory. The receiver is separate from the router package, the SMTP service and the public catalogue. Python and SQLite are already in the pinned base image. No account data, submission ID or source address belongs in the votes table.

```sh
docker build --network none -t build-feedback:160 .
docker volume create build-feedback-data
docker run --rm --network none --user 0:0 --cap-drop ALL --cap-add CHOWN --mount source=build-feedback-data,target=/data --entrypoint chown build-feedback:160 65532:65532 /data
docker run -d --name build-feedback --restart unless-stopped --read-only --cap-drop=ALL --security-opt=no-new-privileges --pids-limit=24 --memory=96m --mount source=build-feedback-data,target=/data -p 127.0.0.1:8876:8876 build-feedback:160
docker exec build-feedback python -I -B /app/feedback.py summary --build 160
```

The local summary command is restricted to administrators with access to the private volume. Omit the build filter to compare versions. Include `--comments` to see the last 100 optional notes. Treat all text as untrusted. Comments disappear when superseded, or after 90 days on the next write. The network interface accepts only POST. The summary and the database must stay outside the web root. Use a private volume and test persistence before replacing an image.

Keep the port private. Only after a local test, map the exact path in the TLS reverse proxy to this receiver. Buffer the full request, restrict bodies to 4096 bytes, reject query strings, limit submission rates and timeouts, disable access logs for this route and preserve the submission ID header. Do not route any other requests to this service. Do not enable a public route during a private preview.

The panel takes the actual installed version from the package manager and rechecks it before submission. The operator's channel or its TLS factory URL supplies the origin. Explicitly disabled or invalid configurations stay disabled. The per-build key comes from a separate random local identity. The receiver saves a digest for replacements. It does not claim to verify a physical device. Reinstalling with loss of the local state can produce a new vote. Public submissions are untrusted. A failed or delayed vote cannot block upgrades.

```sh
python3 -B -m unittest -v test_feedback.py
```
