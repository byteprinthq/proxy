#!/usr/bin/env bash
# tests/alone.sh [part...]: the tests that need no running panel, no node and no Cloudflare. Everything happens in one container without a network that is gone afterwards.
# Web Domains needs the extension Node beside it: NODE=<folder of its code>, ../node by default.
cd "$(dirname "$0")/.." || exit 2
full() { (cd "$1" && (cygpath -m "$PWD" 2>/dev/null || pwd)); }
here=$(full .); node=$(full "${NODE:-../node}") || { echo 'did not run: NODE has to be the folder of the extension Node'; exit 2; }; set=(-e NEAR=node)
for one in APP_ENV=testing "APP_KEY=base64:a2tra2tra2tra2tra2tra2tra2tra2tra2tra2tra2s=" APP_URL=http://panel.test DB_CONNECTION=sqlite DB_DATABASE=/tmp/alone.sqlite CACHE_STORE=array QUEUE_CONNECTION=sync SESSION_DRIVER=array HASHIDS_SALT=testtesttesttesttest MAIL_MAILER=array LOG_CHANNEL=stderr LOG_LEVEL=error; do set+=(-e "$one"); done
MSYS_NO_PATHCONV=1 docker run --rm --memory 1100m --cpus 1 --network none --entrypoint sh "${set[@]}" -v "$here:/app/extensions/proxy:ro" -v "$node:/app/extensions/node:ro" ghcr.io/pterodactyl/panel:v2.0.0 -c "
cd /app/extensions/proxy/tests; php units.php /app/extensions/proxy; bad=\$?
sh -n ../resources/tunnel.sh || bad=1
php alone/base.php >/tmp/base 2>&1 && grep -q '^made' /tmp/base || { head -c 3000 /tmp/base; echo; echo 'did not run, the panel could not be made'; exit 1; }
cp /tmp/alone.sqlite /tmp/fresh
for part in ${*:-alone/cloudflare}; do cp /tmp/fresh /tmp/alone.sqlite; php -d memory_limit=1G \$part.php 2>/tmp/err; code=\$?; [ \$code = 0 ] || { bad=1; echo \"\$part: FAILED (\$code)\"; }; head -c 2500 /tmp/err; done; exit \$bad"
