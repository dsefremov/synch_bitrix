#!/usr/bin/env bash
# Сквозная проверка админки (#31, #32) на двух стендах с реальными данными и скриншоты всех страниц:
#   данные — неоднозначные пары первичной выгрузки (стенд 2), конфликт правок, dead letter, прогоны сверки;
#   действия через страницы (тот же JS/POST, что у кнопок): повтор dead letter (без sessid — отказ), закрытие
#   с комментарием, связать неоднозначную пару, сверка dry-run, пересинхронизация на стенде 2 — отказ с подсказкой.
#   Скриншоты — SHOTS (по умолчанию /workspace/b24-sync-shots/stage6), браузер — SHOT_JS (playwright, вне репозитория:
#   читает пароль администратора стенда из его каталога; в репозиторий и вывод пароль не попадает).
#   DOCKER="sudo docker" stands/e2e-admin.sh 2>&1 | tee e2e-admin.log
set -euo pipefail
cd "$(dirname "$0")"
. ./e2e-lib.sh
DOCKER=${DOCKER:-docker}; export DOCKER
A=b24a; B=b24b
declare -A PORT=([b24a]=8588 [b24b]=8688)
SHOTS=${SHOTS:-/workspace/b24-sync-shots/stage6}
SHOT_JS=${SHOT_JS:-/workspace/b24-sync-shots/shot6.js}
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
clij() { cli "$@" || true; }
ini() { cli "$1" initial "${@:2}"; }
FAILS=0
ok() { local what=$1 st=$2 expr=$3; shift 3; if [ "$(t "$st" state | q "bool($expr)" "$@")" = "True" ]; then echo "OK: $what"; else echo "FAIL: $what"; FAILS=$((FAILS+1)); fi; }
okj() { if [ "$(q "bool($2)")" = "True" ]; then echo "OK: $1"; else echo "FAIL: $1"; FAILS=$((FAILS+1)); fi; }
okt() { if grep -q -- "$2" <<<"$3"; then echo "OK: $1"; else echo "FAIL: $1 (нет «$2»)"; FAILS=$((FAILS+1)); fi; }
TS="[x for x in d['tasks'] if x['TITLE'].startswith('TS:')]"
rounds() { for _ in $(seq "${1:-3}"); do work $A >/dev/null || true; work $B >/dev/null || true; done; }
down() { $DOCKER stop ${B}_nginx >/dev/null; }
up() { $DOCKER start ${B}_nginx >/dev/null; sleep 2; }
# ui <стенд> <файл.png|-> <страница> [шаги shot6] — открыть страницу админки, выполнить шаги, снять страницу целиком
ui() {
    local s=$1 out=$2 page=$3; shift 3
    local png=$SHOTS/${out}
    [ "$out" = "-" ] && png=/tmp/e2e-admin-ui.png
    TEXT=${TEXT:-40000} timeout 180 node "$SHOT_JS" "$s" "${PORT[$s]}" "$png" "/bitrix/admin/dsefremov_tasksync_${page}.php?lang=ru" 2500 "$@" 2>&1 | tail -1
}
# снимок страницы с проверкой: страница модуля открылась (не форма входа, не ошибка); вход — повтор один раз
shot() {
    local s=$1 out=$2 page=$3 want=$4 res; shift 4
    for try in 1 2; do
        res=$(ui "$s" "$out" "$page" "$@")
        if grep -q -- "$want" <<<"$res" && ! grep -q "Пожалуйста, авторизуйтесь" <<<"$res"; then
            echo "OK: снимок $out — «$want»"; return 0
        fi
        echo "повтор снимка $out (попытка $try)"
    done
    echo "FAIL: снимок $out — нет «$want»: $(cut -c1-300 <<<"$res")"; FAILS=$((FAILS+1))
}
SID="'+BX.bitrix_sessid()+'"
list() { echo "js:${1}.GetAdminList('/bitrix/admin/dsefremov_tasksync_${2}.php?${3}&lang=ru${4:-&sessid=$SID}')"; }

step "0. Фоновые воркер и сверка cron сняты; обе БД модуля — «только что поставлен»"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap 'up >/dev/null 2>&1 || true; ./cron.sh $A $B >/dev/null' EXIT
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done

step "1. Данные до первичной выгрузки: две неоднозначные пары (на $B по два кандидата), общие и свои задачи"
t $A task_add '{"title":"TS: дубль отчёта"}' >/dev/null
t $B task_add '{"title":"TS: дубль отчёта"}' >/dev/null; t $B task_add '{"title":"TS: дубль отчёта"}' >/dev/null
t $A task_add '{"title":"TS: дубль плана"}' >/dev/null
t $B task_add '{"title":"TS: дубль плана"}' >/dev/null; t $B task_add '{"title":"TS: дубль плана"}' >/dev/null
t $A task_add '{"title":"TS: общая задача"}' >/dev/null
t $B task_add '{"title":"TS: общая задача"}' >/dev/null
t $A task_add '{"title":"TS: только на A"}' >/dev/null
for s in $A $B; do t $s forget >/dev/null; done
ini $A hold >/dev/null; ini $B hold >/dev/null
ini $A stamp >/dev/null; ini $A export >/dev/null
rounds 2
ini $B match >/dev/null; ini $B stamp >/dev/null; ini $B export >/dev/null; ini $B ready >/dev/null
ini $A baseline >/dev/null; ini $B baseline >/dev/null
rounds 3
ok "$B: две неоднозначные пары (open)" $B "len([c for c in d['candidates'] if c['status']=='open'])==2"

