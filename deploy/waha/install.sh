#!/usr/bin/env bash
#
#  Installs WAHA (WhatsApp HTTP API, https://waha.devlike.pro) for ISPGrid's WhatsApp provider, with safe limits:
#  the GOWS engine (no browser), media and chat history not downloaded, its data on a fixed 3 GB volume, no
#  dashboard or Swagger page, a random API key, and reachable only by the panel.
#
#    On the ISPGrid server:  sudo ispgrid waha install          (runs this with --local, then fills in the panel)
#    On another server:      curl -fsSL .../deploy/waha/install.sh | sudo bash -s -- --panel-ip PANEL_IP
#
#  Re-running it is safe: it keeps the API key and the linked number, and moves WAHA to the image pinned here.
#  WhatsApp may ban a number used through WAHA. Read the install page in the panel first.
#

#  The WAHA release this ISPGrid version was tested with (GOWS engine). Moved with ISPGrid releases.
WAHA_IMAGE=devlikeapro/waha:gows-2026.11.1
WAHA_NAME=ispgrid-waha
WAHA_DATA=/var/lib/ispgrid-waha
WAHA_DISK=/var/lib/ispgrid-waha.img
WAHA_DISK_MB=3072
WAHA_ENV=/etc/ispgrid-waha.env
WAHA_PORT=3000
WAHA_FIREWALL=/usr/local/sbin/ispgrid-waha-firewall
WAHA_FIREWALL_UNIT=/etc/systemd/system/ispgrid-waha-firewall.service

WAHA_LOCAL=""
WAHA_PANEL_IP=""

waha_usage() {
  cat <<'EOF'
Usage: sudo bash install.sh --local | --panel-ip IP
  --local         WAHA on the ISPGrid server itself, listening on 127.0.0.1 only (sudo ispgrid waha install uses this)
  --panel-ip IP   WAHA on another server: only this address (the ISPGrid panel) may connect to port 3000
EOF
}

#  waha_args <options...>: sets WAHA_LOCAL or WAHA_PANEL_IP. Exit 2 for anything else.
waha_args() {
  while (($#)); do
    case "$1" in
      --local) WAHA_LOCAL=1 ;;
      --panel-ip)
        WAHA_PANEL_IP=${2:-}
        shift
        ;;
      --panel-ip=*) WAHA_PANEL_IP=${1#--panel-ip=} ;;
      *)
        waha_usage >&2
        return 2
        ;;
    esac
    shift
  done
  if [[ -z "$WAHA_LOCAL" && -z "$WAHA_PANEL_IP" ]]; then
    waha_usage >&2
    return 2
  fi
  if [[ -n "$WAHA_PANEL_IP" ]] && ! waha_is_ipv4 "$WAHA_PANEL_IP"; then
    echo "--panel-ip needs an IPv4 address, e.g. 203.0.113.7 (got $WAHA_PANEL_IP)" >&2
    return 2
  fi
}

