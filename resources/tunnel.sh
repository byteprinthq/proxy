#!/bin/sh
# Connects this machine to Cloudflare for Web Domains of Bloxent. Made by the panel at @PANEL@ for you to read first:
#   curl -fsSL @PANEL@/extensions/proxy/tunnel.sh | less
# Copy the whole command from the page Web Domains in the admin area. It compares this script with its sum before it runs it, and hands the code over
# in tunnel_code, so that it never stands in the list of programs. The code works once.
# What it puts here: the program cloudflared in /usr/local/lib/bloxent-tunnel, its key in /etc/bloxent-tunnel, and the service bloxent-tunnel.
# Everything stands in main(), which the last line starts: a download that stops half way does nothing.
set -eu
umask 022

panel='@PANEL@'
code=${tunnel_code:-}; unset tunnel_code
here=/usr/local/lib/bloxent-tunnel
keys=/etc/bloxent-tunnel
unit=/etc/systemd/system/bloxent-tunnel.service

say() { printf '%s\n' "$*"; }
stop() { say "$*" >&2; exit 1; }

main() {
  [ $# -eq 0 ] || stop "There is no $1. Copy the whole command from the page Web Domains again."
  [ "$(id -u)" = 0 ] || stop 'This has to run as root: put sudo in front of sh, or sign in as root, and run the command again.'
  [ -d /run/systemd/system ] || stop 'This machine has no systemd, so nothing was changed.'

  [ -n "$code" ] || stop 'The code is missing. Copy the whole command from the page Web Domains of the panel.'
  case "$panel" in
    https://*) only='=https' ;;
    http://localhost|http://localhost[:/]*|http://127.0.0.1|http://127.0.0.1[:/]*|http://\[::1\]*) only='=http,https' ;;
    *) stop 'This panel has no https: anybody on the way could read the key of the tunnel. Nothing was changed.' ;;
  esac
  # The key is handed to the service by systemd, so that no other user can read it. Older ones cannot do that.
  version=$(systemctl --version | sed -n '1s/^systemd \([0-9]*\).*/\1/p')
  [ "${version:-0}" -ge 247 ] || stop "This needs systemd 247 or newer, and here is ${version:-an unknown one}. Nothing was changed."
  case "$(uname -m)" in
    x86_64|amd64) kind=amd64 sum=@SUM_amd64@ ;;
    aarch64|arm64) kind=arm64 sum=@SUM_arm64@ ;;
    *) stop "This is only for x86_64 and arm64, not for $(uname -m). Nothing was changed." ;;
  esac
  for tool in curl sha256sum; do command -v "$tool" >/dev/null || stop "$tool is missing. Install it, then run the same command again. Nothing was changed."; done

  work=$(mktemp -d)
  trap 'rm -rf "$work"' EXIT
  if ! printf '%s  %s\n' "$sum" "$here/cloudflared" | sha256sum -c - >/dev/null 2>&1; then
    say 'Getting cloudflared @VERSION@ from its makers.'
    curl -fsSL --proto =https --proto-redir =https --retry 3 -o "$work/cloudflared" "https://github.com/cloudflare/cloudflared/releases/download/@VERSION@/cloudflared-linux-$kind" || stop 'It could not be downloaded. Nothing was changed; the same command can be run again.'
    printf '%s  %s\n' "$sum" "$work/cloudflared" | sha256sum -c - >/dev/null 2>&1 || stop 'What came is not the program that was asked for. Nothing was changed.'
  fi

  # Only now: afterwards the code is worth nothing. It goes through a pipe, not through the list of programs.
  umask 077
  answer=$(printf 'code=%s' "$code" | curl -sS --proto "$only" --retry 0 -o "$work/key" -w '%{http_code}' --data-binary @- "$panel/extensions/proxy/tunnel") || stop 'The panel does not answer. Nothing was changed.'
  if [ "$answer" != 200 ]; then
    head -c 300 "$work/key" >&2 || true
    stop "Not connected ($answer). Nothing was changed."
  fi
  case "$(head -n 1 "$work/key")" in ''|*[!A-Za-z0-9+/=_-]*) stop 'The panel sent something that is no key. Nothing was changed.' ;; esac

  umask 022
  install -d -m 755 "$here"
  if [ -f "$work/cloudflared" ]; then
    install -m 755 "$work/cloudflared" "$here/.cloudflared"
    mv -f "$here/.cloudflared" "$here/cloudflared"
  fi
  install -d -m 700 "$keys"
  head -n 1 "$work/key" | tr -d '\n' > "$work/one"
  install -m 600 "$work/one" "$keys/key"

  cat > "$unit" <<UNIT
[Unit]
Description=Cloudflare Tunnel for Web Domains of Bloxent
Documentation=$panel
After=network-online.target
Wants=network-online.target

[Service]
# It has a user of its own that owns nothing, and no way to the files of the machine.
DynamicUser=yes
LoadCredential=key:$keys/key
ExecStart=$here/cloudflared tunnel --no-autoupdate --metrics 127.0.0.1:0 run --token-file \${CREDENTIALS_DIRECTORY}/key
Restart=always
RestartSec=5
TimeoutStopSec=35
NoNewPrivileges=yes
CapabilityBoundingSet=
AmbientCapabilities=
ProtectSystem=strict
InaccessiblePaths=-/etc/pterodactyl -/etc/byteprint-node -/etc/ssh -/root -/run/docker.sock -/run/containerd -/var/lib/docker -/var/lib/pterodactyl
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectProc=invisible
ProtectClock=yes
ProtectControlGroups=yes
ProtectHostname=yes
ProtectKernelLogs=yes
ProtectKernelModules=yes
ProtectKernelTunables=yes
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX AF_NETLINK
RestrictNamespaces=yes
RestrictRealtime=yes
RestrictSUIDSGID=yes
LockPersonality=yes
MemoryDenyWriteExecute=yes
SystemCallArchitectures=native
SystemCallFilter=@system-service
SystemCallErrorNumber=EPERM
MemoryMax=512M
TasksMax=256
LimitCORE=0

[Install]
WantedBy=multi-user.target
UNIT
  systemctl daemon-reload
  systemctl enable --quiet bloxent-tunnel.service
  systemctl restart bloxent-tunnel.service
  waited=0
  while [ $waited -lt 10 ]; do
    sleep 1; waited=$((waited + 1))
    systemctl is-active --quiet bloxent-tunnel.service || stop 'The service does not run. See why with: journalctl -u bloxent-tunnel -n 30'
  done
  say 'Connected. The page Web Domains shows it within a minute. No port of this machine has to be open for it.'
}

main "$@"
