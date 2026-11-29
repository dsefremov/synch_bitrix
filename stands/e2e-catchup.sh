#!/usr/bin/env bash
# Сквозная проверка догонки и пересинхронизации (#28, #29) на двух стендах с задачами:
#   уровень 0 — стенд 2 недоступен, после возврата всё доходит; уровень 1 — outbox сверх лимита урезан, GUID в списке
#   «грязных», после возврата текущее состояние догружено; dead letter — список, повтор, закрытие (cli/deadletter.php);
#   уровень 2 — ручной сброс эпохи и восстановление БД стенда 2 из бэкапа: пара останавливается, dry-run, apply,
#   корзины хэшей совпали, живой поток идёт дальше.
#   DOCKER="sudo docker" stands/e2e-catchup.sh 2>&1 | tee e2e-catchup.log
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
FAILS=0
ok() { local what=$1 st=$2 expr=$3; shift 3; if [ "$(t "$st" state | q "bool($expr)" "$@")" = "True" ]; then echo "OK: $what"; else echo "FAIL: $what"; FAILS=$((FAILS+1)); fi; }
okj() { if [ "$(q "bool($2)")" = "True" ]; then echo "OK: $1"; else echo "FAIL: $1"; FAILS=$((FAILS+1)); fi; }
TS="[x for x in d['tasks'] if x['TITLE'].startswith('TS:')]"
titles() { t "$1" state | q "sorted(x['TITLE'] for x in $TS)"; }
rounds() { for _ in $(seq "${1:-3}"); do work $A >/dev/null || true; work $B >/dev/null || true; done; }
same() { [ "$(titles $A)" = "$(titles $B)" ]; }
down() { $DOCKER stop ${B}_nginx >/dev/null; }
up() { $DOCKER start ${B}_nginx >/dev/null; sleep 2; }

step "0. Чистое состояние; фоновый воркер cron снят на время сценария"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap 'up >/dev/null 2>&1 || true; ./cron.sh $A $B >/dev/null' EXIT
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done
work $A --hello >/dev/null; work $B --hello >/dev/null
ok "$A: restore_epoch задан, resync_required нет" $A "d['pair'].get('restore_epoch',0)>0 and not d['pair'].get('resync_required',0)"
ok "$B: эпоха $A известна по hello" $B "d['pair'].get('peer_restore_epoch:$A',0)>0"

step "1. Уровень 0: $B недоступен — записи ждут в outbox, после возврата доходят"
down
for i in 1 2 3; do newtask $A "{\"title\":\"TS: L0-$i\"}" >/dev/null; done
work $A || true
ok "$A: записи не отправлены (pending)" $A "sum(o['STATUS']=='pending' for o in d['outbox'])>=3"
up
echo "пауза 37 с: повтор после backoff 30 с ±20 %"; sleep 37
rounds 3
echo "$B: $(titles $B)"
ok "$B: все задачи L0 доехали" $B "sorted(x['TITLE'] for x in $TS)==['TS: L0-1','TS: L0-2','TS: L0-3']"
ok "$A: в outbox нет неотправленных" $A "not [o for o in d['outbox'] if o['STATUS'] in ('pending','waiting_dep')]"

step "2. Уровень 1: лимит outbox 10 строк (минимум опции), $B недоступен — сверх лимита урезано, GUID в «грязных»"
t $A option '{"name":"outbox_max_rows","value":"10"}' >/dev/null
down
for i in $(seq 14); do newtask $A "{\"title\":\"TS: L1-$i\"}" >/dev/null; done
work $A || true
work $A || true
t $A state | q "('outbox', [(o['STATUS']) for o in d['outbox'] if o['STATUS'] not in ('sent',)], 'dirty', [x['REASON'] for x in d['dirty']])"
ok "$A: сигнал outbox_overflow" $A "any(x['CODE']=='outbox_overflow' for x in d['signals'])"
ok "$A: урезанные GUID в «грязных» (overflow)" $A "any(x['REASON']=='overflow' for x in d['dirty'])"
ok "$A: в outbox не больше лимита необработанных" $A "sum(o['STATUS'] in ('pending','waiting_dep') for o in d['outbox'])<=10"
t $A option '{"name":"outbox_max_rows","value":"100000"}' >/dev/null
up
echo "пауза 37 с: повтор после backoff"; sleep 37
rounds 4
echo "$B: $(titles $B)"
ok "$B: все 14 задач L1 доехали (текущее состояние догружено)" $B "len([x for x in $TS if x['TITLE'].startswith('TS: L1-')])==14"
ok "$A: «грязных» overflow не осталось" $A "not [x for x in d['dirty'] if x['REASON'] in ('overflow','requested')]"
if same; then echo "OK: списки задач совпали"; else echo "FAIL: списки задач различаются"; FAILS=$((FAILS+1)); fi

