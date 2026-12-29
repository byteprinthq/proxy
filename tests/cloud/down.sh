#!/usr/bin/env bash
# down.sh <panel>: takes the made-up Cloudflare away, and the trust in its certificate.
docker rm -f "$1-cloud" >/dev/null 2>&1
MSYS_NO_PATHCONV=1 docker exec -u 0 "$1-panel-1" sh -c '[ ! -f /etc/ssl/certs/before-cloud ] || { cat /etc/ssl/certs/before-cloud > /etc/ssl/certs/ca-certificates.crt; rm /etc/ssl/certs/before-cloud; }'
