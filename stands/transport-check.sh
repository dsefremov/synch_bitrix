#!/usr/bin/env bash
# stands/transport-check.sh <stand> — коды ответа второго стенда на неподписанные/испорченные запросы
set -euo pipefail
NAME=${1:?}; DOCKER=${DOCKER:-docker}
$DOCKER exec -i -u bitrix "${NAME}_php" php < "$(dirname "$0")/transport-check.php"
