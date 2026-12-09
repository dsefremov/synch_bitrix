#!/usr/bin/env bash
# Восстановление обоих стендов synch_bitrix (b24a, b24b) из бэкапа одной командой:
#   /workspace/stands-backup/scripts/restore.sh [каталог бэкапа]   (копия в репозитории: stands/restore.sh)     (по умолчанию — последний полный в /workspace/stands-backup)
# Делает: Docker (установка из apt, запуск dockerd без systemd) → firewall (stands/firewall.sh) → каталоги стендов
# (из бэкапа, если пропали) → снос старых контейнеров и томов стенда → stands/setup.sh → файлы + БД из бэкапа →
# stands/trust.sh → stands/pair.sh (ключ HMAC из /workspace/b24-stands/pair) → stands/cron.sh → epoch_marker_path →
# перезапуск push → проверки. Секреты (ключ лицензии, HMAC, пароли) не печатаются.
# Переменные: STANDS_DIR=/workspace/b24-stands REPO_DIR=/workspace/repos/synch_bitrix BACKUP_ROOT=/workspace/stands-backup
#   PAIR_KEY_ID=k23 (по умолчанию — самый свежий ключ формата pair.sh в $STANDS_DIR/pair), KEEP_VOLUMES=1 — не сносить тома.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
BACKUP_ROOT=${BACKUP_ROOT:-/workspace/stands-backup}
STANDS_DIR=${STANDS_DIR:-/workspace/b24-stands}; export STANDS_DIR
# скрипты stands/*.sh: если restore.sh лежит в stands/ репозитория — этот репозиторий, иначе рабочая копия synch_bitrix
REPO_DIR=${REPO_DIR:-$([ -f "$HERE/setup.sh" ] && dirname "$HERE" || echo /workspace/repos/synch_bitrix)}
ENV_DOCKER_REPO=https://github.com/bitrix-tools/env-docker.git; ENV_DOCKER_COMMIT=${ENV_DOCKER_COMMIT:-95e6f9b}
EPOCH_MARKER=${EPOCH_MARKER:-/opt/.bx_temp/dsefremov.tasksync/epoch.json}
declare -A PORTS=([b24a]="8588 8589 10.10.10.0/24" [b24b]="8688 8689 10.10.11.0/24")
STANDS=(b24a b24b)
log() { echo "[$(date +%T)] $*"; }
unset DOCKER_HOST; export DOCKER="sudo -n docker"; D=$DOCKER

# целый бэкап: есть .complete, db и www обоих стендов, нет *.part, сходятся SHA256SUMS
intact() { local d=$1 S
    [ -f "$d/.complete" ] && [ -f "$d/SHA256SUMS" ] || return 1
    ls "$d"/*.part >/dev/null 2>&1 && return 1
    for S in "${STANDS[@]}"; do [ -f "$d/$S-www.tar.gz" ] && [ -f "$d/$S-db.sql.gz" ] || return 1; done
    ( cd "$d" && sha256sum --quiet -c SHA256SUMS ) >/dev/null 2>&1
}
if [ -n "${1:-}" ]; then
    B=$(cd "$1" && pwd); intact "$B" || { echo "бэкап $B неполный или повреждён" >&2; exit 1; }
else   # самый свежий ЦЕЛЫЙ (неполные и битые пропускаются)
    B=""
    for d in $(ls -1d "$BACKUP_ROOT"/2[0-9][0-9][0-9]*/ 2>/dev/null | sed 's#/$##' | sort -r); do
        if intact "$d"; then B=$d; break; else echo "пропуск: $d — неполный или повреждён" >&2; fi
    done
    [ -n "$B" ] || { echo "нет целого бэкапа в $BACKUP_ROOT" >&2; exit 1; }
