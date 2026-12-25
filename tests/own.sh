#!/usr/bin/env bash
# own.sh up|again|down: a test panel for this extension alone, with Wings, the program of Node and a Caddy that makes its own certificates.
# again: builds and installs this extension on it once more.
set -e; cd "$(dirname "$0")/.."; export MSYS_NO_PATHCONV=1 BENCH=byteprint-webd PORT=58243 NODE=58343
here=$(pwd -W 2>/dev/null || pwd); node=$here/../node; base=/var/lib/$BENCH; panel=$BENCH-panel-1
export BYP_HOME=$(cd ../.. && { pwd -W 2>/dev/null || pwd; })/home-$BENCH BYP_PANEL=docker:$panel
case $1 in
  up)
    # With a network of its own choice: Docker has only a few by itself, and other panels use them.
    docker network create --subnet 10.233.7.0/24 --label com.docker.compose.network=default --label com.docker.compose.project=$BENCH ${BENCH}_default >/dev/null
    bash ../../live/up.sh
    cp ../node/.dev/node-*.byp "$BYP_HOME-node.byp"
    "$(cygpath -w "$(ls -t "$PWD"/../../try/byp[0-9]*.exe | head -1)")" install "$BYP_HOME-node.byp" --yes | tail -2
    docker cp ../../tmp-node/code.php "$panel:/tmp/code.php"; code=$(docker exec "$panel" php /tmp/code.php)
    program="$node/bin/byteprint-node-x86_64:/usr/local/lib/byteprint-node/byteprint-node:ro"
    printf '%s\n' "$code" | docker run -i --rm --network "container:$panel" -v "$program" -v $base/etc:/etc/pterodactyl:ro -v $base/data:$base/data -v $BENCH-state:/var/lib/byteprint-node -v $BENCH-config:/etc/byteprint-node byteprint-node-live:1 pair --panel http://localhost --plain-http
    docker run --rm -v $BENCH-config:/c alpine:3 sh -c "sed -i -e '/^certificates/d; /^http_port/d; /^https_port/d; s|^\[proxy\]|[proxy]\ncertificates = \"internal\"\nhttp_port = 8480\nhttps_port = 8443|' -e 's/^server_ports = \[\(.*\)\]/server_ports = [\1, \"59421-59425\"]/' /c/config.toml; grep -v -i key /c/config.toml"
    docker run --rm -v $BENCH-caddy:/s alpine:3 chown 988:988 /s
    docker run -d --name $BENCH-caddy1 --network "container:$panel" --user 988:988 --cap-drop ALL --security-opt no-new-privileges --memory 256m -v $BENCH-caddy:/run/byteprint-proxy --tmpfs /data:uid=988,exec --tmpfs /config:uid=988 caddy:2-alpine sh -c \
      'cp /usr/bin/caddy /data/program && echo "{\"admin\":{\"listen\":\"unix//run/byteprint-proxy/admin.sock|0660\"}}" > /config/c.json && exec /data/program run --config /config/c.json' >/dev/null
    docker run -d --name $BENCH-node1 --network "container:$panel" --user 988:988 --cap-drop ALL --read-only --tmpfs /tmp --memory 768m -v "$program" -v $base/data:$base/data -v $BENCH-state:/var/lib/byteprint-node -v $BENCH-config:/etc/byteprint-node:ro -v $BENCH-caddy:/run/byteprint-proxy byteprint-node-live:1 >/dev/null
    bash tests/up.sh $BENCH; sleep 1; docker logs $BENCH-node1 ;;
  again) bash ../put.sh proxy $BENCH ;;
  down)
    docker rm -f $BENCH-node1 $BENCH-caddy1 $BENCH-webdns 2>/dev/null || true
    docker compose -f ../../live/compose.yml -p $BENCH --profile node down -v --remove-orphans
    docker volume rm $BENCH-state $BENCH-config $BENCH-caddy; docker run --rm -v /var/lib:/v alpine:3 rm -rf /v/$BENCH
    rm -rf "$BYP_HOME" "$BYP_HOME-node.byp" ;;
esac
