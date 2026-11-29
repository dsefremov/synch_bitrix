#!/usr/bin/env bash
# stands/stub.sh <stand> <add|update|delete|restore|echo|dead|heartbeat_age|replay|reset|caps|state> ['{"json":"аргументы"}'] — см. stands/stub.php
set -euo pipefail
NAME=${1:?}; ACTION=${2:-state}; ARGS=${3:-'{}'}; DOCKER=${DOCKER:-docker}
$DOCKER exec -i -u bitrix -e STUB_ACTION="$ACTION" -e STUB_ARGS="$ARGS" "${NAME}_php" php < "$(dirname "$0")/stub.php"
