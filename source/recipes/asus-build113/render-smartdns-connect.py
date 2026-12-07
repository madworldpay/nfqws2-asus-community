#!/usr/bin/env python3
"""Materialize the verified Build 113 SmartDNS PHP input for one platform."""
import argparse
import hashlib
from pathlib import Path

BASELINE = "3cdbd31cef3ec9d8476c6070da485d27a357737c435a699fb3dc804363afa662"
ASUS = "c037dfec268e323891abca9a8a3d16f6ef9c093c1ab8d0ff6978bf66b84d06c3"
OLD = b"public const LIVE_SERVERS_FILE='/tmp/nfqws2-smartdns-forward/servers.conf';"
NEW = b"public const LIVE_SERVERS_FILE='/jffs/nfqws2-smartdns-runtime/forward/servers.conf';"

def render(shared, platform):
    if hashlib.sha256(shared).hexdigest() != BASELINE or shared.count(OLD) != 1:
        raise ValueError("the common input is not the frozen build 113 PHP source")
    if platform != "asus":
        return shared
    output = shared.replace(OLD, NEW, 1)
    if hashlib.sha256(output).hexdigest() != ASUS:
        raise ValueError("the ASUS forwarding overlay does not match the reviewed ASUS package input")
    return output

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--platform", required=True, choices=["asus", "openwrt", "keenetic"])
    parser.add_argument("--source", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    args = parser.parse_args()
    output = render(args.source.read_bytes(), args.platform)
    with args.output.open("xb") as file:
        file.write(output)
    print(f"{hashlib.sha256(output).hexdigest()}  {args.output}")

if __name__ == "__main__":
    main()
