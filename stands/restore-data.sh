#!/usr/bin/env bash
# Заливает в уже поднятый стенд файлы сайта (tar тома www) и БД (mysqldump gz) из каталога бэкапа.
#   restore-data.sh <стенд> <каталог бэкапа>
# В каталоге ожидаются <стенд>-www.tar.gz и <стенд>-db.sql.gz. Пароли берутся из файлов стенда, в вывод не печатаются.
set -euo pipefail
S=${1:?stand}; B=${2:?backup dir}
STANDS_DIR=${STANDS_DIR:-/workspace/b24-stands}
D="sudo -n docker"
WWW_TAR="$B/$S-www.tar.gz"; DB_GZ="$B/$S-db.sql.gz"
[ -f "$WWW_TAR" ] && [ -f "$DB_GZ" ] || { echo "нет $WWW_TAR или $DB_GZ" >&2; exit 1; }
VOL=$($D volume inspect "${S}_www_data" --format '{{.Mountpoint}}')

echo "[$S] ожидание MySQL"
for i in $(seq 1 90); do
    $D exec "${S}_mysql" sh -c 'mysqladmin -uroot -p"$MYSQL_ROOT_PASSWORD" ping >/dev/null 2>&1' && break; sleep 2
done

echo "[$S] файлы сайта: очистка тома и распаковка $(basename "$WWW_TAR")"
# точку монтирования модуля из репозитория (local/modules/dsefremov.tasksync, bind ro) не трогаем
sudo -n find "$VOL" -mindepth 1 -maxdepth 1 ! -name local -exec rm -rf {} +
sudo -n find "$VOL/local" -mindepth 1 -maxdepth 1 ! -name modules -exec rm -rf {} + 2>/dev/null || true
sudo -n find "$VOL/local/modules" -mindepth 1 -maxdepth 1 ! -name dsefremov.tasksync -exec rm -rf {} + 2>/dev/null || true
sudo -n tar -xzf "$WWW_TAR" -C "$VOL" --exclude='./local/modules/dsefremov.tasksync' --exclude='./local/modules/dsefremov.tasksync/*'
# php-fpm в контейнере работает от bitrix (979): иначе ядро не обновить и upload не писать
sudo -n chown -R 979:979 "$VOL"

echo "[$S] БД: пересоздание и импорт $(basename "$DB_GZ")"
# имя БД, логин и пароль сайта — из восстановленного bitrix/.settings.php (а не из .bxdb: они обязаны совпадать с ядром)
SETTINGS_PHP='$s=include "/opt/www/bitrix/.settings.php"; $c=$s["connections"]["value"]["default"];'
DBN=$($D exec -u bitrix "${S}_php" php -r "$SETTINGS_PHP"' echo $c["database"];')
DBU=$($D exec -u bitrix "${S}_php" php -r "$SETTINGS_PHP"' echo $c["login"];')
$D exec -i -e DBN="$DBN" "${S}_mysql" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE IF EXISTS \`$DBN\`; CREATE DATABASE \`$DBN\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" 2>&1 | grep -v Warning || true'
zcat "$DB_GZ" | $D exec -i -e DBN="$DBN" "${S}_mysql" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$DBN" 2>&1 | grep -v Warning || true'
# пользователь БД сайта с паролем из .settings.php; SQL собирается в php и идёт в mysql через pipe, пароль не печатается
$D exec -u bitrix "${S}_php" php -r "$SETTINGS_PHP"' $u=$c["login"]; $p=$c["password"]; $d=$c["database"];
  foreach([$u,$p,$d] as $v) if(preg_match("/[\\x27\\\\`]/",$v)){fwrite(STDERR,"недопустимый символ в настройках БД\n"); exit(2);}
  echo "CREATE USER IF NOT EXISTS \x27$u\x27@\x27%\x27 IDENTIFIED BY \x27$p\x27; ALTER USER \x27$u\x27@\x27%\x27 IDENTIFIED BY \x27$p\x27; GRANT ALL PRIVILEGES ON `$d`.* TO \x27$u\x27@\x27%\x27; FLUSH PRIVILEGES;";' \
  | $D exec -i "${S}_mysql" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" 2>&1 | grep -v Warning || true'
$D exec -e DBN="$DBN" "${S}_mysql" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$DBN" -N -e "select concat(\"tables=\",count(*)) from information_schema.tables where table_schema=\"$DBN\"" 2>/dev/null'
echo "[$S] готово"
