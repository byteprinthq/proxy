#!/usr/bin/env bash
# down.sh <panel>: takes the name server of the tests away.
docker rm -f "$1-webdns" >/dev/null
