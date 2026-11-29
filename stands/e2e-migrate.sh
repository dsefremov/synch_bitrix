#!/usr/bin/env bash
# Обновление модуля 0.1.x → текущая версия без переустановки (ADR-023): реестр сохраняется, повтор идемпотентен.
# На стенде B: данные модуля выгружаются, модуль ставится штатным установщиком версии 0.1.x (git archive ec78fc1),
# данные возвращаются в таблицы 0.1.x, затем cli/migrate.php дважды. Эталон формы схемы и подписок — стенд A
# (свежая установка текущей версии). Потом воркер B работает с A как обычно.
#   DOCKER="sudo docker" stands/e2e-migrate.sh 2>&1 | tee e2e-migrate.log
set -euo pipefail
cd "$(dirname "$0")"
DOCKER=${DOCKER:-docker}; export DOCKER
A=b24a; B=b24b; OLD_REV=${OLD_REV:-ec78fc1}
# выгрузка данных хранится вне /tmp: при сбое между удалением и возвратом её можно вернуть вручную (import)
KEEP=${KEEP:-/workspace/scratch/e2e-migrate}; mkdir -p "$KEEP"
TMP=$(mktemp -d); trap 'rm -rf "$TMP"; ./cron.sh $B >/dev/null' EXIT
step() { echo; echo "=== $(date +%H:%M:%S) $*"; }
mig() { local s=$1 act=$2; shift 2; $DOCKER exec -i -u bitrix -e MIGRATE_ACTION="$act" "$@" "${s}_php" php < migrate.php; }
FAILS=0
check() { if python3 -c "import json,sys; a=json.load(open(sys.argv[1])); b=json.load(open(sys.argv[2])); sys.exit(0 if ($3) else 1)" "$1" "$2"; then echo "OK: $4"; else echo "FAIL: $4"; FAILS=$((FAILS+1)); fi; }

step "0. Воркер cron на $B снят; выгрузка данных модуля $B"
$DOCKER exec -u root ${B}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
while $DOCKER exec ${B}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
mig $B export > "$KEEP/data-$B.json"; cp "$KEEP/data-$B.json" "$TMP/data.json"
python3 -c "import json,sys; d=json.load(open(sys.argv[1])); sys.exit(0 if d.get('b_tasksync_guid') else 'реестр $B пуст: сначала e2e-tasks/e2e-entities')" "$TMP/data.json"
python3 -c "import json,sys; d=json.load(open(sys.argv[1])); print({t[11:]: len(r) for t, r in d.items()})" "$TMP/data.json"

step "1. Модуль $B: удалить текущую версию и поставить 0.1.x ($OLD_REV) её собственным установщиком"
./module.sh $B uninstall
git -C .. archive "$OLD_REV" local/modules/dsefremov.tasksync | tar -x -C "$TMP"
# /tmp контейнера — tmpfs, docker cp туда не пишет: копия через tar в stdin
$DOCKER exec -u bitrix ${B}_php sh -c 'rm -rf /tmp/tasksync-old && mkdir -p /tmp/tasksync-old'
tar -C "$TMP/local/modules/dsefremov.tasksync" -c . | $DOCKER exec -i -u bitrix ${B}_php tar -x -C /tmp/tasksync-old
mig $B old_install -e OLD_DIR=/tmp/tasksync-old
$DOCKER exec -i -u bitrix ${B}_php sh -c 'cat > /tmp/tasksync-data.json' < "$TMP/data.json"
mig $B import -e IMPORT_FILE=/tmp/tasksync-data.json
mig $B fingerprint > "$TMP/f0.json"
python3 -c "import json,sys; f=json.load(open(sys.argv[1])); print('0.1.x: таблиц', len(f['shape']), 'подписок', len(f['events']), 'schema_version', f['schema_version'], 'реестр', f['data']['b_tasksync_guid'])" "$TMP/f0.json"
mig $A fingerprint > "$TMP/ref.json"
if python3 -c "import json,sys; f=json.load(open(sys.argv[1])); sys.exit(0 if f['schema_version'] is None and len(f['events'])==0 and 'b_tasksync_file_job' not in f['shape'] else 1)" "$TMP/f0.json"; then echo "OK: $B на схеме 0.1.x (нет номера схемы, подписок и таблиц этапа 3)"; else echo "FAIL: $B не на 0.1.x"; FAILS=$((FAILS+1)); fi

step "2. Миграция $B: php cli/migrate.php (первый прогон)"
$DOCKER exec -u bitrix ${B}_php php -f /opt/www/local/modules/dsefremov.tasksync/cli/migrate.php
mig $B fingerprint > "$TMP/f1.json"
python3 -c "import json,sys; f=json.load(open(sys.argv[1])); print('после: таблиц', len(f['shape']), 'подписок', len(f['events']), 'schema_version', f['schema_version'], 'агент', f['agent'], 'реестр', f['data']['b_tasksync_guid'])" "$TMP/f1.json"
check "$TMP/f0.json" "$TMP/f1.json" "all(b['data'][t]==a['data'][t] for t in a['data'] if t!='b_tasksync_cursor')" "данные всех таблиц 0.1.x сохранены (число строк и sha256 GUID/строк)"
check "$TMP/f0.json" "$TMP/f1.json" "a['data']['b_tasksync_guid']['rows']>0 and a['data']['b_tasksync_guid']==b['data']['b_tasksync_guid']" "реестр GUID: те же записи и GUID"
check "$TMP/ref.json" "$TMP/f1.json" "a['shape']==b['shape']" "форма схемы = свежая установка на $A (таблицы, колонки, индексы)"
check "$TMP/ref.json" "$TMP/f1.json" "a['events']==b['events'] and len(b['events'])>0" "подписки = свежая установка на $A"
check "$TMP/ref.json" "$TMP/f1.json" "b['schema_version']==a['schema_version'] and b['schema_version'] is not None and b['agent']" "номер схемы как у $A, агент воркера есть"

step "3. Повторный прогон — идемпотентность"
$DOCKER exec -u bitrix ${B}_php php -f /opt/www/local/modules/dsefremov.tasksync/cli/migrate.php | tee "$TMP/m2.log"
mig $B fingerprint > "$TMP/f2.json"
check "$TMP/f1.json" "$TMP/f2.json" "a==b" "второй прогон ничего не изменил (данные, схема, подписки)"
if grep -q "изменений нет" "$TMP/m2.log"; then echo "OK: cli/migrate.php: «изменений нет»"; else echo "FAIL: второй прогон что-то сделал"; FAILS=$((FAILS+1)); fi

step "4. Воркер $B после обновления работает с $A"
./worker.sh $B --hello | tee "$TMP/w.log"
if grep -q "worker $B" "$TMP/w.log" && ! grep -qi "ошибка\|exception\|fatal" "$TMP/w.log"; then echo "OK: воркер $B прошёл"; else echo "FAIL: воркер $B"; FAILS=$((FAILS+1)); fi

echo
if [ "$FAILS" -eq 0 ]; then echo "ИТОГ: все проверки OK"; else echo "ИТОГ: FAIL=$FAILS"; exit 1; fi
