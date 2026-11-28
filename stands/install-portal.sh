#!/usr/bin/env bash
# Ставит «1С-Битрикс24: Корпоративный портал» (пробная версия, без ключа) в уже поднятый стенд.
#   stands/install-portal.sh b24a 8588
# 1) скачивает дистрибутив portal/bitrix24_encode.tar.gz (тот же URL, что у официального bitrixsetup.php)
#    в ${STANDS_DIR}/distr один раз; 2) распаковывает в том www_data от пользователя bitrix;
# 3) создаёт БД и пользователя; 4) проходит мастер установки по HTTP (stands/install_wizard.py).
# Пароли БД и администратора — случайные, в каталоге стенда (600), в вывод не печатаются.
set -euo pipefail
NAME=${1:?name}; HTTP_PORT=${2:?http_port}
STANDS_DIR=${STANDS_DIR:-/workspace/b24-stands}
DOCKER=${DOCKER:-docker}
DIR="$STANDS_DIR/$NAME"; REPO_DIR=$(cd "$(dirname "$0")/.." && pwd)
DISTR="$STANDS_DIR/distr/bitrix24_encode.tar.gz"
mkdir -p "$STANDS_DIR/distr"
[ -s "$DISTR" ] || curl -fL -o "$DISTR" https://www.1c-bitrix.ru/download/portal/bitrix24_encode.tar.gz

if ! $DOCKER exec -u bitrix "${NAME}_php" test -f /opt/www/bitrix/modules/main/include.php; then
    $DOCKER exec -i -u bitrix "${NAME}_php" tar xzf - -C /opt/www < "$DISTR"
fi
# /opt/www/local создан docker-ом под монтирование модуля (root): отдаём bitrix
$DOCKER run --rm -v "${NAME}_www_data:/opt/www" alpine:3 chown 979:979 /opt/www/local /opt/www/local/modules

umask 077
[ -f "$DIR/.bxdb" ] || printf 'DB_NAME=bitrix\nDB_USER=bitrix\nDB_PASSWORD=%s\n' \
    "$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)" > "$DIR/.bxdb"
umask 022
set -a; . "$DIR/.bxdb"; set +a
for i in $(seq 1 60); do $DOCKER exec "${NAME}_mysql" sh -c 'mysqladmin -uroot -p"$MYSQL_ROOT_PASSWORD" ping' >/dev/null 2>&1 && break; sleep 2; done
$DOCKER exec -i "${NAME}_mysql" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"' 2>/dev/null <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'%' IDENTIFIED BY '$DB_PASSWORD';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'%';
SQL

HTTP_PORT=$HTTP_PORT HOST_ADDR=${HOST_ADDR:-$(hostname -I | awk '{print $1}')} DB_HOST=mysql \
BX_ADMIN_PASSWORD_FILE="$DIR/.bx-admin-password" BX_ADMIN_EMAIL="admin@$NAME.test" \
    python3 "$REPO_DIR/stands/install_wizard.py"
"$REPO_DIR/stands/configure.sh" "$NAME"