step "2. Конфликт: одновременные правки названия общей задачи на обоих стендах"
GC=$(t $A state | q "[x['GUID'] for x in $TS if x['TITLE']=='TS: общая задача'][0]")
t $A task_update "{\"guid\":\"$GC\",\"fields\":{\"TITLE\":\"TS: общая — правка A\"}}" >/dev/null
sleep 1
t $B task_update "{\"guid\":\"$GC\",\"fields\":{\"TITLE\":\"TS: общая — правка B\"}}" >/dev/null
rounds 3
# журнал конфликтов пишет сторона, у которой своя неотправленная правка проиграла или входящая проиграла своей;
# для конфликта на $A: правка $A раньше, $B позже, и первой доставляется правка $B (воркер $B первым)
t $A task_update "{\"guid\":\"$GC\",\"fields\":{\"DESCRIPTION\":\"описание — правка A\"}}" >/dev/null
sleep 1
t $B task_update "{\"guid\":\"$GC\",\"fields\":{\"DESCRIPTION\":\"описание — правка B\"}}" >/dev/null
for _ in 1 2 3; do work $B >/dev/null || true; work $A >/dev/null || true; done
ok "$A: конфликт в журнале (DESCRIPTION, проиграла своя неотправленная правка)" $A "any(c['FIELD']=='DESCRIPTION' for c in d['conflicts'])"
for s in $A $B; do ok "$s: победили поздние правки (обе — от $B)" $s "any(x['TITLE']=='TS: общая — правка B' and x['DESCRIPTION']=='описание — правка B' for x in $TS)"; done
ok "$B: конфликт в журнале (TITLE)" $B "any(c['FIELD']=='TITLE' for c in d['conflicts'])"

step "3. Dead letter на $A: три задачи с исчерпанными попытками"
down
for n in 1 2 3; do newtask $A "{\"title\":\"TS: DL-$n\"}" >/dev/null; done
work $A >/dev/null || true
t $A dead | q "('dead', d['dead'])"
up
work $A >/dev/null || true
DEAD=$(cli $A deadletter list --json | q "' '.join(str(r['id']) for r in d if r['status']=='dead' and r['entity_type']=='task')")
read -r D1 D2 D3 <<<"$DEAD"
echo "dead task-записи: $D1 $D2 $D3"
rounds 1

step "4. Dead letter в админке $A: повтор без sessid — отказ; с sessid — повтор; закрытие с комментарием"
ui $A - deadletter "$(list tbl_dsefremov_tasksync_dead deadletter "ID=$D1&action_button=retry" '&sessid=bad')" >/dev/null
cli $A deadletter list --json | okj "без верного sessid запись осталась dead" "any(r['id']==$D1 and r['status']=='dead' for r in d)"
ui $A - deadletter "$(list tbl_dsefremov_tasksync_dead deadletter "ID=$D1&action_button=retry")" >/dev/null
cli $A deadletter list --status=closed --json | okj "повтор из админки: исходная запись закрыта (повторено вручную)" "any(r['id']==$D1 and 'повторено' in (r['error'] or '') for r in d)"
ui $A - deadletter "$(list tbl_dsefremov_tasksync_dead deadletter "ID=$D2&action_button=close&close_comment=e2e-admin%3A%20%D0%BF%D1%80%D0%BE%D0%B2%D0%B5%D1%80%D0%B5%D0%BD%D0%BE")" >/dev/null
cli $A deadletter list --status=closed --json | okj "закрытие из админки с комментарием" "any(r['id']==$D2 and 'e2e-admin' in (r['error'] or '') for r in d)"
rounds 2
ok "$B: повторённая из админки задача доехала" $B "any(x['TITLE']=='TS: DL-1' for x in $TS)"
ok "$B: закрытая без повтора — нет" $B "not any(x['TITLE']=='TS: DL-2' for x in $TS)"

step "5. Неоднозначная пара в админке $B: связать с кандидатом"
read -r PG PL <<<"$(t $B state | q "' '.join([(c['peer_guid'], str(c['candidates'][0])) for c in d['candidates'] if c['status']=='open'][0])")"
ui $B - candidates "$(list tbl_dsefremov_tasksync_candidates candidates "ID=task%7C$PG&action_button=link&local=$PL")" >/dev/null
ok "$B: пара связана из админки (resolved)" $B "any(c['peer_guid']==sys.argv[2] and c['status'] in ('link','resolved') for c in d['candidates'])" "$PG"
ok "$B: вторая пара ждёт решения (open)" $B "len([c for c in d['candidates'] if c['status']=='open'])==1"
ini $B stamp >/dev/null; ini $B export >/dev/null
rounds 2

