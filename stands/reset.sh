#!/usr/bin/env bash
# Полностью пересоздаёт стенд (контейнеры И тома: БД, файлы сайта, сертификаты) и ставит портал заново.
# Нужен при истечении пробной лицензии (30 дней) или порче стенда.
#   stands/reset.sh b24a 8588 8589 10.10.10.0/24
set -euo pipefail
NAME=${1:?}; HTTP=${2:?}; HTTPS=${3:?}; SUBNET=${4:?}
STANDS_DIR=${STANDS_DIR:-/workspace/b24-stands}; DOCKER=${DOCKER:-docker}
HERE=$(cd "$(dirname "$0")" && pwd)
if [ -d "$STANDS_DIR/$NAME" ]; then (cd "$STANDS_DIR/$NAME" && $DOCKER compose down -v); fi
rm -f "$STANDS_DIR/$NAME/.bxdb" "$STANDS_DIR/$NAME/.bx-admin-password"
"$HERE/setup.sh" "$NAME" "$HTTP" "$HTTPS" "$SUBNET"
"$HERE/install-portal.sh" "$NAME" "$HTTP"
