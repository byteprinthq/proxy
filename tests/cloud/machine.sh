#!/usr/bin/env bash
# machine.sh <panel> <port of its address> [https]: the command of the page, as it stands there, on a machine with systemd (the image of the tests of Node), against the
# made-up Cloudflare (up.sh first). With https the panel is https://panel.test meanwhile. github.com is made up as well: nothing is downloaded, and
# cloudflared.sh stands in for cloudflared. So that the script takes it, the panel names its sum for the second half; before that the real sum has to refuse it.
cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1; B=$1 panel=$1-panel-1 name=$1-cloud-machine; way=$3; asked=0; wrong=0
cloud=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$B-cloud")
is() { asked=$((asked + 1)); [ "$2" = "$3" ] || { wrong=$((wrong + 1)); echo "WRONG $1: wanted \"$2\", got \"$3\""; }; }
has() { asked=$((asked + 1)); case "$3" in *"$2"*) ;; *) wrong=$((wrong + 1)); echo "WRONG $1: no \"$2\" in \"$3\"";; esac; }
php() { docker exec -u nginx "$panel" php /tmp/cloud-machine.php "$1" "$cloud"; }
at() { docker exec -i "$name" sh -c "$1" 2>&1; }
code=/app/extensions/proxy/php/TunnelController.php
again() { docker exec -u 0 "$panel" sh -c "$1; kill -USR2 \$(pgrep -o php-fpm)"; sleep 2; }
leave() {
  php down; docker rm -f "$name" "$B-cloud-relay" >/dev/null 2>&1
  again "[ ! -f /tmp/controller ] || { cat /tmp/controller > $code; rm /tmp/controller; }; rm -f /tmp/cloud-machine.php /tmp/cloud-page.php; [ '$way' != https ] || php /app/artisan config:clear >/dev/null; pkill -f cloud-page.php"
}
trap leave EXIT; trap 'exit 143' INT TERM
docker cp -q machine.php "$panel:/tmp/cloud-machine.php"; docker exec -u 0 "$panel" sh -c "chmod 644 /tmp/cloud-machine.php; [ -f /tmp/controller ] || cp $code /tmp/controller; echo '<?php echo \"hello \", \$_SERVER[\"HTTP_HOST\"];' > /tmp/cloud-page.php"
if [ "$way" = https ]; then docker exec -u nginx -e APP_URL=https://panel.test "$panel" php /app/artisan config:cache >/dev/null; again true; fi
port=$(php up); docker exec -d -u nginx "$panel" php -S "127.0.0.1:$port" /tmp/cloud-page.php

# What belongs to the whole computer can only be read in there. Mounts are shared, as on every real machine: systemd hands the key over by one. The network is that of the panel, so the servers of the node are on 127.0.0.1.
docker rm -f "$name" >/dev/null 2>&1
docker run -d --name "$name" --network "container:$panel" --privileged --cgroupns private --tmpfs /run --tmpfs /tmp --memory 1g byteprint-node-machine:1 sh -c \
  'for d in kernel vm fs dev; do mount --bind /proc/sys/$d /proc/sys/$d; mount -o remount,ro,bind /proc/sys/$d; done; mount --make-rshared /; exec /lib/systemd/systemd' >/dev/null
docker exec "$B-cloud" cat /cloud/cert.pem | docker exec -i "$name" sh -c 'cat >> /etc/ssl/certs/ca-certificates.crt; printf "#!/bin/sh\nexec \"\$@\"\n" > /usr/local/bin/sudo; chmod 755 /usr/local/bin/sudo'
# The panel calls itself localhost:<port>, and that port is outside.
docker run -d --name "$B-cloud-relay" --network "container:$panel" --entrypoint python byteprint-game:1 -c "
import asyncio
async def pipe(a, b):
    try:
        while data := await a.read(65536): b.write(data); await b.drain()
    finally: b.close()
async def one(r, w):
    x, y = await asyncio.open_connection('127.0.0.1', 80); await asyncio.gather(pipe(r, y), pipe(x, w), return_exceptions=True)
async def main():
    async with await asyncio.start_server(one, '127.0.0.1', $2) as s: await s.serve_forever()
asyncio.run(main())" >/dev/null
for _ in $(seq 20); do [ "$(at 'systemctl is-system-running')" = running ] && break; [ "$(at 'systemctl is-system-running')" = degraded ] && break; sleep 1; done
is 'github.com is the made-up one' 1 "$(at 'curl -s https://github.com/ | grep -c "Stands in for cloudflared"')"
left='find /usr/local/lib /etc /var/lib -name "*bloxent*" 2>/dev/null; ls -d /tmp/tmp.* 2>/dev/null; systemctl list-units --all --no-legend "bloxent*"'
run() { docker exec -i "$name" sh -s <<< "$1" 2>&1; }

