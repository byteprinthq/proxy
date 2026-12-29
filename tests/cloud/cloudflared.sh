#!/bin/sh
# Stands in for cloudflared in the tests, with the same words on its command line. Takes the key, asks the made-up Cloudflare (cloud.py) for visitors
# and gives them what answers on this machine. Needs only curl.
[ "$1" = tunnel ] || { echo "not how cloudflared is started: $*" >&2; exit 2; }
file=; update=yes; run=
while [ $# -gt 0 ]; do case $1 in --token-file) file=$2; shift ;; --no-autoupdate) update= ;; run) run=1 ;; esac; shift; done
[ -z "$update" ] && [ -n "$run" ] && cat "$file" >/dev/null || { echo 'not how cloudflared is started' >&2; exit 2; }
[ "$(wc -l < "$file")" -eq 0 ] || { echo 'a line end in the key' >&2; exit 2; }
# The address with the key goes to curl through a file, so that it stands in no list of programs.
work=$(mktemp -d); printf 'url = "https://api.cloudflare.com/_machine/%s"\n' "$(cat "$file")" > "$work/home"; trap 'rm -rf "$work"; exit 0' TERM INT
part() { sed -n 's/.*"'"$1"'": "\([^"]*\)".*/\1/p' "$work/job"; }
echo started
while :; do
  got=$(curl -s -m 15 -o "$work/job" -w '%{http_code}' -K "$work/home") || got=0
  [ "$got" = 200 ] || { [ "$got" = 204 ] || { echo "no connection: $got"; sleep 1; }; continue; }
  part body | base64 -d > "$work/sent"; : > "$work/back"
  said=$(curl -s -m 10 -o "$work/back" -w '%{http_code} %{content_type}' -X "$(part method)" -H "Host: $(part host)" -H 'X-Forwarded-Proto: https' $([ ! -s "$work/sent" ] || echo --data-binary "@$work/sent") "$(part service)$(part path)")
  case $said in 000*) said='502 text/plain' ;; esac
  curl -s -m 15 -o /dev/null -H "X-Number: $(part number)" -H "X-Status: ${said%% *}" -H "X-Kind: ${said#* }" --data-binary "@$work/back" -K "$work/home"
done
