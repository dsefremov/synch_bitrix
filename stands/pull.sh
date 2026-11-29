#!/usr/bin/env bash
# Включить Push-сервер стенда: stands/pull.sh <stand> <http-порт> (см. pull.php).
# Ключ — из .env_push каталога стенда: через stdin во временный файл контейнера (права 600), не печатается.
set -euo pipefail
cd "$(dirname "$0")"
DOCKER=${DOCKER:-docker}
STAND=${1:?}; PORT=${2:?}
ROOT=${STANDS_ROOT:-/workspace/b24-stands}
sed -n 's/^PUSH_SECURITY_KEY=//p' "$ROOT/$STAND/.env_push" | $DOCKER exec -i -u bitrix "${STAND}_php" sh -c 'umask 077; cat > /tmp/tasksync-pull.key'
$DOCKER exec -i -u bitrix -e STAND_PORT="$PORT" "${STAND}_php" php < pull.php
