#!/usr/bin/env bash
# Сквозная проверка первичной выгрузки (#26, #27, ADR-024) на двух стендах, где данные были ДО модуля:
# пары связываются (GUID стенда 1, побеждает стенд 1, значения стенда 2 — в журнал), неоднозначные ждут
# решения, остальное расходится в обе стороны без дублей; повтор всех фаз ничего не меняет.
#   DOCKER="sudo docker" stands/e2e-initial.sh 2>&1 | tee e2e-initial.log
set -euo pipefail
shopt -s lastpipe  # провал okj в конвейере учитывается в ИТОГ
cd "$(dirname "$0")"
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
ini() { $DOCKER exec -u bitrix "${1}_php" php -f /opt/www/local/modules/dsefremov.tasksync/cli/initial.php -- "${@:2}"; }
FAILS=0
ok() { local what=$1 st=$2 expr=$3; shift 3; if [ "$(t "$st" state | q "bool($expr)" "$@")" = "True" ]; then echo "OK: $what"; else echo "FAIL: $what"; FAILS=$((FAILS+1)); fi; }
# okj "что" "<выражение над d>" < JSON — проверка отчёта команды
okj() { if [ "$(q "bool($2)")" = "True" ]; then echo "OK: $1"; else echo "FAIL: $1"; FAILS=$((FAILS+1)); fi; }
TS="[x for x in d['tasks'] if x['TITLE'].strip().lower().startswith('ts:')]"
titles() { t "$1" state | q "sorted(x['TITLE'] for x in $TS)"; }
server() { t "$1" state | q "[{k: x[k] for k in ('TITLE','DESCRIPTION','AUDITORS','TAGS','GUID')} | {'CL': sorted((i['TITLE'], i['DONE']) for i in x['CHECKLIST']), 'CHAT': sorted(m['MESSAGE'] for m in x['CHAT'] if m['AUTHOR']!='system' and not m['DELETED']), 'FILES': [f['NAME'] for f in x['FILES']]} for x in $TS if 'сервер' in x['TITLE'].lower()]"; }
counts() { t "$1" state | q "(len(d['registry']), len(d['outbox']), len(d['conflicts']), len($TS), len(d['users']), len(d['candidates']))"; }

step "0. Чистое состояние; фоновый воркер cron снят на время сценария"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap './cron.sh $A $B >/dev/null' EXIT
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done
work $A --hello >/dev/null; work $B --hello >/dev/null

step "1. Данные на обоих порталах до первичной выгрузки (пары — с разницей в секунды, как «одно и то же, заведённое дважды»)"
t $A user_add '{"login":"ts_ivan","email":"ivan@corp.test","name":"Иван"}' >/dev/null
t $B user_add '{"login":"ts_ivan.b","email":"ivan@corp.test","name":"Иван (B)"}' >/dev/null
t $A user_add '{"login":"ts_petr","email":"petr@corp.test","name":"Пётр"}' >/dev/null
t $B user_add '{"login":"ts_olga","email":"olga@corp.test","name":"Ольга"}' >/dev/null
# один XML_ID у двух пользователей стенда 2 (email портал требует уникальным) — неоднозначная пара
t $A user_add '{"login":"ts_shared","email":"shared-a@corp.test","xml_id":"emp-dup"}' >/dev/null
t $B user_add '{"login":"ts_shared1","email":"shared1@corp.test","xml_id":"emp-dup"}' >/dev/null
t $B user_add '{"login":"ts_shared2","email":"shared2@corp.test","xml_id":"emp-dup"}' >/dev/null
t $A group_add '{"name":"TS Инфра","description":"группа A"}' >/dev/null
t $B group_add '{"name":"TS Инфра","description":"группа B"}' >/dev/null
GA=$(t $A task_add '{"title":"TS: сервер","description":"описание A","auditors":["ts_petr"],"group":"TS Инфра","tags":["infra"]}' | q "d['guid']")
GB=$(t $B task_add '{"title":"ts:  СЕРВЕР","description":"описание B","auditors":["ts_olga"],"group":"TS Инфра","tags":["infra"]}' | q "d['guid']")
t $A task_add '{"title":"TS: подзадача","parent":"TS: сервер","group":"TS Инфра"}' >/dev/null
t $B task_add '{"title":"TS: подзадача","parent":"ts:  СЕРВЕР","group":"TS Инфра"}' >/dev/null
t $A cl_add "{\"guid\":\"$GA\",\"title\":\"Заказать\",\"sort\":1}" >/dev/null
t $B cl_add "{\"guid\":\"$GB\",\"title\":\"заказать\",\"sort\":1}" >/dev/null
t $A cl_update "{\"guid\":\"$GA\",\"title\":\"Заказать\",\"fields\":{\"IS_COMPLETE\":true}}" >/dev/null
t $A cl_add "{\"guid\":\"$GA\",\"title\":\"Оплатить\",\"sort\":2}" >/dev/null
t $B cl_add "{\"guid\":\"$GB\",\"title\":\"Проверить\",\"sort\":3}" >/dev/null
t $A msg_post "{\"guid\":\"$GA\",\"text\":\"Привет, начинаем\"}" >/dev/null
t $B msg_post "{\"guid\":\"$GB\",\"text\":\"привет,  начинаем\"}" >/dev/null
t $B msg_post "{\"guid\":\"$GB\",\"text\":\"Только Б сообщение\"}" >/dev/null
t $A file_upload '{"name":"spec.txt","content":"SPEC-E2E-INITIAL"}' >/dev/null
t $B file_upload '{"name":"spec-b.txt","content":"SPEC-E2E-INITIAL"}' >/dev/null
t $A task_update "{\"guid\":\"$GA\",\"fields\":{\"FILES\":[\"spec.txt\"]}}" >/dev/null
t $B task_update "{\"guid\":\"$GB\",\"fields\":{\"FILES\":[\"spec-b.txt\"]}}" >/dev/null
t $A task_add '{"title":"TS: дубль"}' >/dev/null
t $B task_add '{"title":"TS: дубль"}' >/dev/null
t $B task_add '{"title":"TS: дубль"}' >/dev/null
t $A task_add '{"title":"TS: отчёт (только A)"}' >/dev/null
t $B task_add '{"title":"TS: только Б"}' >/dev/null
for s in $A $B; do echo "$s: $(titles $s)"; done