step "6. Состояние пары: сверка dry-run кнопкой на $A; пересинхронизация на $B — отказ с подсказкой"
OUT=$(ui $A - status "js:document.querySelector('input[name=tasksync_action][value=reconcile_dry]').form.querySelector('input[type=submit]').click()")
okt "$A: сверка dry-run из админки — сообщение с отчётом" "\"dry_run\": true" "$OUT"
ok "$A: прогон из админки в журнале (admin, dry-run)" $A "any(r['triggered_by']=='admin' and r['dry_run'] for r in d['runs'])"
OUT=$(ui $A - status "js:document.querySelector('input[name=tasksync_action][value=reconcile]').form.querySelector('input[type=submit]').click()")
ok "$A: сверка из админки (admin, применение)" $A "any(r['triggered_by']=='admin' and not r['dry_run'] and r['status']=='done' for r in d['runs'])"
ui $B status-b-resync-refused.png status "Сверка и пересинхронизация" "js:(f=>{f.querySelector('input[type=submit]').disabled=false;f.submit()})(document.querySelector('input[name=tasksync_action][value=resync_plan]').form)" "wait:1500" "Сверка и пересинхронизация" > /tmp/e2e-admin-b-refused.txt
OUT=$(cat /tmp/e2e-admin-b-refused.txt)
okt "$B: пересинхронизация из админки — отказ «запускайте на стенде 1»" "запускайте на стенде 1 (b24a)" "$OUT"
okt "$B: подсказка стенда 2 на странице" "запускают на стенде 1" "$OUT"
ok "$B: отказ стенда 2 в журнал прогонов не попал" $B "not any(r['kind']=='resync' for r in d['runs'])"
OUT=$(ui $A - status "Сверка и пересинхронизация" "js:document.querySelector('input[name=tasksync_action][value=resync_plan]').form.querySelector('input[type=submit]').click()")
ok "$A: пересинхронизация dry-run из админки стенда 1" $A "any(r['kind']=='resync' and r['dry_run'] and r['triggered_by']=='admin' for r in d['runs'])"

step "7. Права: без sessid POST-действие не выполняется"
N0=$(t $A state | q "len(d['runs'])")
ui $A - status "js:(f=>{f.querySelector('input[name=sessid]').value='bad';f.querySelector('input[type=submit]').click()})(document.querySelector('input[name=tasksync_action][value=reconcile_dry]').form)" > /tmp/e2e-admin-csrf.txt
okt "$A: POST с неверным sessid — сообщение об устаревшей сессии" "Сессия устарела" "$(cat /tmp/e2e-admin-csrf.txt)"
ok "$A: прогона не добавилось" $A "len(d['runs'])==$N0"

step "8. Скриншоты всех страниц на обоих стендах (реальные данные)"
work $A >/dev/null || true; work $B >/dev/null || true
for s in $A $B; do
    sh=${s: -1}
    shot $s status-$sh-pair.png status "Синхронизация задач: состояние пары"
    shot $s status-$sh-runs.png status "Последние прогоны" "Сверка и пересинхронизация"
    shot $s journal-$sh.png journal "Синхронизация задач: журнал событий"
    shot $s conflicts-$sh.png conflicts "Синхронизация задач: журнал конфликтов"
    shot $s deadletter-$sh.png deadletter "Синхронизация задач: dead letter"
    shot $s candidates-$sh.png candidates "Синхронизация задач: неоднозначные пары"
    shot $s signals-$sh.png signals "Синхронизация задач: алерты и сигналы"
done
shot $A deadletter-a-closed.png deadletter "закрыто без повтора" "goto:/bitrix/admin/dsefremov_tasksync_deadletter.php?lang=ru&set_filter=Y&find_status=closed"
shot $B candidates-b-all.png candidates "resolved" "goto:/bitrix/admin/dsefremov_tasksync_candidates.php?lang=ru&set_filter=Y&find_status=all"
res=$(TEXT=40000 timeout 180 node "$SHOT_JS" $A 8588 "$SHOTS/options-a.png" "/bitrix/admin/settings.php?lang=ru&mid=dsefremov.tasksync" 2500 | tail -1)
okt "снимок options-a.png — настройки модуля" "Ночная сверка по хэшам" "$res"
cli $A deadletter list --json | okj "$A: на странице dead letter остаётся запись (dead)" "any(r['status']=='dead' for r in d)"
ok "$B: на странице неоднозначных пар остаётся пара (open)" $B "any(c['status']=='open' for c in d['candidates'])"
ok "$A: в журнале конфликтов есть запись" $A "len(d['conflicts'])>0"

echo
if [ "$FAILS" -eq 0 ]; then echo "ИТОГ: всё OK"; else echo "ИТОГ: FAIL=$FAILS"; exit 1; fi
