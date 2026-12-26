#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
image=mtconnect/agent@sha256:e8b031c4dfc4f11084524a7fd44023fdb2ab99f92db4a14153d949d2c33086bd
address=$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s,false);')
id=$(docker run -d -p "$address:5000" -v "$PWD/tests/agent:/mtconnect/config:ro" "$image")
cleanup() {
  docker unpause "$id" >/dev/null 2>&1 || true
  docker rm -f "$id" >/dev/null 2>&1 || true
}
trap cleanup EXIT
export AGENT_ID="$id"
export AGENT_URL="http://$address"
php tests/agent/scenarios.php