step "2. «Модуль только что поставлен»: таблицы модуля пусты, данные порталов на месте"
for s in $A $B; do t $s forget >/dev/null; done
ok "$A: реестр и outbox пусты" $A "len(d['registry'])==0 and len(d['outbox'])==0"
ok "$B: реестр и outbox пусты" $B "len(d['registry'])==0 and len(d['outbox'])==0"

step "3. Пауза отправки на обоих; стенд 1: простановка GUID (#26) — сначала пробный прогон"
ini $A hold; ini $B hold
ini $A stamp --dry-run --out=/tmp/stamp-dry.json
ini $A stamp --dry-run --json | okj "dry-run: план на все задачи TS" "d['types']['task']['will_stamp']>=4 and d['dry_run']"
ok "$A: пробный прогон ничего не записал" $A "len(d['registry'])==0"
ini $A stamp
ok "$A: GUID у всех задач TS" $A "all(x['GUID'] for x in $TS)"
GA=$(t $A state | q "[x['GUID'] for x in $TS if x['TITLE']=='TS: сервер'][0]")  # GUID после простановки (прежний стёрт forget)
ok "$A: UF_SYNC_UID не пишется (ADR-004)" $A "all('UF_SYNC_UID' not in (x['UF'] or {}) for x in $TS)"
ini $A export
ok "$A: выгрузка в outbox, отправка на паузе" $A "len(d['outbox'])>=10"
work $A | tail -1

step "4. Стенд 2: сопоставление (#27) — план (--dry-run), затем применение"
ini $B match --dry-run
ini $B match --dry-run --json > /tmp/e2e-initial-plan.json
okj "план: задачи — 2 пары, 1 неоднозначная, 1 только у A, 1 только у B" "d['types']['task']['linked']==2 and d['types']['task']['ambiguous']==1 and d['types']['task']['peer_only']==1 and d['types']['task']['local_only']==1" < /tmp/e2e-initial-plan.json
okj "план: расхождения пары «сервер» — TITLE, DESCRIPTION, AUDITORS" "{'TITLE','DESCRIPTION','AUDITORS'} <= {x['field'] for x in d['types']['task']['divergences']}" < /tmp/e2e-initial-plan.json
okj "план: пользователи — admin (логин) и ivan (email), shared (XML_ID) неоднозначен" "d['types']['user']['linked']>=2 and d['types']['user']['ambiguous']==1" < /tmp/e2e-initial-plan.json
okj "план: файл, пункт, сообщение — пары" "d['types']['file']['linked']>=1 and d['types']['checklist_item']['linked']==1 and d['types']['chat_message']['linked']==1" < /tmp/e2e-initial-plan.json
ok "$B: пробный прогон ничего не записал" $B "len(d['registry'])==0 and len(d['candidates'])==0 and len(d['conflicts'])==0"
ini $B match
ini $B stamp
ini $B export
ini $B ready
ini $A baseline
ini $B baseline
ok "$B: пара «сервер» с GUID стенда 1" $B "[x['GUID'] for x in $TS if 'сервер' in x['TITLE'].lower()]==[sys.argv[2]]" "$GA"
ok "$B: неоднозначные — без GUID, на решении" $B "len([c for c in d['candidates'] if c['status']=='open'])==2 and all(not x['GUID'] for x in $TS if x['TITLE']=='TS: дубль')"

