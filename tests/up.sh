#!/usr/bin/env bash
# up.sh <panel>: starts the name server of the tests (dns.py) beside a test panel. down.sh takes it away again.
set -e; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1
docker rm -f "$1-webdns" >/dev/null 2>&1 || true
docker create --name "$1-webdns" --network "$1_default" --entrypoint python byteprint-game:1 -u /dns.py >/dev/null
docker cp dns.py "$1-webdns:/dns.py"; docker start "$1-webdns" >/dev/null
docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1-webdns"