fi
log "бэкап: $B"; sed 's/^/    /' "$B/MANIFEST.txt" 2>/dev/null || true
[ -d "$REPO_DIR/stands" ] || { echo "нет $REPO_DIR/stands (репозиторий synch_bitrix)" >&2; exit 1; }
PAIR_KEY_ID=${PAIR_KEY_ID:-$(for f in $(ls -1t "$STANDS_DIR"/pair/*.secret 2>/dev/null); do grep -qxE '[0-9a-f]{64}' "$f" && { basename "$f" .secret; break; }; done)}
[ -n "$PAIR_KEY_ID" ] || { echo "нет ключа HMAC пары в $STANDS_DIR/pair (*.secret, 64 hex) — восстановить файл ключа или создать новый: stands/pair.sh b24a b24b <id>" >&2; exit 1; }

log "1. Docker"
if ! command -v docker >/dev/null || ! sudo -n docker compose version >/dev/null 2>&1; then
    sudo -n apt-get update -qq
    sudo -n env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq docker.io docker-compose iptables >/dev/null
fi
if ! $D info >/dev/null 2>&1; then
    if command -v systemctl >/dev/null && [ -d /run/systemd/system ]; then sudo -n systemctl start docker
    else sudo -n sh -c 'nohup dockerd --host=unix:///var/run/docker.sock >>/var/log/dockerd.log 2>&1 &'; fi
    for i in $(seq 60); do $D info >/dev/null 2>&1 && break; sleep 2; done
fi
$D info >/dev/null || { echo "dockerd не запустился (см. /var/log/dockerd.log)" >&2; exit 1; }
log "   $($D version --format 'docker {{.Server.Version}}'), $($D compose version --short 2>/dev/null | sed 's/^/compose /')"

log "2. firewall (FORWARD для br-b24+)"
sudo -n "$REPO_DIR/stands/firewall.sh" >/dev/null && log "   правила DOCKER-USER на месте"

log "3. каталоги стендов"
for S in "${STANDS[@]}"; do
    DIR="$STANDS_DIR/$S"
    if [ ! -f "$DIR/.env_mysql" ] && [ -f "$B/$S-standdir.tar.gz" ]; then
        log "   $S: каталог из бэкапа"; mkdir -p "$STANDS_DIR"; sudo -n tar -C "$STANDS_DIR" -xzf "$B/$S-standdir.tar.gz"
        sudo -n chown -R "$(id -u):$(id -g)" "$DIR"
    fi
    if [ -d "$DIR" ] && [ ! -d "$DIR/.git" ]; then
        log "   $S: env-docker $ENV_DOCKER_COMMIT (git clone) поверх файлов из бэкапа"
        T=$(mktemp -d); git clone -q "$ENV_DOCKER_REPO" "$T/e"; git -C "$T/e" -c advice.detachedHead=false checkout -q "$ENV_DOCKER_COMMIT"
        cp -an "$T/e/." "$DIR/"; rm -rf "$T"
    fi
done

for S in "${STANDS[@]}"; do
    log "4. $S: снос старых контейнеров${KEEP_VOLUMES:+ (тома оставляем)}"
    if [ -f "$STANDS_DIR/$S/docker-compose.yml" ]; then
        if [ -n "${KEEP_VOLUMES:-}" ]; then V=""; else V="-v"; fi
        ( cd "$STANDS_DIR/$S" && $D compose down $V >/dev/null 2>&1 || true )
    fi
    log "5. $S: stands/setup.sh ${PORTS[$S]}"
    "$REPO_DIR/stands/setup.sh" "$S" ${PORTS[$S]} 2>&1 | tail -1
    log "6. $S: файлы и БД"
    "$HERE/restore-data.sh" "$S" "$B" 2>&1 | sed 's/^/    /'
done

log "6b. схема модуля (cli/migrate.php) и configure.sh"
for S in "${STANDS[@]}"; do
    $D exec -u bitrix "${S}_php" php -f /opt/www/local/modules/dsefremov.tasksync/cli/migrate.php 2>&1 | tail -1 | sed "s/^/    $S: /"
    "$REPO_DIR/stands/configure.sh" "$S" 2>&1 | sed 's/^/    /'
done
log "7. trust.sh (HTTPS между стендами)"
"$REPO_DIR/stands/trust.sh" "${STANDS[@]}" 2>&1 | tail -1
log "8. pair.sh (ключ $PAIR_KEY_ID; IP пира в сети b24sync могли смениться)"
SIGN_KEY=$PAIR_KEY_ID "$REPO_DIR/stands/pair.sh" b24a b24b "$PAIR_KEY_ID" 2>&1 | sed -E 's/^/    /'
log "9. cron.sh (воркер, ночная сверка, агенты портала)"
"$REPO_DIR/stands/cron.sh" "${STANDS[@]}" 2>&1 | sed 's/^/    /'

log "10. epoch_marker_path=$EPOCH_MARKER, кеш, push"
for S in "${STANDS[@]}"; do
    for c in php cron; do $D exec -u bitrix "${S}_$c" mkdir -p "$(dirname "$EPOCH_MARKER")"; done
    $D exec -u bitrix -e M="$EPOCH_MARKER" "${S}_php" php -r '
      $_SERVER["DOCUMENT_ROOT"]="/opt/www"; define("NO_KEEP_STATISTIC",true); define("NOT_CHECK_PERMISSIONS",true);
      require "/opt/www/bitrix/modules/main/include/prolog_before.php";
      \Bitrix\Main\Config\Option::set("dsefremov.tasksync","epoch_marker_path",getenv("M"));'
    $D exec -u bitrix "${S}_php" sh -c 'rm -rf /opt/www/bitrix/managed_cache/* /opt/www/bitrix/cache/* /opt/www/bitrix/stack_cache/*'
    $D restart "${S}_push_pub" "${S}_push_sub" >/dev/null
done

log "11. проверки"
sleep 5
FAIL=0
for S in "${STANDS[@]}"; do
    P=${PORTS[$S]%% *}; C=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$P/")
    PEER=$([ "$S" = b24a ] && echo b24b || echo b24a)
    X=$($D exec -u bitrix "${S}_php" php -r '$c=curl_init("https://'"$PEER"'.test/"); curl_setopt($c,CURLOPT_RETURNTRANSFER,1); curl_exec($c); echo curl_getinfo($c,CURLINFO_HTTP_CODE);')
    V=$($D exec -u bitrix "${S}_php" php -r '
      $_SERVER["DOCUMENT_ROOT"]="/opt/www"; define("NO_KEEP_STATISTIC",true); define("NOT_CHECK_PERMISSIONS",true);
      require "/opt/www/bitrix/modules/main/include/prolog_before.php"; $o=[];
      foreach(["main","tasks","im","disk","dsefremov.tasksync","efremoz.newyear"] as $m) $o[]=$m."=".(\Bitrix\Main\ModuleManager::isModuleInstalled($m)?\Bitrix\Main\ModuleManager::getVersion($m):"-");
      echo implode(" ",$o), " epoch_marker_path=", \Bitrix\Main\Config\Option::get("dsefremov.tasksync","epoch_marker_path","");' 2>/dev/null)
    log "   $S: http://127.0.0.1:$P → $C; php → https://$PEER.test → $X; $V"
    [ "$C" = 200 ] && [ "$X" = 200 ] || FAIL=1
done
[ $FAIL = 0 ] && log "ГОТОВО: стенды восстановлены из $B" || { log "ЕСТЬ ОШИБКИ (см. выше)"; exit 1; }
