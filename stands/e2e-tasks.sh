#!/usr/bin/env bash
# Сквозная проверка этапа 3 на двух стендах: пользователи и группы (#20), задачи и UF (#21), корзина (#22),
# множества соисполнителей/наблюдателей/тегов (ADR-015). Действия — штатным API портала (CTaskItem, CUser,
# CSocNetGroup, Recyclebin), события модуля пишут outbox так же, как из интерфейса.
#   DOCKER="sudo docker" stands/e2e-tasks.sh 2>&1 | tee e2e-tasks.log
set -euo pipefail
cd "$(dirname "$0")"
DOCKER=${DOCKER:-docker}; export DOCKER
A=b24a; B=b24b
step() { echo; echo "=== $(date +%H:%M:%S) $*"; }
t() { ./tasks.sh "$@"; }
q() { python3 -c "import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1]))" "$@"; }
work() { ./worker.sh "$1" "${@:2}"; }
task() { t "$1" state | q "[{k: x[k] for k in ('TITLE','DESCRIPTION','STATUS','DEADLINE','CREATED_BY','RESPONSIBLE','ACCOMPLICES','AUDITORS','TAGS','GROUP','PARENT')} for x in d['tasks'] if x['GUID']==sys.argv[2]]" "$2"; }
outbox() { t "$1" state | q "[(o['SEQ'], o['ENTITY_TYPE'], o['OP'], o['STATUS']) for o in d['outbox']]"; }

step "0. Чистое состояние; фоновый воркер cron снят на время сценария"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync
    while $DOCKER exec ${s}_cron pgrep -f cli/worker.php >/dev/null; do sleep 2; done
done
trap './cron.sh $A $B >/dev/null; t $B limit "{\"value\":100}" >/dev/null' EXIT
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']), d['bin'], [u['LOGIN'] for u in d['users']])"; done
work $A --hello >/dev/null; work $B --hello >/dev/null

step "1. Пользователи и группы: на $B часть уже есть (XML_ID, email, логин admin, название группы)"
t $A user_add '{"login":"ts_ivan","email":"ivan@corp.test","xml_id":"emp-7","name":"Иван"}' >/dev/null
t $A user_add '{"login":"ts_petr","email":"petr@corp.test","name":"Пётр"}' >/dev/null
t $A user_add '{"login":"ts_olga","email":"olga@corp.test","name":"Ольга","active":false}' >/dev/null
t $A user_add '{"login":"ts_anna","email":"anna@corp.test","name":"Анна"}' >/dev/null
t $B user_add '{"login":"ts_i.ivanov","email":"ivanov@other.test","xml_id":"emp-7","name":"Иван (B)"}' >/dev/null
t $B user_add '{"login":"ts_petr.s","email":"PETR@corp.test","name":"Пётр (B)"}' >/dev/null
t $A group_add '{"name":"TS Инфраструктура"}' >/dev/null
t $A group_add '{"name":"TS Новая","description":"только на A","owner":"ts_anna"}' >/dev/null
t $B group_add '{"name":"TS Инфраструктура","description":"своя на B"}' >/dev/null
for s in $A $B; do echo "users $s: $(t $s state | q "[u['LOGIN'] for u in d['users']]")"; done

step "2. Задача на $A → $B: ссылки по GUID, сопоставление и автосоздание (#20, #21)"
G1=$(t $A task_add '{"title":"TS: сервер для стенда","description":"заказать до пятницы","responsible":"ts_ivan","accomplices":["ts_petr"],"auditors":["ts_olga","ts_anna"],"tags":["infra","q4"],"group":"TS Инфраструктура","deadline":"2026-12-04T15:00:00+00:00"}' | q "d['guid']")
echo "GUID=$G1"
echo "outbox $A (зависимости раньше задачи): $(outbox $A)"
work $A
echo "task $A: $(task $A $G1)"
echo "task $B: $(task $B $G1)"
echo "users $B: $(t $B state | q "[(u['LOGIN'], u['ACTIVE'], u['EMAIL'], u['UF_DEPARTMENT']) for u in d['users']]")"
echo "groups $B: $(t $B state | q "[(g['NAME'], g['DESCRIPTION']) for g in d['groups'] if g['NAME'].startswith('TS ')]")"
echo "inbox $B: $(t $B state | q "[(i['SEQ'], i['ENTITY_TYPE'], i['STATUS'], json.loads(i['RESULT']).get('action')) for i in d['inbox']]")"
echo "GUID пользователей совпадают: $(diff <(t $A state | q "sorted((u['LOGIN'].replace('ts_i.ivanov','ts_ivan'), u['GUID']) for u in d['users'] if u['GUID'])") <(t $B state | q "sorted((u['LOGIN'].replace('ts_i.ivanov','ts_ivan').replace('ts_petr.s','ts_petr'), u['GUID']) for u in d['users'] if u['GUID'])") >/dev/null && echo да || echo НЕТ)"
echo "outbox $B (эха нет — пусто): $(outbox $B)"

step "3. Подзадача: родитель по GUID (#21)"
G2=$(t $A task_add '{"title":"TS: подзадача — стойка","responsible":"ts_anna","parent":"TS: сервер для стенда"}' | q "d['guid']")
work $A
echo "task $B: $(task $B $G2)"

