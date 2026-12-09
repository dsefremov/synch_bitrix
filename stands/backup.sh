#!/usr/bin/env bash
# Бэкап обоих стендов (файлы сайта + БД + каталог стенда с настройками) в /workspace/stands-backup/<дата>[-метка]/.
#   backup.sh [метка]            например: backup.sh after-restore
# Переменные: STANDS="b24a b24b", BACKUP_ROOT=/workspace/stands-backup, KEEP=5 (сколько последних бэкапов хранить; 0 — не удалять).
# Каталог бэкапа 700, файлы 600: в нём .settings.php/.bxdb с паролями. Секреты в вывод не печатаются.
set -euo pipefail
STANDS=${STANDS:-"b24a b24b"}; BACKUP_ROOT=${BACKUP_ROOT:-/workspace/stands-backup}
STANDS_DIR=${STANDS_DIR:-/workspace/b24-stands}; KEEP=${KEEP:-5}
HERE=$(cd "$(dirname "$0")" && pwd)
REPO_DIR=${REPO_DIR:-$([ -f "$HERE/setup.sh" ] && dirname "$HERE" || echo /workspace/repos/synch_bitrix)}
D="sudo -n docker"
NAME=$(date +%Y%m%d-%H%M)${1:+-$1}; OUT="$BACKUP_ROOT/$NAME"
mkdir -p "$OUT"; chmod 700 "$OUT"
echo "бэкап в $OUT"
{
  echo "created=$(date '+%F %T %Z')"
  echo "host=$(hostname)"
  echo "tasksync_repo_head=$(git -C "$REPO_DIR" rev-parse --short HEAD 2>/dev/null) ($(git -C "$REPO_DIR" rev-parse --abbrev-ref HEAD 2>/dev/null))"
} > "$OUT/MANIFEST.txt"
for S in $STANDS; do
    $D inspect "${S}_mysql" >/dev/null 2>&1 || { echo "[$S] контейнеры не запущены — пропуск" >&2; continue; }
    echo "[$S] БД"
    $D exec "${S}_mysql" sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines --triggers --databases bitrix 2>/dev/null' | gzip -1 > "$OUT/$S-db.sql.gz.part"
    [ "$(zcat "$OUT/$S-db.sql.gz.part" | tail -1 | grep -c 'Dump completed')" = 1 ] || { echo "[$S] дамп БД неполный" >&2; exit 1; }
    mv "$OUT/$S-db.sql.gz.part" "$OUT/$S-db.sql.gz"
    echo "[$S] файлы сайта (том ${S}_www_data, без модуля из репозитория)"
    VOL=$($D volume inspect "${S}_www_data" --format '{{.Mountpoint}}')
    sudo -n tar -C "$VOL" --exclude='./local/modules/dsefremov.tasksync' -czf "$OUT/$S-www.tar.gz.part" .
    sudo -n chown "$(id -u):$(id -g)" "$OUT/$S-www.tar.gz.part"; mv "$OUT/$S-www.tar.gz.part" "$OUT/$S-www.tar.gz"
    echo "[$S] каталог стенда без .git и sources (.env_*, .bxdb, пароли, compose, confs)"
    sudo -n tar -C "$STANDS_DIR" --exclude="$S/.git" --exclude="$S/sources" -czf "$OUT/$S-standdir.tar.gz" "$S"; sudo -n chown "$(id -u):$(id -g)" "$OUT/$S-standdir.tar.gz"
    V=$($D exec -u bitrix "${S}_php" php -r '
      $_SERVER["DOCUMENT_ROOT"]="/opt/www"; define("NO_KEEP_STATISTIC",true); define("NOT_CHECK_PERMISSIONS",true);
      require "/opt/www/bitrix/modules/main/include/prolog_before.php"; $o=[];
      foreach(["main","tasks","im","disk","rest","dsefremov.tasksync","efremoz.newyear"] as $m) $o[]=$m."=".(\Bitrix\Main\ModuleManager::isModuleInstalled($m)?\Bitrix\Main\ModuleManager::getVersion($m):"-");
      echo implode(" ",$o);' 2>/dev/null || echo "версии не прочитаны")
    echo "$S: $V" >> "$OUT/MANIFEST.txt"
done
# только свои файлы: в /workspace рядом могут временно появляться чужие служебные копии (*.box-store-snap-*)
F=(MANIFEST.txt); for S in $STANDS; do for k in db.sql.gz www.tar.gz standdir.tar.gz; do [ -f "$OUT/$S-$k" ] && F+=("$S-$k"); done; done
( cd "$OUT" && chmod 600 "${F[@]}" && sha256sum "${F[@]:1}" > SHA256SUMS && chmod 600 SHA256SUMS )
touch "$OUT/.complete"
ls -la "$OUT" | sed 1d
if [ "$KEEP" -gt 0 ]; then
    ls -1d "$BACKUP_ROOT"/2[0-9][0-9][0-9][01][0-9][0-3][0-9]-[0-9][0-9][0-9][0-9]* 2>/dev/null | sort | head -n -"$KEEP" | while read -r old; do
        echo "удаляю старый бэкап $old"; rm -rf "$old"; done
fi
echo "OK $OUT"