step "5. Синхронизация после baseline"
for i in 1 2 3 4; do work $A | tail -1; work $B | tail -1; done
# первичная выгрузка берёт все файлы портала, на долгоживущем стенде их десятки (в т. ч. по 60 МБ):
# докачка (b_tasksync_file_job) идёт порциями за проход — дожидаемся её, иначе шаг 6 увидит новые файлы
for s in $A $B; do
    for _ in $(seq 40); do
        [ "$(t $s state | q "len([j for j in d['file_jobs'] if j['STATUS']=='pending'])")" = 0 ] && break
        work $s >/dev/null 2>&1 || true
    done
done
echo "$A: $(titles $A)"; echo "$B: $(titles $B)"
ok "$A: свои 5 + «только Б», без дублей" $A "sorted(x['TITLE'] for x in $TS)==['TS: дубль','TS: отчёт (только A)','TS: подзадача','TS: сервер','TS: только Б']"
ok "$B: свои 6 + «отчёт», копии «дубля» A нет" $B "sorted(x['TITLE'] for x in $TS)==['TS: дубль','TS: дубль','TS: отчёт (только A)','TS: подзадача','TS: сервер','TS: только Б']"
echo "сервер $A: $(server $A)"; echo "сервер $B: $(server $B)"
ok "$B: «сервер» — значения стенда 1 (название, описание, наблюдатели)" $B "[(x['TITLE'], x['DESCRIPTION'], x['AUDITORS']) for x in $TS if 'сервер' in x['TITLE'].lower()]==[('TS: сервер','описание A',['ts_petr'])]"
ok "$B: журнал — значения стенда 2 с правилом initial_primary_wins" $B "{'TITLE','DESCRIPTION','AUDITORS'} <= {c['FIELD'] for c in d['conflicts'] if c['RULE_CODE']=='initial_primary_wins'} and any(c['LOSER_VALUE'] and 'описание B' in c['LOSER_VALUE'] for c in d['conflicts'])"
ok "$A: журнал без initial_primary_wins (стенд 1 — источник истины)" $A "not [c for c in d['conflicts'] if c['RULE_CODE']=='initial_primary_wins']"
ok "пункты: 3 на обоих, «Заказать» отмечен" $B "[sorted((i['TITLE'], i['DONE']) for i in x['CHECKLIST']) for x in $TS if 'сервер' in x['TITLE'].lower()]==[[('Заказать', True), ('Оплатить', False), ('Проверить', False)]]"
ok "$A: пункты те же" $A "[sorted(i['TITLE'] for i in x['CHECKLIST']) for x in $TS if 'сервер' in x['TITLE'].lower()]==[['Заказать','Оплатить','Проверить']]"
ok "чат $A: «Привет» один + «Только Б»" $A "[sorted(m['MESSAGE'] for m in x['CHAT'] if m['AUTHOR']!='system' and not m['DELETED']) for x in $TS if 'сервер' in x['TITLE'].lower()]==[['Привет, начинаем','Только Б сообщение']]"
ok "чат $B: пара связана — два сообщения" $B "[len([m for m in x['CHAT'] if m['AUTHOR']!='system' and not m['DELETED']]) for x in $TS if 'сервер' in x['TITLE'].lower()]==[2]"
ok "файлы: по одному вложению у «сервера» на обоих" $B "[len(x['FILES']) for x in $TS if 'сервер' in x['TITLE'].lower()]==[1]"
ok "$A: файлы — одно вложение" $A "[len(x['FILES']) for x in $TS if 'сервер' in x['TITLE'].lower()]==[1]"
ok "$A: ts_olga приехала со стенда 2; shared1/2 — нет (на решении)" $A "'ts_olga' in [u['LOGIN'] for u in d['users']] and not {'ts_shared1','ts_shared2'} & {u['LOGIN'] for u in d['users']}"
ok "$B: «дубль» стенда 1 ждёт решения в waiting_dep" $B "any(i['STATUS']=='waiting_dep' and i['ENTITY_TYPE']=='task' for i in d['inbox'])"
ok "$A: outbox без dead/failed" $A "not [o for o in d['outbox'] if o['STATUS'] in ('dead','failed')]"

