#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
image=mtconnect/agent@sha256:e8b031c4dfc4f11084524a7fd44023fdb2ab99f92db4a14153d949d2c33086bd
run_agent() (
  export AGENT_JSON="$1"
  echo "Testing $2"
  address=$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s,false);')
  config=$(mktemp -d)
  cleanup() {
    if [[ -n "$id" ]]; then
      docker unpause "$id" >/dev/null 2>&1 || true
      docker rm -f "$id" >/dev/null 2>&1 || true
    fi
    rm -f "$config/agent.cfg" "$config/Devices.xml"
    rmdir "$config"
  }
  id=""
  trap cleanup EXIT
  cp tests/agent/{agent.cfg,Devices.xml} "$config/"
  if [[ -n "$1" ]]; then
    echo "JsonVersion = $1" >> "$config/agent.cfg"
  fi
  # The container runs as a different user on Linux. Only synthetic fixtures live here.
  chmod 755 "$config"
  chmod 644 "$config/agent.cfg" "$config/Devices.xml"
  id=$(docker run -d -p "$address:5000" -v "$config:/mtconnect/config:ro" "$image")
  export AGENT_ID="$id"
  export AGENT_URL="http://$address"
  if ! php tests/agent/scenarios.php; then
    docker logs --tail 30 "$id" >&2 || true
    exit 1
  fi
)
run_agent "" XML
run_agent 1 JSON-1
run_agent 2 JSON-2
