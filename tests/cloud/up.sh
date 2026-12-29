#!/usr/bin/env bash
# up.sh <panel>: a made-up Cloudflare (cloud.py) beside a test panel, under the real name and with https. The panel trusts its certificate. Nothing reaches the real one.
# down.sh takes it away.
set -e; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1; panel=$1-panel-1 name=$1-cloud
docker rm -f "$name" >/dev/null 2>&1 || true
docker exec -u 0 "$panel" sh -c 'cp -n /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/before-cloud; rm -rf /tmp/cloud; mkdir /tmp/cloud; cd /tmp/cloud
openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=made-up Cloudflare" -addext "subjectAltName=DNS:api.cloudflare.com,DNS:github.com,DNS:play.test,DNS:*.play.test,DNS:panel.test" -keyout key.pem -out cert.pem 2>/dev/null
cat /etc/ssl/certs/before-cloud cert.pem > /tmp/all; cat /tmp/all > /etc/ssl/certs/ca-certificates.crt; rm /tmp/all'
docker create --name "$name" --user 0 --network "$1_default" --network-alias api.cloudflare.com --network-alias github.com --network-alias map.play.test --network-alias panel.test --entrypoint python byteprint-game:1 -u /cloud/cloud.py >/dev/null
docker exec -u 0 "$panel" tar -C /tmp -cf - cloud | docker cp -q - "$name:/"
tar -cf - cloud.py cloudflared.sh | docker cp -q - "$name:/cloud"
docker exec -u 0 "$panel" rm -rf /tmp/cloud; docker start "$name" >/dev/null
docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$name"