step "6. Повтор всех фаз — ничего не меняется"
CA=$(counts $A); CB=$(counts $B); echo "до: $A $CA; $B $CB"
ini $A stamp --json | okj "$A stamp: 0 новых" "sum(c.get('stamped',0) for c in d['types'].values())==0"
ini $A export --json | okj "$A export: 0 записей" "sum(c.get('recorded',0) for c in d['types'].values())==0"
ini $B match --json | okj "$B match: 0 новых пар, неоднозначная остаётся" "sum(c['linked']+c['rekeyed'] for c in d['types'].values())==0 and d['types']['task']['ambiguous']==1"
ini $B stamp --json | okj "$B stamp: 0 новых" "sum(c.get('stamped',0) for c in d['types'].values())==0"
ini $B export --json | okj "$B export: 0 записей" "sum(c.get('recorded',0) for c in d['types'].values())==0"
ini $A baseline --json | okj "$A baseline: сохранённая точка" "d.get('already') is True"
for i in 1 2; do work $A | tail -1; work $B | tail -1; done
[ "$(counts $A)" = "$CA" ] && echo "OK: $A без изменений ($CA)" || { echo "FAIL: $A изменился: $(counts $A)"; FAILS=$((FAILS+1)); }
[ "$(counts $B)" = "$CB" ] && echo "OK: $B без изменений ($CB)" || { echo "FAIL: $B изменился: $(counts $B)"; FAILS=$((FAILS+1)); }

step "7. Решение по неоднозначной паре «дубль»: связать с первым кандидатом"
ini $B candidates
read -r DG DL < <(t $B state | q "' '.join([(c['peer_guid']+' '+str(c['candidates'][0])) for c in d['candidates'] if c['type']=='task'][:1])")
ini $B resolve --type=task --guid="$DG" --decision=link --local="$DL"
ini $B stamp; ini $B export
work $B --hello | tail -1; work $A --hello | tail -1
for i in 1 2 3; do work $A | tail -1; work $B | tail -1; done
ok "$B: «дубль» стенда 1 связан с кандидатом, копии нет" $B "len([x for x in $TS if x['TITLE']=='TS: дубль'])==2 and sys.argv[2] in [x['GUID'] for x in $TS]" "$DG"
ok "$A: второй «дубль» стенда 2 приехал" $A "len([x for x in $TS if x['TITLE']=='TS: дубль'])==2"
ok "$B: конверт «дубля» применён" $B "not [i for i in d['inbox'] if i['STATUS']=='waiting_dep' and i['ENTITY_TYPE']=='task']"

step "8. Дальше — обычная двусторонняя синхронизация, без дублей"
GS=$(t $B state | q "[x['GUID'] for x in $TS if x['TITLE']=='TS: сервер'][0]")
t $B task_update "{\"guid\":\"$GS\",\"fields\":{\"DESCRIPTION\":\"правка на B после выгрузки\"}}" >/dev/null
GR=$(t $A state | q "[x['GUID'] for x in $TS if x['TITLE']=='TS: отчёт (только A)'][0]")
t $A task_update "{\"guid\":\"$GR\",\"fields\":{\"TITLE\":\"TS: отчёт (правка A)\"}}" >/dev/null
for i in 1 2; do work $B | tail -1; work $A | tail -1; done
ok "$A: правка B доехала" $A "[x['DESCRIPTION'] for x in $TS if x['GUID']==sys.argv[2]]==['правка на B после выгрузки']" "$GS"
ok "$B: правка A доехала" $B "[x['TITLE'] for x in $TS if x['GUID']==sys.argv[2]]==['TS: отчёт (правка A)']" "$GR"
ok "$A: задач TS — 6" $A "len($TS)==6"
ok "$B: задач TS — 6" $B "len($TS)==6"

echo
[ $FAILS -eq 0 ] && echo "ИТОГ: всё OK" || echo "ИТОГ: FAIL=$FAILS"
exit $FAILS