step "4. Правка на $B → $A, обратно ничего (#21, #17)"
t $B task_update "{\"guid\":\"$G1\",\"fields\":{\"DESCRIPTION\":\"заказать до четверга\",\"STATUS\":3}}" >/dev/null
work $B
echo "task $A: $(task $A $G1)"
echo "outbox $A (только свои): $(outbox $A)"

step "5. Параллельные правки: заголовок — LWW с журналом; теги и наблюдатели — слияние множеств (ADR-015)"
t $A task_update "{\"guid\":\"$G1\",\"fields\":{\"TITLE\":\"TS: сервер (A)\",\"TAGS\":[\"infra\",\"q4\",\"срочно\"],\"AUDITORS\":[\"ts_olga\",\"ts_anna\",\"ts_petr\"]}}" >/dev/null
sleep 1
t $B task_update "{\"guid\":\"$G1\",\"fields\":{\"TITLE\":\"TS: сервер (B, позже)\",\"TAGS\":[\"infra\",\"b-тег\"],\"AUDITORS\":[\"ts_olga\"]}}" >/dev/null
work $A; work $B; work $A
echo "task $A: $(task $A $G1)"
echo "task $B: $(task $B $G1)"
for s in $A $B; do echo "conflicts $s: $(t $s state | q "[(c['FIELD'], c['RULE_CODE'], c['LOSER_VALUE'][:60]) for c in d['conflicts']]")"; done

step "6. Удаление на $A → в корзину на $B; восстановление из корзины на $A → на $B (#22, ADR-011)"
t $A task_delete "{\"guid\":\"$G2\"}" >/dev/null
work $A
echo "$B: задача есть: $(t $B state | q "any(x['GUID']==sys.argv[2] for x in d['tasks'])" "$G2"), корзина: $(t $B state | q "d['bin']"), реестр: $(t $B state | q "[r['STATE'] for r in d['registry'] if r['GUID']==sys.argv[2].replace('-','')]" "$G2")"
t $A task_restore "{\"guid\":\"$G2\"}" | q "('restored', d['restored'])"
echo "outbox $A: $(outbox $A | tail -c 80)"
work $A
echo "$B после restore: $(task $B $G2), корзина: $(t $B state | q "d['bin']"), реестр: $(t $B state | q "[r['STATE'] for r in d['registry'] if r['GUID']==sys.argv[2].replace('-','')]" "$G2")"

step "7. Удаление против параллельной правки: удаление побеждает, правка — в журнал (#22)"
t $B task_update "{\"guid\":\"$G2\",\"fields\":{\"TITLE\":\"TS: правка B, пока A удаляет\"}}" >/dev/null
t $A task_delete "{\"guid\":\"$G2\"}" >/dev/null
work $A; work $B; work $A
for s in $A $B; do echo "$s: задача есть: $(t $s state | q "any(x['GUID']==sys.argv[2] for x in d['tasks'])" "$G2"), корзина: $(t $s state | q "d['bin']"), delete_wins: $(t $s state | q "[(c['FIELD']) for c in d['conflicts'] if c['RULE_CODE']=='delete_wins']")"; done
echo "второе удаление после restore применено (не принято за дубль op_key): $(t $B state | q "[(i['SEQ'], i['STATUS'], json.loads(i['RESULT']).get('reason') or json.loads(i['RESULT']).get('action')) for i in d['inbox']][-2:]")"

step "8. Лимит автосоздания (#20): на $B лимит 1 (уже созданы ts_olga и ts_anna) — новый пользователь не создаётся, сигнал"
t $B limit '{"value":1}' >/dev/null
t $A user_add '{"login":"ts_new","email":"new@corp.test","name":"Новый"}' >/dev/null
G3=$(t $A task_add '{"title":"TS: с новым исполнителем","responsible":"ts_new"}' | q "d['guid']")
work $A || true
echo "users $B: $(t $B state | q "[u['LOGIN'] for u in d['users']]")"
echo "inbox $B: $(t $B state | q "[(i['SEQ'], i['ENTITY_TYPE'], i['STATUS']) for i in d['inbox']][-2:]")"
echo "signals $B: $(t $B state | q "[(x['CODE'], x['MESSAGE']) for x in d['signals'] if x['CODE']=='autocreate_limit']")"

step "9. Итог: задачи совпадают (кроме ждущей пользователя), очереди"
cmp_tasks() { t "$1" state | q "sorted((x['TITLE'], x['STATUS'], x['RESPONSIBLE'].replace('ts_i.ivanov','ts_ivan'), [a.replace('ts_petr.s','ts_petr') for a in x['ACCOMPLICES']], [a.replace('ts_petr.s','ts_petr') for a in x['AUDITORS']], x['TAGS'], x['GROUP'], x['PARENT']) for x in d['tasks'] if x['GUID']!=sys.argv[2])" "$G3"; }
diff <(cmp_tasks $A) <(cmp_tasks $B) && echo "задачи на $A и $B совпадают: $(cmp_tasks $A)"
for s in $A $B; do echo "$s outbox: $(t $s state | q "sorted(set(o['STATUS'] for o in d['outbox']))")"; done
