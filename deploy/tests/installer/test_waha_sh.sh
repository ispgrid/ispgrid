#!/usr/bin/env bash
#
#  Tests for the pure helpers in deploy/waha/install.sh. Run: bash deploy/tests/installer/test_waha_sh.sh
#  Needs bash 4+, GNU coreutils, awk and sed (Linux, or Git Bash on Windows).
#
set -uo pipefail
here=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=../../waha/install.sh
source "$here/../../waha/install.sh"

count=0
failed=0

#  check <name> <got> <want>
check() {
  count=$((count + 1))
  if [[ "$2" != "$3" ]]; then
    failed=$((failed + 1))
    printf 'FAIL %s: got [%s], want [%s]\n' "$1" "$2" "$3"
  fi
}

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

#  Preflight: memory and free disk
check "too little memory" "$(waha_preflight 850 8000 2>&1; echo "rc=$?")" "WAHA needs at least 1 GB of memory; this server has 850 MB.
rc=1"
check "a 1 GB server reports less than 1000 MB" "$(waha_preflight 960 8000 2>&1; echo "rc=$?")" "rc=0"
check "too little disk" "$(waha_preflight 2048 3000 2>&1; echo "rc=$?")" "WAHA needs at least 4 GB of free disk; this server has 3000 MB free.
rc=1"
check "enough" "$(waha_preflight 2048 8000 2>&1; echo "rc=$?")" "rc=0"

#  Options: --local, or --panel-ip with an IPv4 address
check "local" "$(waha_args --local; echo "rc=$? $WAHA_LOCAL")" "rc=0 1"
check "panel ip" "$(waha_args --panel-ip 203.0.113.7; echo "rc=$? $WAHA_PANEL_IP")" "rc=0 203.0.113.7"
check "panel ip needed" "$(waha_args 2>/dev/null; echo "rc=$?")" "rc=2"
check "panel ip must be an address" "$(waha_args --panel-ip '1.2.3.4;id' 2>/dev/null; echo "rc=$?")" "rc=2"
check "unknown option" "$(waha_args --frob 2>/dev/null; echo "rc=$?")" "rc=2"

#  The env file: a random key once, kept on a re-run; safe defaults; readable by root only
env="$tmp/ispgrid-waha.env"
waha_write_env "$env"
first=$(sed -n 's/^WAHA_API_KEY=//p' "$env")
check "key made" "${#first}" 40
waha_write_env "$env"
check "key kept on a re-run" "$(sed -n 's/^WAHA_API_KEY=//p' "$env")" "$first"
check "key made under set -e and pipefail, as waha_main runs" "$( (set -euo pipefail; waha_write_env "$tmp/strict.env"; echo made) 2>&1)" made
check "gows" "$(grep -c '^WHATSAPP_DEFAULT_ENGINE=GOWS$' "$env")" 1
check "no media from events" "$(grep -c '^WAHA_EVENTS_DOWNLOAD_MEDIA=false$' "$env")" 1
check "no media from the API" "$(grep -c '^WAHA_API_DOWNLOAD_MEDIA=false$' "$env")" 1
check "dashboard off" "$(grep -c '^WAHA_DASHBOARD_ENABLED=false$' "$env")" 1
check "swagger off" "$(grep -c '^WHATSAPP_SWAGGER_ENABLED=false$' "$env")" 1
check "no full history" "$(grep -c '^WAHA_GOWS_DEVICE_REQUIRE_FULL_SYNC=false$' "$env")" 1
if [[ "$(uname -s)" == Linux ]]; then
  check "root only" "$(stat -c %a "$env")" 600
fi

#  How the container is published: on 127.0.0.1 here, on the port elsewhere with only the panel let in
check "local publish" "$(waha_publish local)" "-p 127.0.0.1:3000:3000"
check "remote publish on IPv4 only" "$(waha_publish remote)" "-p 0.0.0.0:3000:3000"
rules=$(waha_firewall_rules 203.0.113.7)
check "firewall lets the panel in" "$(grep -c -- '-I DOCKER-USER 1 -p tcp --dport 3000 -s 203.0.113.7 -j ACCEPT' <<<"$rules")" 1
check "firewall drops the rest" "$(grep -c -- '-I DOCKER-USER 2 -p tcp --dport 3000 -j DROP' <<<"$rules")" 1
check "firewall clears every earlier port rule, also an old panel IP's" "$(grep -c -- "iptables -S DOCKER-USER | grep -e '--dport 3000 ' | sed 's/^-A /-D /'" <<<"$rules")" 1
check "firewall in before the port opens" "$(declare -f waha_main | awk '/waha_firewall "\$WAHA_PANEL_IP"/ { f = NR } /docker "\$\{run\[@\]\}"/ { d = NR } END { print (f && d && f < d) ? "yes" : "no" }')" yes
check "no ufw rule (Docker ports skip ufw)" "$(declare -f waha_firewall | grep -c ufw)" 0

#  The run: pinned image, own name, restarts, data on the volume, the env file
run=$(waha_run_args local | tr '\n' ' ')
check "run args" "$run" "run -d --name ispgrid-waha --restart unless-stopped --env-file /etc/ispgrid-waha.env -v /var/lib/ispgrid-waha:/app/.sessions -p 127.0.0.1:3000:3000 $WAHA_IMAGE "
check "pinned image" "$(grep -cE '^devlikeapro/waha:gows-[0-9]{4}\.[0-9]+\.[0-9]+$' <<<"$WAHA_IMAGE")" 1
check "fstab line" "$(waha_fstab_line)" "/var/lib/ispgrid-waha.img /var/lib/ispgrid-waha ext4 loop,nofail 0 2"

#  Entry: piped into bash the script runs; sourced (as above) it only defines functions
check "piped into bash runs" "$(bash -s -- --help < "$here/../../waha/install.sh" 2>&1 | head -n 1)" "Usage: sudo bash install.sh --local | --panel-ip IP"

echo "$((count - failed))/$count passed"
[[ $failed -eq 0 ]]