step "3. Dead letter: исчерпанные попытки — список, повтор, закрытие"
down
GD1=$(newtask $A '{"title":"TS: DL-повтор"}')
GD2=$(newtask $A '{"title":"TS: DL-закрыть"}')
work $A || true
t $A dead | q "('dead', d['dead'])"
up
work $A >/dev/null || true; work $B >/dev/null || true
cli $A deadletter list
cli $A deadletter list --json | okj "dead letter: обе задачи в списке" "len([r for r in d if r['status']=='dead'])>=2"
ok "$B: задач DL ещё нет" $B "not [x for x in $TS if x['TITLE'].startswith('TS: DL')]"
IDS=$(cli $A deadletter list --json | q "' '.join(str(r['id']) for r in d if r['status']=='dead' and r['entity_type']=='task' and r['guid'] in (sys.argv[2], sys.argv[3]))" "$GD1" "$GD2")
echo "dead task-записи: $IDS"
ID1=$(cli $A deadletter list --json | q "[r['id'] for r in d if r['status']=='dead' and r['guid']==sys.argv[2]][0]" "$GD1")
ID2=$(cli $A deadletter list --json | q "[r['id'] for r in d if r['status']=='dead' and r['guid']==sys.argv[2]][0]" "$GD2")
cli $A deadletter retry --id="$ID1"
cli $A deadletter close --id="$ID2" --comment="e2e: закрыто без повтора"
cli $A deadletter retry-all | okj "retry-all: остальные dead повторены" "d['retried']>=0"
rounds 3
ok "$B: повторённая задача доехала" $B "any(x['TITLE']=='TS: DL-повтор' for x in $TS)"
cli $A deadletter list --status=closed --json | okj "закрытая запись — в closed с комментарием" "any(r['id']==$ID2 and 'e2e' in (r['error'] or '') for r in d)"

step "4. Уровень 2, ручной сброс эпохи на $B: пара стоит, dry-run, apply"
GL=$(newtask $A '{"title":"TS: R-эталон"}'); rounds 2
cli $B resync epoch --reset
work $B --hello >/dev/null || true; work $A --hello >/dev/null || true
ok "$A: resync_required" $A "d['pair'].get('resync_required',0)>0"
ok "$B: resync_required" $B "d['pair'].get('resync_required',0)>0"
ok "$A: сигнал restore_epoch о смене эпохи $B" $A "any(x['CODE']=='restore_epoch_changed' for x in d['signals'])"
GP=$(newtask $A '{"title":"TS: R-пока стоит"}')
OUT=$(work $A 2>&1 || true); echo "$OUT"
if grep -q paused <<<"$OUT"; then echo "OK: $A: отправка на паузе"; else echo "FAIL: $A не на паузе"; FAILS=$((FAILS+1)); fi
work $B >/dev/null || true
ok "$B: задача, созданная во время паузы, не пришла" $B "not any(x['TITLE']=='TS: R-пока стоит' for x in $TS)"
OUT=$(cli $B resync plan 2>&1 || true); echo "$OUT"
if grep -q "запускайте на стенде 1 ($A)" <<<"$OUT"; then echo "OK: на $B не запускается, отказ называет стенд 1"; else echo "FAIL: $B запустил"; FAILS=$((FAILS+1)); fi
OUT=$(cli $A resync apply 2>&1 || true); echo "$OUT"
if grep -q 'dry-run' <<<"$OUT"; then echo "OK: apply без dry-run отклонён"; else echo "FAIL: apply без dry-run"; FAILS=$((FAILS+1)); fi
cli $A resync plan | tee /tmp/e2e-catchup-plan1.json | okj "dry-run: отчёт по типам, ничего не применено" "d['dry_run'] and 'task' in d['types']"
q "{k: {kk: vv for kk, vv in v.items() if vv} for k, v in d['types'].items() if any(v.values())} | {'totals': d['totals'], 'cut': d['cut']}" < /tmp/e2e-catchup-plan1.json
cli $A resync apply | tee /tmp/e2e-catchup-apply1.json | okj "apply: выполнено" "not d['dry_run']"
q "{k: {kk: vv for kk, vv in v.items() if vv} for k, v in d['types'].items() if any(v.values())} | {'totals': d['totals'], 'cut': d['cut']}" < /tmp/e2e-catchup-apply1.json
rounds 3
ok "$A: resync_required снят" $A "not d['pair'].get('resync_required',0)"
ok "$B: resync_required снят" $B "not d['pair'].get('resync_required',0)"
ok "$B: задача, созданная во время паузы, доехала" $B "any(x['TITLE']=='TS: R-пока стоит' for x in $TS)"
cli $A resync plan | okj "корзины хэшей совпали (differ=0)" "d['totals']['differ']==0"