# The real sum: what comes is not the real cloudflared.
command=$(php command)
has 'another program is refused' 'What came is not the program that was asked for. Nothing was changed.' "$(run "$command")"
is 'nothing is left of it' '' "$(at "$left")"
has 'not as somebody else' 'has to run as root' "$(at "curl -s http://127.0.0.1/extensions/proxy/tunnel.sh | setpriv --reuid 988 --clear-groups sh")"
has 'without a code' 'The code is missing' "$(at "curl -s http://127.0.0.1/extensions/proxy/tunnel.sh | sh")"

# From here on the panel asks for the stand-in.
sum=$(docker exec "$B-cloud" sha256sum /cloud/cloudflared.sh | cut -d' ' -f1); again "sed -i \"s/'amd64' => '[0-9a-f]*'/'amd64' => '$sum'/\" $code"
has 'the script has changed since the command was made' 'That is not the script of the panel. Nothing was run.' "$(run "$command")"
command=$(php command); word=$(sed 's/^echo \([A-Za-z0-9]*\) .*/\1/' <<< "$command")
docker exec -u 988 -e LOOK="$word" "$name" sh -c 'for n in $(seq 160); do for p in /proc/[0-9]*/cmdline; do case $(tr "\0" " " < $p 2>/dev/null) in *"$LOOK"*) echo "$p"; exit;; esac; done; sleep 0.05; done' 2>/dev/null > "${TMPDIR:-/tmp}/seen.$$" &
looks=$!; said=$(run "$command"); wait $looks
has 'connected' 'Connected.' "$said"
[ $wrong = 0 ] || at 'journalctl -u bloxent-tunnel -n 12 --no-pager; systemctl status --no-pager bloxent-tunnel | head -12'
is 'the code is in no list of programs' '' "$(cat "${TMPDIR:-/tmp}/seen.$$")"; rm -f "${TMPDIR:-/tmp}/seen.$$"
is 'it runs, now and after a restart' 'active enabled' "$(at 'echo $(systemctl is-active bloxent-tunnel) $(systemctl is-enabled bloxent-tunnel)')"
is 'only root reads the key' 'root:root 600 root:root 700' "$(at 'echo $(stat -c "%U:%G %a" /etc/bloxent-tunnel/key /etc/bloxent-tunnel)')"
is 'the key is in no list of programs' '' "$(at 'k=$(cut -c1-30 /etc/bloxent-tunnel/key); for n in 1 2 3 4 5 6; do for p in /proc/[0-9]*/cmdline; do case $(tr "\0" " " < $p 2>/dev/null) in *"$k"*) echo "$p";; esac; done; sleep 0.4; done 2>/dev/null')"
is 'it is a user made for it alone' yes "$(at 'u=$(stat -c %u /proc/$(systemctl show -p MainPID --value bloxent-tunnel)); [ "$u" -ge 61184 ] && [ "$u" -le 65519 ] && echo yes || echo "$u"')"
is 'nothing listens for it' 0 "$(at 'systemctl show -p MainPID --value bloxent-tunnel >/dev/null; ss -ltnp 2>/dev/null | grep -c cloudflared')"
is 'nothing left lying' '' "$(at 'ls -d /tmp/tmp.* 2>/dev/null')"
sleep 3; is 'the panel sees it' 'up on' "$(php state)"
visit() { docker exec "$panel" curl -s -m 25 --resolve "map.play.test:443:$cloud" https://map.play.test/; }
is 'a visitor' 'hello map.play.test' "$(visit)"
at 'systemd-analyze security --no-pager bloxent-tunnel | tail -1'
has 'the same command again' 'Not connected (403). Nothing was changed.' "$(run "$command")"
is 'and it goes on' 'hello map.play.test' "$(visit)"
has 'a new command on the same machine' 'Connected.' "$(run "$(php command)")"
sleep 3; is 'goes on as well' 'hello map.play.test' "$(visit)"
at 'kill -9 $(systemctl show -p MainPID --value bloxent-tunnel)'; sleep 9
is 'comes back when it falls' 'active hello map.play.test' "$(at 'systemctl is-active bloxent-tunnel') $(visit)"
docker restart "$name" >/dev/null; sleep 9
is 'and when the machine starts again' 'active hello map.play.test' "$(at 'systemctl is-active bloxent-tunnel') $(visit)"
at 'systemctl stop bloxent-tunnel'; sleep 9; is 'stopped: the panel says so' 'down problem' "$(php state)"
at 'systemctl start bloxent-tunnel'; sleep 4; is 'started' 'up on' "$(php state)"
run "$(php remove)"; is 'taken off, nothing is left' '' "$(at "$left")"
sleep 9; is 'and the panel sees that' 'down problem' "$(php state)"
has 'put there once more' 'Connected.' "$(run "$(php command)")"
[ $wrong = 0 ] && echo "all $asked right" || { echo "$wrong of $asked wrong"; exit 1; }