#  waha_is_ipv4 <text>
waha_is_ipv4() {
  local IFS=. part
  local -a parts
  [[ "$1" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || return 1
  read -ra parts <<<"$1"
  for part in "${parts[@]}"; do
    ((10#$part <= 255)) || return 1
  done
}

#  waha_preflight <memory MB> <free disk MB>: refuse a server too small for WAHA next to everything else. A "1 GB"
#  server reports a little under 1000 MB, so the floor is 900.
waha_preflight() {
  if (($1 < 900)); then
    echo "WAHA needs at least 1 GB of memory; this server has $1 MB." >&2
    return 1
  fi
  if (($2 < 4096)); then
    echo "WAHA needs at least 4 GB of free disk; this server has $2 MB free." >&2
    return 1
  fi
}

#  waha_write_env <file>: WAHA's settings, root only. A key already there is kept, so the panel keeps working.
waha_write_env() {
  local file=$1 key=""
  if [[ -f "$file" ]]; then
    key=$(sed -n 's/^WAHA_API_KEY=//p' "$file" | tail -n 1)
  fi
  #  head reads a fixed amount and tr reads all of it: no pipe is cut short, which set -o pipefail would stop on
  while [[ ! "$key" =~ ^[A-Za-z0-9]{40}$ ]]; do
    key=$(head -c 1024 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9')
    key=${key:0:40}
  done
  (
    umask 077
    cat >"$file" <<EOF
#  WAHA for ISPGrid (deploy/waha/install.sh). The API key goes into the panel: Notifications, Providers, WAHA.
WAHA_API_KEY=$key
WHATSAPP_DEFAULT_ENGINE=GOWS
WAHA_EVENTS_DOWNLOAD_MEDIA=false
WAHA_API_DOWNLOAD_MEDIA=false
WAHA_DASHBOARD_ENABLED=false
WHATSAPP_SWAGGER_ENABLED=false
WAHA_GOWS_DEVICE_REQUIRE_FULL_SYNC=false
WAHA_GOWS_DEVICE_HISTORY_SYNC_FULL_SYNC_DAYS_LIMIT=1
WAHA_GOWS_DEVICE_HISTORY_SYNC_RECENT_SYNC_DAYS_LIMIT=1
WAHA_GOWS_DEVICE_HISTORY_SYNC_INITIAL_SYNC_MAX_MESSAGES_PER_CHAT=1
WAHA_LOCAL_STORE_BASE_DIR=/app/.sessions
EOF
  )
  chmod 600 "$file"
}

#  waha_key <file>: the API key in the env file
waha_key() { sed -n 's/^WAHA_API_KEY=//p' "$1" | tail -n 1; }

#  waha_publish <local|remote>: where Docker publishes WAHA's port. IPv4 only: the panel-only rule is an iptables
#  rule, and Docker would otherwise publish on IPv6 too, past it.
waha_publish() {
  if [[ "$1" == local ]]; then
    echo "-p 127.0.0.1:$WAHA_PORT:$WAHA_PORT"
  else
    echo "-p 0.0.0.0:$WAHA_PORT:$WAHA_PORT"
  fi
}

#  waha_run_args <local|remote>: the docker run arguments, one per line
waha_run_args() {
  local publish
  read -ra publish <<<"$(waha_publish "$1")"
  printf '%s\n' run -d --name "$WAHA_NAME" --restart unless-stopped --env-file "$WAHA_ENV" \
    -v "$WAHA_DATA:/app/.sessions" "${publish[@]}" "$WAHA_IMAGE"
}

#  waha_firewall_rules <panel ip>: Docker publishes ports past ufw, so the panel-only rule lives in DOCKER-USER.
#  Every earlier rule for the port goes first, also one for a panel address used before.
waha_firewall_rules() {
  cat <<EOF
#!/bin/sh
#  Only the ISPGrid panel may reach WAHA (deploy/waha/install.sh). Docker skips ufw for published ports.
iptables -S DOCKER-USER | grep -e '--dport $WAHA_PORT ' | sed 's/^-A /-D /' | while read -r rule; do
  # shellcheck disable=SC2086
  iptables \$rule
done
iptables -I DOCKER-USER 1 -p tcp --dport $WAHA_PORT -s $1 -j ACCEPT
iptables -I DOCKER-USER 2 -p tcp --dport $WAHA_PORT -j DROP
EOF
}

#  waha_fstab_line: the 3 GB volume WAHA's data lives on, so it can never fill the server's disk
waha_fstab_line() { echo "$WAHA_DISK $WAHA_DATA ext4 loop,nofail 0 2"; }

waha_volume() {
  if [[ ! -f "$WAHA_DISK" ]]; then
    fallocate -l "${WAHA_DISK_MB}M" "$WAHA_DISK" 2>/dev/null || truncate -s "${WAHA_DISK_MB}M" "$WAHA_DISK"
    chmod 600 "$WAHA_DISK"
    mkfs.ext4 -q -F "$WAHA_DISK"
  fi
  mkdir -p "$WAHA_DATA"
  grep -qF "$WAHA_DISK " /etc/fstab || waha_fstab_line >>/etc/fstab
  mountpoint -q "$WAHA_DATA" || mount "$WAHA_DATA"
}

waha_docker() {
  if ! command -v docker >/dev/null; then
    echo "Installing Docker (docker.io)..."
    DEBIAN_FRONTEND=noninteractive apt-get update -qq
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq docker.io >/dev/null
  fi
  systemctl enable -q --now docker
}

waha_firewall() {
  waha_firewall_rules "$1" >"$WAHA_FIREWALL"
  chmod 755 "$WAHA_FIREWALL"
  cat >"$WAHA_FIREWALL_UNIT" <<EOF
[Unit]
Description=Only the ISPGrid panel may reach WAHA
After=docker.service
PartOf=docker.service

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=$WAHA_FIREWALL

[Install]
WantedBy=docker.service
EOF
  systemctl daemon-reload
  systemctl enable -q ispgrid-waha-firewall
  systemctl restart ispgrid-waha-firewall
}

waha_main() {
  set -euo pipefail
  if [[ "${1:-}" == -h || "${1:-}" == --help ]]; then
    waha_usage
    return 0
  fi
  waha_args "$@" || return $?
  [[ $EUID -eq 0 ]] || { echo "Run as root: sudo bash install.sh $*" >&2; return 1; }
  local memory free mode=remote address
  memory=$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)
  if [[ -f "$WAHA_DISK" ]]; then
    free=$((WAHA_DISK_MB + 4096))
  else
    free=$(df -Pm /var/lib | awk 'NR == 2 { print $4 }')
  fi
  waha_preflight "$memory" "$free" || return 1
  [[ -n "$WAHA_LOCAL" ]] && mode=local

  echo "This installs WAHA ($WAHA_IMAGE) with Docker, keeps its data on a 3 GB volume at $WAHA_DATA and"
  if [[ "$mode" == local ]]; then
    echo "listens on 127.0.0.1:$WAHA_PORT only."
  else
    echo "lets only $WAHA_PANEL_IP connect to port $WAHA_PORT."
  fi

  waha_docker
  waha_volume
  waha_write_env "$WAHA_ENV"
  docker pull -q "$WAHA_IMAGE" >/dev/null
  docker rm -f "$WAHA_NAME" >/dev/null 2>&1 || true
  #  The panel-only rule goes in before the port opens.
  if [[ "$mode" == remote ]]; then
    waha_firewall "$WAHA_PANEL_IP"
  fi
  local run=()
  mapfile -t run < <(waha_run_args "$mode")
  docker "${run[@]}" >/dev/null

  if [[ "$mode" == local ]]; then
    echo "WAHA is running on http://127.0.0.1:$WAHA_PORT."
  else
    address=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{ for (i = 1; i < NF; i++) if ($i == "src") { print $(i + 1); exit } }')
    echo
    echo "WAHA address: http://${address:-THIS_SERVER_IP}:$WAHA_PORT"
    echo "API key: $(waha_key "$WAHA_ENV")"
    echo
    echo "Paste both into the panel: Notifications, Providers, WAHA. The key travels unencrypted over plain HTTP;"
    echo "put HTTPS in front of WAHA (a reverse proxy with a certificate) if the panel reaches it over the internet."
  fi
}

#  Run, unless sourced (the tests). Piped into bash (curl ... | sudo bash) it runs too.
if ! (return 0 2>/dev/null); then
  waha_main "$@"
  exit $?
fi