step "5. Уровень 2, БД $B восстановлена из бэкапа (метка эпохи вне БД — в upload)"
$DOCKER exec ${B}_mysql sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines bitrix 2>/dev/null | gzip > /tmp/e2e-b24b-backup.sql.gz'
echo "бэкап БД $B снят"
newtask $A '{"title":"TS: B-после бэкапа на A"}' >/dev/null
GB=$(newtask $B '{"title":"TS: B-после бэкапа на B"}')
t $A task_update "{\"guid\":\"$GL\",\"fields\":{\"DESCRIPTION\":\"правка A после бэкапа\"}}" >/dev/null
rounds 3
ok "$B: задача A после бэкапа доехала (до восстановления)" $B "any(x['TITLE']=='TS: B-после бэкапа на A' for x in $TS)"
ok "$A: задача B после бэкапа доехала (до восстановления)" $A "any(x['TITLE']=='TS: B-после бэкапа на B' for x in $TS)"
$DOCKER exec ${B}_mysql sh -c 'gunzip -c /tmp/e2e-b24b-backup.sql.gz | mysql -uroot -p"$MYSQL_ROOT_PASSWORD" bitrix 2>/dev/null && rm -f /tmp/e2e-b24b-backup.sql.gz'
$DOCKER exec -u bitrix ${B}_php sh -c 'rm -rf /opt/www/bitrix/managed_cache/* /opt/www/bitrix/cache/*' || true
$DOCKER restart ${B}_memcached >/dev/null
echo "БД $B восстановлена из бэкапа"
ok "$B: задач после бэкапа нет (БД в прошлом)" $B "not any(x['TITLE'].startswith('TS: B-после бэкапа') for x in $TS)"
work $B --hello >/dev/null || true
ok "$B: восстановление обнаружено (restore_detected), resync_required" $B "any(x['CODE']=='restore_detected' for x in d['signals']) and d['pair'].get('resync_required',0)>0"
work $A --hello >/dev/null || true
ok "$A: узнал из hello, resync_required" $A "d['pair'].get('resync_required',0)>0"
cli $A resync plan | tee /tmp/e2e-catchup-plan2.json | okj "dry-run: задачи после бэкапа — create_on_peer, правка — update" "d['types']['task']['create_on_peer']>=2 and d['types']['task']['update']>=1"
q "{k: {kk: vv for kk, vv in v.items() if vv} for k, v in d['types'].items() if any(v.values())} | {'totals': d['totals'], 'cut': d['cut']}" < /tmp/e2e-catchup-plan2.json
cli $A resync apply | okj "apply: выполнено" "not d['dry_run']"
rounds 4
ok "$B: обе задачи после бэкапа вернулись (в т. ч. потерянная своя)" $B "sum(x['TITLE'].startswith('TS: B-после бэкапа') for x in $TS)==2"
ok "$B: правка A после бэкапа вернулась" $B "any(x['GUID']==sys.argv[2] and x['DESCRIPTION']=='правка A после бэкапа' for x in d['tasks'])" "$GL"
if same; then echo "OK: списки задач совпали"; else echo "FAIL: списки задач различаются"; FAILS=$((FAILS+1)); fi
cli $A resync plan | okj "корзины хэшей совпали (differ=0)" "d['totals']['differ']==0"

step "6. Живой поток после пересинхронизации"
t $B task_update "{\"guid\":\"$GB\",\"fields\":{\"TITLE\":\"TS: B-правка после пересинхронизации\"}}" >/dev/null
rounds 2
ok "$A: правка B доехала" $A "any(x['TITLE']=='TS: B-правка после пересинхронизации' for x in $TS)"
for s in $A $B; do
    OUT=$(cli $s resync status 2>&1 || true); echo "$OUT"
    # стенд может держать epoch_marker_path вне DOCUMENT_ROOT (опция после приёмки) — тогда предупреждения быть не должно;
    # опцию здесь не меняем: смена пути метки = смена эпохи для пары
    MP=$(sed -n 's/^ *"epoch_marker_path": "\(.*\)",\{0,1\}$/\1/p' <<<"$OUT" | sed 's#\\/#/#g')
    if [[ "$MP" == /opt/www/* || -z "$MP" ]]; then
        if grep -q 'ВНИМАНИЕ: метка эпохи' <<<"$OUT" && grep -q '"warnings"' <<<"$OUT"; then echo "OK: $s: status предупреждает, что метка по умолчанию — под DOCUMENT_ROOT (в бэкапе)"; else echo "FAIL: $s: нет предупреждения о метке"; FAILS=$((FAILS+1)); fi
    else
        if grep -q '"warnings": \[\]' <<<"$OUT" && ! grep -q 'ВНИМАНИЕ: метка эпохи' <<<"$OUT"; then echo "OK: $s: метка вне DOCUMENT_ROOT ($MP) — предупреждения нет"; else echo "FAIL: $s: метка вне DOCUMENT_ROOT ($MP), а предупреждение есть"; FAILS=$((FAILS+1)); fi
    fi
done

echo
if [ "$FAILS" -eq 0 ]; then echo "ИТОГ: всё OK"; else echo "ИТОГ: FAIL=$FAILS"; exit 1; fi
