#!/usr/bin/env bash
# Сквозная проверка сверки по хэшам (#30, ARCH 3.13.7) на двух стендах с задачами:
#   расхождения, которых поток событий не видит (правка в обход событий на стенде 2, запись dead на стенде 1),
#   ручной dry-run ничего не меняет; ночная сверка по расписанию (опция reconcile_at, cli/reconcile.php --hashes
#   --if-due — как из cron) находит расхождения, ставит их в «грязные» и запрашивает у пира, догонка обычным путём
#   выравнивает пару; повтор в тот же день не запускается; повторная сверка — 0 расхождений, «догнали»; живая
#   отправка идёт во время сверки; при resync_required сверка отказывает.
#   DOCKER="sudo docker" stands/e2e-reconcile.sh 2>&1 | tee e2e-reconcile.log
set -euo pipefail
cd "$(dirname "$0")"
. ./e2e-lib.sh
DOCKER=${DOCKER:-docker}; export DOCKER
A=b24a; B=b24b
step() { echo; echo "=== $(date +%H:%M:%S) $*"; }
t() { ./tasks.sh "$@"; }
q() { python3 -c "
import json,sys
raw=sys.stdin.read()
try: d=json.loads(raw)
except ValueError: sys.exit('не JSON: '+raw[:600])
print(eval(sys.argv[1]))" "$@"; }
work() { ./worker.sh "$1" "${@:2}"; }
cli() { $DOCKER exec -u bitrix "${1}_php" php -f "/opt/www/local/modules/dsefremov.tasksync/cli/$2.php" -- "${@:3}"; }
# в конвейере с okj: код выхода cli (status — 3 при алертах error) не должен обрывать сценарий (pipefail)
clij() { cli "$@" || true; }
FAILS=0
ok() { local what=$1 st=$2 expr=$3; shift 3; if [ "$(t "$st" state | q "bool($expr)" "$@")" = "True" ]; then echo "OK: $what"; else echo "FAIL: $what"; FAILS=$((FAILS+1)); fi; }
okj() { if [ "$(q "bool($2)")" = "True" ]; then echo "OK: $1"; else echo "FAIL: $1"; FAILS=$((FAILS+1)); fi; }
TS="[x for x in d['tasks'] if x['TITLE'].startswith('TS:')]"
titles() { t "$1" state | q "sorted(x['TITLE'] for x in $TS)"; }
rounds() { for _ in $(seq "${1:-3}"); do work $A >/dev/null || true; work $B >/dev/null || true; done; }
same() { [ "$(titles $A)" = "$(titles $B)" ]; }
down() { $DOCKER stop ${B}_nginx >/dev/null; }
up() { $DOCKER start ${B}_nginx >/dev/null; sleep 2; }
json_tail() { python3 -c "
import sys
for line in sys.stdin.read().splitlines():
    i=line.find('{')
    if ' reconcile-hashes ' in line and i>=0: print(line[i:])"; }

step "0. Чистое состояние; фоновые воркер и сверка cron сняты на время сценария"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap 'up >/dev/null 2>&1 || true; ./cron.sh $A $B >/dev/null' EXIT
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done
work $A --hello >/dev/null; work $B --hello >/dev/null

step "1. Общие задачи, пара выровнена"
G1=$(newtask $A '{"title":"TS: RC-1"}')
G2=$(newtask $A '{"title":"TS: RC-2"}')
newtask $B '{"title":"TS: RC-3 с B"}' >/dev/null
rounds 3
if same; then echo "OK: списки задач совпали: $(titles $A)"; else echo "FAIL: списки различаются"; FAILS=$((FAILS+1)); fi
clij $A reconcile --hashes --dry-run | json_tail | okj "dry-run на выровненной паре: 0 расхождений" "d['totals']['differ']==0 and d['dry_run']"

step "2. Расхождения, которых поток не видит"
t $B raw_title "{\"guid\":\"$G1\",\"title\":\"TS: RC-1 тихая правка B\"}" >/dev/null
echo "$B: название задачи RC-1 изменено напрямую в БД (событий нет)"
down
GD=$(newtask $A '{"title":"TS: RC-dead"}')
work $A >/dev/null || true
t $A dead | q "('dead', d['dead'])"
up
rounds 2
ok "$A: тихая правка $B потоком не пришла" $A "any(x['GUID']==sys.argv[2] and x['TITLE']=='TS: RC-1' for x in d['tasks'])" "$G1"
ok "$B: задачи RC-dead нет (запись dead)" $B "not any(x['TITLE']=='TS: RC-dead' for x in $TS)"

step "3. Ручной dry-run (CLI): видит расхождения, ничего не меняет"
clij $A reconcile --hashes --dry-run | json_tail | tee /tmp/e2e-reconcile-dry.json | okj "dry-run: task update ≥1 и create_on_peer ≥1" "d['dry_run'] and d['types']['task']['update']>=1 and d['types']['task']['create_on_peer']>=1"
q "{k: {kk: vv for kk, vv in v.items() if vv} for k, v in d['types'].items() if any(v.values())} | {'totals': d['totals']}" < /tmp/e2e-reconcile-dry.json
ok "$A: dry-run не тронул «грязные» (reconcile)" $A "not [x for x in d['dirty'] if x['REASON']=='reconcile']"
ok "$B: dry-run не тронул «грязные» (requested)" $B "not [x for x in d['dirty'] if x['REASON']=='requested']"

step "4. Ночная сверка по расписанию (cli/reconcile.php --hashes --if-due, как из cron)"
t $A option '{"name":"reconcile_at","value":""}' >/dev/null
OUT=$(cli $A reconcile --hashes --if-due 2>&1 || true)
if [ -z "$OUT" ]; then echo "OK: reconcile_at пусто — расписание выключено, прогона нет"; else echo "FAIL: прогон при выключенном расписании: $OUT"; FAILS=$((FAILS+1)); fi
AT=$($DOCKER exec -u bitrix ${A}_php php -r 'echo date("H:i", time() - 60);')
t $A option "{\"name\":\"reconcile_at\",\"value\":\"$AT\"}" >/dev/null
echo "reconcile_at=$AT (минуту назад по часам стенда)"
clij $A reconcile --hashes --if-due | tee /tmp/e2e-reconcile-night.log | json_tail | okj "ночная сверка: нашла расхождения, в догонку и запрос пиру" "not d['dry_run'] and d['totals']['differ']>=2 and d['queued_here']>=1 and d['requested_peer']>=1"
cat /tmp/e2e-reconcile-night.log
ok "$A: прогон в журнале b_tasksync_run (cron, done)" $A "d['runs'][0]['triggered_by']=='cron' and d['runs'][0]['status']=='done' and d['runs'][0]['differ']>=2"
ok "$A: расхождения — в «грязных» (reconcile)" $A "len([x for x in d['dirty'] if x['REASON']=='reconcile'])>=2"
ok "$B: запрошенное пиром — в «грязных» (requested)" $B "len([x for x in d['dirty'] if x['REASON']=='requested'])>=1"
ok "$A: сигнал reconcile_diff" $A "any(x['CODE']=='reconcile_diff' for x in d['signals'])"
OUT=$(cli $A reconcile --hashes --if-due 2>&1 || true)
if [ -z "$OUT" ]; then echo "OK: повтор в тот же день не запускается"; else echo "FAIL: повторный ночной прогон: $OUT"; FAILS=$((FAILS+1)); fi

step "5. Догонка обычным путём выравнивает пару"
rounds 3
ok "$B: задача RC-dead доехала (страховка после dead)" $B "any(x['TITLE']=='TS: RC-dead' for x in $TS)"
ok "$A: тихая правка $B доехала" $A "any(x['GUID']==sys.argv[2] and x['TITLE']=='TS: RC-1 тихая правка B' for x in d['tasks'])" "$G1"
if same; then echo "OK: списки задач совпали: $(titles $A)"; else echo "FAIL: списки различаются: $(titles $A) / $(titles $B)"; FAILS=$((FAILS+1)); fi
ok "$A: «грязных» не осталось" $A "not d['dirty']"
ok "$B: «грязных» не осталось" $B "not d['dirty']"
clij $B reconcile --hashes | json_tail | okj "сверка со стенда 2: 0 расхождений (сверка запускается с любого стенда)" "d['totals']['differ']==0"
clij $A reconcile --hashes | json_tail | okj "повторная сверка со стенда 1: 0 расхождений" "d['totals']['differ']==0"
work $A >/dev/null || true
clij $A status | tee /tmp/e2e-reconcile-status.json | okj "cli/status.php: «догнали» (отставание 0, очереди пусты, хэши совпали)" "d['caught_up'] and d['hashes_match']"
q "(d['state'], d['dead_letter'], [a['code'] for a in d['alerts']])" < /tmp/e2e-reconcile-status.json

step "6. Сверка не блокирует живую отправку"
cli $A reconcile --hashes > /tmp/e2e-reconcile-bg.log 2>&1 &
RP=$!
GL=$(newtask $A '{"title":"TS: RC-живой поток"}')
OUT=$(work $A 2>&1 || true); echo "$OUT" | head -3
wait $RP || true
echo "сверка в фоне: $(json_tail < /tmp/e2e-reconcile-bg.log | head -c 200)"
work $B >/dev/null || true
ok "$B: задача, созданная во время сверки, доехала" $B "any(x['TITLE']=='TS: RC-живой поток' for x in $TS)"

step "7. resync_required — сверка отказывает (нужна пересинхронизация)"
cli $B resync epoch --reset >/dev/null
work $B --hello >/dev/null || true; work $A --hello >/dev/null || true
OUT=$(cli $A reconcile --hashes 2>&1 || true); echo "$OUT"
if grep -q 'resync_required' <<<"$OUT"; then echo "OK: сверка при resync_required отказывает"; else echo "FAIL: сверка при resync_required"; FAILS=$((FAILS+1)); fi
cli $A resync plan >/dev/null && cli $A resync apply >/dev/null
rounds 2
ok "$A: resync_required снят пересинхронизацией" $A "not d['pair'].get('resync_required',0)"
t $A option '{"name":"reconcile_at","value":"03:30"}' >/dev/null

echo
if [ "$FAILS" -eq 0 ]; then echo "ИТОГ: всё OK"; else echo "ИТОГ: FAIL=$FAILS"; exit 1; fi
