#!/usr/bin/env bash
# run.sh <panel> <units|panel|tunnel>: one of the tests, in the container of the panel. panel needs the installed extension, up.sh, and the program on the node with Caddy;
# tunnel needs the installed extension and cloud/up.sh.
set -e -o pipefail; cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1
docker exec "$1-panel-1" sh -c 'rm -rf /tmp/webdom-code; mkdir /tmp/webdom-code'
tar -cf - php data tests | docker exec -i "$1-panel-1" tar -C /tmp/webdom-code -xf -
dns=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1-webdns" 2>/dev/null || true)
cloud=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1-cloud" 2>/dev/null || true)
out=$(mktemp); code=0
docker exec "$1-panel-1" timeout 1500 php "/tmp/webdom-code/tests/$2.php" /tmp/webdom-code "$dns" "$cloud" | tee "$out" || code=$?
docker exec "$1-panel-1" rm -rf /tmp/webdom-code
# The panel's own handler prints an exception and still ends with 0, so only the closing line counts.
if grep -q '^WRONG' "$out" || ! grep -qE 'all ([0-9]+ )?right' "$out"; then echo "not all right, or it broke off"; [ $code = 0 ] && code=1; fi
rm -f "$out"; exit $code
