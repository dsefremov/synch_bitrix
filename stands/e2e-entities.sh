#!/usr/bin/env bash
# Сквозная проверка этапа 3 на двух стендах: чек-листы (#23, ADR-001), чат задачи (#24, ADR-006/007),
# файлы задач и комментариев (#25, ARCH 3.7); ревью этапа 3: очередь скачивания после коммита и файл 60 МБ
# при memory_limit 128M (ADR-022), новая версия файла, перенос пункта чек-листа, журнал копии файла в чат;
# копия Диска при прикреплении уже прикреплённого файла (ADR-032) — прикрепление, открепление, удаление в обе стороны.
# Действия — штатным API портала (фасад чек-листов, CIMMessenger/CIMDisk, Диск, задачи через шлюз модуля), события модуля пишут outbox так же, как из интерфейса.
# Нужен включённый push-сервер стенда (stands/pull.sh): без него im отключает файлы в чатах.
#   DOCKER="sudo docker" stands/e2e-entities.sh 2>&1 | tee e2e-entities.log
set -euo pipefail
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
sync() { for i in 1 2 3; do work $A >/dev/null; work $B >/dev/null; done; }
DBCONN=/opt/www/bitrix/php_interface/dbconn.php
# memory_limit портала (dbconn.php делает ini_set — он сильнее php.ini): на время шага с файлом 60 МБ
mem_limit() { for s in $A $B; do $DOCKER exec -u bitrix ${s}_php sed -i -E "s/@ini_set\(\"memory_limit\", \"[0-9]+M\"\);/@ini_set(\"memory_limit\", \"$1\");/" $DBCONN; done; }
FAILS=0
ok() { local what=$1 st=$2 expr=$3; shift 3; if [ "$(t "$st" state | q "bool($expr)" "$@")" = "True" ]; then echo "OK: $what"; else echo "FAIL: $what"; FAILS=$((FAILS+1)); fi; }
# выражения над задачей с GUID sys.argv[2]
T="[x for x in d['tasks'] if x['GUID']==sys.argv[2]][0]"
show_cl() { t "$1" state | q "[(i['TITLE'], i['PARENT'], i['DONE']) for i in $T['CHECKLIST']]" "$2"; }
show_chat() { t "$1" state | q "[(m['AUTHOR'], m['MESSAGE'][:40], m['DELETED'], bool(m['MARKER']), m['DATE'], [f['NAME'] for f in m['FILES']]) for m in $T['CHAT']]" "$2"; }
show_files() { t "$1" state | q "[(f['NAME'], f['SIZE'], f['SHA256'], f['STORAGE']) for f in $T['FILES']]" "$2"; }

step "0. Чистое состояние; фоновый воркер cron снят на время сценария"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap './cron.sh $A $B >/dev/null; t $B file_limit "{\"mb\":100}" >/dev/null; mem_limit 1024M' EXIT
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done
work $A --hello >/dev/null; work $B --hello >/dev/null
t $A user_add '{"login":"ts_ivan","email":"ivan@corp.test","name":"Иван"}' >/dev/null
t $A user_add '{"login":"ts_oleg","email":"oleg@corp.test","name":"Олег"}' >/dev/null
G=$(t $A task_add '{"title":"TS: стенд для этапа 3","description":"чек-лист, чат и файлы","responsible":"ts_ivan"}' | q "d['guid']")
echo "GUID задачи: $G"
sync
ok "задача на $B" $B "any(x['GUID']==sys.argv[2] for x in d['tasks'])" "$G"

step "1. #23 Чек-лист: пункты по GUID, быстрый путь по событию пункта"
t $A cl_add "{\"guid\":\"$G\",\"title\":\"Подготовка\",\"as\":\"ts_ivan\"}" >/dev/null
t $A cl_add "{\"guid\":\"$G\",\"title\":\"Заказать сервер\",\"parent\":\"Подготовка\",\"as\":\"ts_ivan\"}" >/dev/null
t $A cl_add "{\"guid\":\"$G\",\"title\":\"Поставить ОС\",\"parent\":\"Подготовка\",\"important\":true,\"as\":\"ts_ivan\"}" >/dev/null
sync
echo "чек-лист $A: $(show_cl $A $G)"
echo "чек-лист $B: $(show_cl $B $G)"
ok "#23: пункты и иерархия на $B как на $A" $B "sorted((i['TITLE'], i['PARENT']) for i in $T['CHECKLIST'])==[('Заказать сервер','Подготовка'),('Подготовка',None),('Поставить ОС','Подготовка')]" "$G"
ok "#23: GUID пунктов одинаковые" $B "sorted(i['GUID'] for i in $T['CHECKLIST'])==sorted(json.loads(sys.argv[3]))" "$G" "$(t $A state | q "json.dumps(sorted(i['GUID'] for i in $T['CHECKLIST']))" "$G")"
t $B cl_update "{\"guid\":\"$G\",\"title\":\"Заказать сервер\",\"fields\":{\"IS_COMPLETE\":true},\"as\":\"ts_ivan\"}" >/dev/null
sync
ok "#23: отметка «выполнено» с $B дошла до $A" $A "[i['DONE'] for i in $T['CHECKLIST'] if i['TITLE']=='Заказать сервер']==[True]" "$G"

step "2. #23 Удаление пункта без события (новая карточка сохраняет список целиком) — сверка по активности задачи"
t $A cl_delete_v2 "{\"guid\":\"$G\",\"title\":\"Поставить ОС\",\"as\":\"ts_ivan\"}" >/dev/null
sync
echo "чек-лист $B: $(show_cl $B $G)"
ok "#23: удалённый на $A пункт удалён на $B (зарегистрирован, но отсутствует = удалён)" $B "'Поставить ОС' not in [i['TITLE'] for i in $T['CHECKLIST']]" "$G"
echo "ночная сверка $A: $(t $A reconcile | q "d['reconcile'].strip()")"
ok "#23: ночная сверка ничего лишнего не отправила" $A "not any(o['STATUS'] in ('pending','retry','failed','dead') for o in d['outbox'])"

step "3. #24 Чат задачи: автор по GUID, исходная дата, метка PARAMS[TASKSYNC_GUID]; системные — нет"
t $A msg_post "{\"guid\":\"$G\",\"text\":\"Сервер заказан, жду счёт\",\"as\":\"ts_ivan\"}" | q "d['ok']" >/dev/null
sync
echo "чат $A: $(show_chat $A $G)"
echo "чат $B: $(show_chat $B $G)"
ok "#24: сообщение на $B от ts_ivan, с меткой GUID" $B "[(m['AUTHOR'], m['MESSAGE'], bool(m['MARKER'])) for m in $T['CHAT'] if m['AUTHOR']!='system']==[('ts_ivan','Сервер заказан, жду счёт',True)]" "$G"
ok "#24: дата сообщения на $B — исходная (как на $A)" $B "[m['DATE'] for m in $T['CHAT'] if m['AUTHOR']!='system']==json.loads(sys.argv[3])" "$G" "$(t $A state | q "json.dumps([m['DATE'] for m in $T['CHAT'] if m['AUTHOR']!='system'])" "$G")"
ok "#24: системные сообщения не синхронизируются (на $B только свои системные, без метки и GUID)" $B "all(not m['MARKER'] and m['GUID'] is None for m in $T['CHAT'] if m['AUTHOR']=='system')" "$G"

step "4. #24 Автор — сначала участник задачи (без SKIP_USER_CHECK): на $B Олега сняли, пока его сообщение в пути"
t $A task_update "{\"guid\":\"$G\",\"fields\":{\"AUDITORS\":[\"ts_oleg\"]}}" >/dev/null; sync
t $A msg_post "{\"guid\":\"$G\",\"text\":\"Олег: беру установку\",\"as\":\"ts_oleg\"}" >/dev/null
t $B task_update "{\"guid\":\"$G\",\"fields\":{\"AUDITORS\":[]}}" >/dev/null
sync
echo "наблюдатели: $A $(t $A state | q "$T['AUDITORS']" "$G"), $B $(t $B state | q "$T['AUDITORS']" "$G")"
ok "#24: на $B Олег снова наблюдатель и его сообщение есть" $B "'ts_oleg' in $T['AUDITORS'] and any(m['AUTHOR']=='ts_oleg' and m['MESSAGE']=='Олег: беру установку' for m in $T['CHAT'])" "$G"
ok "#24: участники сошлись на $A" $A "$T['AUDITORS']==['ts_oleg']" "$G"

step "5. #24 Правка на $B и удаление на $A"
t $B msg_edit "{\"guid\":\"$G\",\"text\":\"Сервер заказан, жду счёт\",\"new\":\"Сервер заказан, счёт оплачен\",\"as\":\"ts_ivan\"}" | q "d['ok']"
t $A msg_delete "{\"guid\":\"$G\",\"text\":\"Олег: беру установку\",\"as\":\"ts_oleg\"}" | q "d['ok']"
sync
echo "чат $A: $(show_chat $A $G)"
echo "чат $B: $(show_chat $B $G)"
ok "#24: правка с $B дошла до $A" $A "any(m['MESSAGE']=='Сервер заказан, счёт оплачен' for m in $T['CHAT'])" "$G"
ok "#24: удаление с $A дошло до $B" $B "not any(m['MESSAGE']=='Олег: беру установку' and not m['DELETED'] for m in $T['CHAT'])" "$G"

step "6. #25 Файл задачи: содержимое по подписанной ссылке, проверка sha256, Диск получателя"
t $A file_upload '{"name":"смета.txt","content":"итого 100500 руб.","as":"ts_ivan"}' >/dev/null
t $A task_update "{\"guid\":\"$G\",\"as\":\"ts_ivan\",\"fields\":{\"FILES\":[\"смета.txt\"]}}" >/dev/null
sync
echo "файлы $A: $(show_files $A $G)"
echo "файлы $B: $(show_files $B $G)"
ok "#25: файл на $B — тот же sha256, на «Общем диске» в папке модуля" $B "[(f['NAME'], f['SHA256'], f['STORAGE']) for f in $T['FILES']]==[('смета.txt', json.loads(sys.argv[3]), 'Общий диск')]" "$G" "$(t $A state | q "json.dumps([f['SHA256'] for f in $T['FILES']][0])" "$G")"

step "7. #25 Без дублей: тот же файл во второй задаче — повторно не переносится"
G2=$(t $A task_add '{"title":"TS: вторая задача с тем же файлом","responsible":"ts_ivan"}' | q "d['guid']"); sync
t $A task_update "{\"guid\":\"$G2\",\"as\":\"ts_ivan\",\"fields\":{\"FILES\":[\"смета.txt\"]}}" >/dev/null
sync
ok "#25: на $B вторая задача прикрепила тот же файл Диска (DISK_ID совпадает)" $B "[f['DISK_ID'] for f in $T['FILES']]==[f['DISK_ID'] for f in [x for x in d['tasks'] if x['GUID']==sys.argv[3]][0]['FILES']]" "$G" "$G2"
ok "#25: файл зарегистрирован один раз" $B "len([r for r in d['registry'] if r['ENTITY_TYPE']=='file'])==1"

step "8. #25 Вложение комментария: копия в папку чата, тот же GUID"
t $A file_upload '{"name":"фото-стойки.jpg","content":"JPEG: стойка 42U","as":"ts_ivan"}' >/dev/null
t $A msg_post "{\"guid\":\"$G\",\"text\":\"Фото стойки\",\"files\":[\"фото-стойки.jpg\"],\"as\":\"ts_ivan\"}" | q "d['ok']" >/dev/null
sync
ok "ADR-022: сообщение с вложением ждёт, пока файл скачается (очередь файлов после коммита)" $B "not any(m['MESSAGE']=='Фото стойки' for m in $T['CHAT'])" "$G"
echo "outbox $A (сообщение): $(t $A state | q "[(o['STATUS'], o['ATTEMPTS']) for o in d['outbox'] if o['ENTITY_TYPE']=='chat_message' and o['STATUS']!='sent']")"
ok "этап 4, п. 1: сообщение ждёт своё вложение в waiting_dep, попытки не расходуются" $A "any(o['ENTITY_TYPE']=='chat_message' and o['STATUS']=='waiting_dep' and int(o['ATTEMPTS'])==0 for o in d['outbox'])"
ok "этап 4, п. 1: файл на $B уже скачан (задание закрыто)" $B "d['file_jobs']==[]"
# пробуждение — deps_epoch $B в hello (раз в минуту), а не повтор каждые 30 с и не часовая перепроверка
sleep 62; sync
echo "чат $B: $(show_chat $B $G)"
# im 26.1500: системное «добавил файл» в чате задачи тоже несёт файл — системные не синхронизируются, сравниваем сообщения людей
ok "#25: сообщение с файлом на $B, файл в хранилище мессенджера, sha256 как на $A" $B "[[f['NAME'], f['SHA256'], f['STORAGE']] for m in $T['CHAT'] if m['AUTHOR']!='system' for f in m['FILES']]==json.loads(sys.argv[3])" "$G" "$(t $A state | q "json.dumps([(f['NAME'], f['SHA256'], f['STORAGE']) for m in $T['CHAT'] if m['AUTHOR']!='system' for f in m['FILES']])" "$G")"
echo "журнал копии в чат $B: $(t $B state | q "[s['LEVEL']+': '+s['MESSAGE'] for s in d['signals'] if s['CODE']=='chat_file_copy']")"
ok "п. 11: строка журнала — от чьего имени создана копия файла в чате" $B "any(s['CODE']=='chat_file_copy' and s['LEVEL']=='info' and ('от имени автора' in s['MESSAGE'] or 'от системного пользователя' in s['MESSAGE']) for s in d['signals'])"

step "9. #25 Больше лимита (на $B лимит 1 МБ): failed с причиной, задача — без файла; правка на $B его не открепляет"
t $B file_limit '{"mb":1}' >/dev/null
t $A file_upload '{"name":"образ-диска.bin","size":1500000,"as":"ts_ivan"}' >/dev/null
t $A task_update "{\"guid\":\"$G\",\"as\":\"ts_ivan\",\"fields\":{\"FILES\":[\"смета.txt\",\"образ-диска.bin\"],\"TITLE\":\"TS: стенд для этапа 3 (+образ)\"}}" >/dev/null
sync
echo "файлы $B: $(show_files $B $G)"
echo "сигнал $B: $(t $B state | q "[s['MESSAGE'] for s in d['signals'] if s['CODE']=='file_too_large']")"
ok "#25: на $B сигнал file_too_large с именем и лимитом" $B "any(s['CODE']=='file_too_large' and 'образ-диска.bin' in s['MESSAGE'] and 'больше лимита' in s['MESSAGE'] for s in d['signals'])"
ok "#25: задача на $B обновилась без большого файла" $B "$T['TITLE']=='TS: стенд для этапа 3 (+образ)' and [f['NAME'] for f in $T['FILES']]==['смета.txt']" "$G"
t $B task_update "{\"guid\":\"$G\",\"fields\":{\"PRIORITY\":2},\"as\":\"ts_ivan\"}" >/dev/null; sync
ok "#25: правка на $B не открепила на $A файл, которого на $B нет" $A "sorted(f['NAME'] for f in $T['FILES'])==['образ-диска.bin','смета.txt'] and $T['PRIORITY']==2" "$G"

step "9b. этап 4, п. 1: вложение комментария больше лимита — сообщение на $B без файла, с пометкой и сигналом"
t $A file_upload '{"name":"запись-встречи.bin","size":1500000,"as":"ts_ivan"}' >/dev/null
t $A msg_post "{\"guid\":\"$G\",\"text\":\"Запись встречи\",\"files\":[\"запись-встречи.bin\"],\"as\":\"ts_ivan\"}" | q "d['ok']" >/dev/null
sync
echo "чат $B: $(t $B state | q "[m['MESSAGE'] for m in $T['CHAT'] if m['MESSAGE'].startswith('Запись встречи')]" "$G")"
ok "этап 4, п. 1: сообщение опубликовано без вложения, с пометкой «вложение не синхронизировано: имя, причина»" $B "any(m['MESSAGE'].startswith('Запись встречи') and 'вложение не синхронизировано: запись-встречи.bin, больше лимита' in m['MESSAGE'] and m['FILES']==[] for m in $T['CHAT'])" "$G"
ok "этап 4, п. 1: сигнал chat_attachment_missing" $B "any(s['CODE']=='chat_attachment_missing' and 'запись-встречи.bin' in s['MESSAGE'] for s in d['signals'])"

step "10. #25 Открепление с $B: на $A откреплён, с Диска не удалён"
echo "вторая задача до открепления: $A $(t $A state | q "[f['NAME'] for f in $T['FILES']]" "$G2"), $B $(t $B state | q "[f['NAME'] for f in $T['FILES']]" "$G2"), задания файлов $B: $(t $B state | q "len(d['file_jobs'])")"
t $B task_update "{\"guid\":\"$G2\",\"fields\":{\"FILES\":[]},\"as\":\"ts_ivan\"}" >/dev/null
echo "вторая задача на $B после открепления: $(t $B state | q "[f['NAME'] for f in $T['FILES']]" "$G2")"
sync
echo "вторая задача после sync: $A $(t $A state | q "[f['NAME'] for f in $T['FILES']]" "$G2"), $B $(t $B state | q "[f['NAME'] for f in $T['FILES']]" "$G2")"
ok "#25: на $A вторая задача без файла" $A "[x for x in d['tasks'] if x['GUID']==sys.argv[2]][0]['FILES']==[]" "$G2"
ok "#25: файл остался прикреплён к первой задаче на $A" $A "'смета.txt' in [f['NAME'] for f in $T['FILES']]" "$G"

step "10a. #25 Новая версия файла (onAfterAddVersion): тот же файл на $B, содержимое заменено после коммита"
DISK_B=$(t $B state | q "[f['DISK_ID'] for f in $T['FILES'] if f['NAME']=='смета.txt'][0]" "$G")
t $A file_version '{"name":"смета.txt","content":"итого 120000 руб. (версия 2)","as":"ts_ivan"}' | q "d['version']" >/dev/null
sync
echo "файлы $A: $(show_files $A $G)"
echo "файлы $B: $(show_files $B $G)"
ok "п. 13: новая версия на $B — sha256 как у новой версии на $A" $B "[f['SHA256'] for f in $T['FILES'] if f['NAME']=='смета.txt']==json.loads(sys.argv[3])" "$G" "$(t $A state | q "json.dumps([f['SHA256'] for f in $T['FILES'] if f['NAME']=='смета.txt'])" "$G")"
ok "п. 13: на $B тот же файл Диска (версия, не новый файл), GUID файла один" $B "[f['DISK_ID'] for f in $T['FILES'] if f['NAME']=='смета.txt']==[int(sys.argv[3])] and len([r for r in d['registry'] if r['ENTITY_TYPE']=='file' and int(r['LOCAL_ID'])==int(sys.argv[3])])==1" "$G" "$DISK_B"
ok "п. 13: версия без эха — у $A ничего не ждёт отправки" $A "not any(o['STATUS'] in ('pending','retry') for o in d['outbox'])"

step "10b. п. 5: перенос пункта в другой чек-лист — сигнал checklist_parent_changed, без молчаливого расхождения"
t $A cl_add "{\"guid\":\"$G\",\"title\":\"Закупка\",\"as\":\"ts_ivan\"}" >/dev/null
sync
t $A cl_move "{\"guid\":\"$G\",\"title\":\"Заказать сервер\",\"parent\":\"Закупка\",\"as\":\"ts_ivan\"}" | q "d['moved']" >/dev/null
sync
# смену родителя ловит сверка (ревью этапа 3, п. 5): событие сохранения чек-листа её не несёт
echo "сверка $A: $(t $A reconcile | q "d['reconcile'].strip()")"
sync
echo "чек-лист $A: $(show_cl $A $G)"
echo "чек-лист $B: $(show_cl $B $G)"
for s in $A $B; do echo "сигнал $s: $(t $s state | q "[s['MESSAGE'][:160] for s in d['signals'] if s['CODE']=='checklist_parent_changed']")"; done
ok "п. 5: на $B сигнал checklist_parent_changed (получатель не расходится молча)" $B "any(s['CODE']=='checklist_parent_changed' and 'Заказать сервер' in s['MESSAGE'] for s in d['signals'])"
ok "п. 5: v1 — на $B пункт у прежнего родителя (README «Ограничения v1»), остальное сошлось" $B "[(i['PARENT'], i['DONE']) for i in $T['CHECKLIST'] if i['TITLE']=='Заказать сервер']==[('Подготовка', True)] and 'Закупка' in [i['TITLE'] for i in $T['CHECKLIST']]" "$G"

step "10c. п. 12: файл 60 МБ при memory_limit = 128M на обоих стендах — поток, скачивание после коммита"
t $B file_limit '{"mb":100}' >/dev/null
mem_limit 128M
for s in $A $B; do echo "$s memory_limit: $($DOCKER exec -u bitrix ${s}_php php -r '$_SERVER["DOCUMENT_ROOT"]="/opt/www"; define("NOT_CHECK_PERMISSIONS",true); require "/opt/www/bitrix/modules/main/include/prolog_before.php"; echo ini_get("memory_limit");' 2>/dev/null)"; done
t $A file_upload '{"name":"дамп-60мб.bin","size":62914560,"as":"ts_ivan"}' >/dev/null
t $A task_update "{\"guid\":\"$G\",\"as\":\"ts_ivan\",\"fields\":{\"FILES\":[\"смета.txt\",\"образ-диска.bin\",\"дамп-60мб.bin\"]}}" >/dev/null
work $A >/dev/null
ok "п. 12: конверт применён без файла — задание в очереди скачивания $B" $B "any(j['STATUS']=='pending' for j in d['file_jobs']) and 'дамп-60мб.bin' not in [f['NAME'] for f in $T['FILES']]" "$G"
WB=$(work $B); echo "$WB"
if grep -q "дамп-60мб.bin.*скачан потоком" <<<"$WB"; then echo "OK: воркер $B скачал файл потоком (строка журнала выше)"; else echo "FAIL: нет строки о скачивании"; FAILS=$((FAILS+1)); fi
sync
echo "файлы $B: $(show_files $B $G)"
echo "отдача $A: $(t $A state | q "{c['NAME']: c['VALUE'] for c in d['cursors']}")"
ok "п. 12: файл 60 МБ на $B, sha256 как на $A" $B "[(f['SIZE'], f['SHA256']) for f in $T['FILES'] if f['NAME']=='дамп-60мб.bin']==[(62914560, json.loads(sys.argv[3]))]" "$G" "$(t $A state | q "json.dumps([f['SHA256'] for f in $T['FILES'] if f['NAME']=='дамп-60мб.bin'][0])" "$G")"
ok "п. 12: эндпоинт $A отдал 60 МБ потоком, пик памяти отдачи меньше 48 МБ" $A "{c['NAME']: int(c['VALUE']) for c in d['cursors']}.get('file_stream_last_bytes')==62914560 and {c['NAME']: int(c['VALUE']) for c in d['cursors']}.get('file_stream_peak_memory',1<<40) < 48*1048576"
ok "п. 12: очередь скачивания $B пуста" $B "d['file_jobs']==[]"
mem_limit 1024M

step "10d. ADR-032: прикрепление на $A уже прикреплённого файла (Диск делает копию) → открепление на $B"
FILES_T1() { t "$1" state | q "sorted(f['DISK_ID'] for f in $T['FILES'])" "$G"; }
T1A=$(FILES_T1 $A); T1B=$(FILES_T1 $B)
NREG_A=$(t $A state | q "len([r for r in d['registry'] if r['ENTITY_TYPE']=='file'])")
CA=$(t $A attach_copy "{\"guid\":\"$G2\",\"from\":\"$G\",\"name\":\"смета.txt\",\"as\":\"ts_ivan\"}" | q "d['copy']")
sync
echo "вторая задача: $A $(show_files $A $G2) (копия #$CA), $B $(show_files $B $G2)"
ok "ADR-032: на $A вторая задача — копия Диска (новый ID файла, не прикреплённый к первой)" $A "[f['DISK_ID'] for f in $T['FILES']]==[int(sys.argv[3])] and int(sys.argv[3]) not in json.loads(sys.argv[4])" "$G2" "$CA" "$T1A"
ok "ADR-032: на $B вторая задача — тот же файл, что у первой (GUID исходника)" $B "[f['DISK_ID'] for f in $T['FILES']]==[f['DISK_ID'] for f in [x for x in d['tasks'] if x['GUID']==sys.argv[3]][0]['FILES'] if f['NAME']=='смета.txt']" "$G2" "$G"
ok "ADR-032: копия на $A без своего GUID (реестр файлов не вырос)" $A "len([r for r in d['registry'] if r['ENTITY_TYPE']=='file'])==int(sys.argv[2])" "$NREG_A"
t $B task_update "{\"guid\":\"$G2\",\"fields\":{\"FILES\":[]},\"as\":\"ts_ivan\"}" >/dev/null; sync
ok "ADR-032: открепление на $B дошло до $A" $A "$T['FILES']==[]" "$G2"
ok "ADR-032: исходник в первой задаче на $A не тронут" $A "sorted(f['DISK_ID'] for f in $T['FILES'])==json.loads(sys.argv[3])" "$G" "$T1A"

step "10e. ADR-032: прикрепление на $B уже прикреплённого файла (копия на $B) → открепление на $A"
CB=$(t $B attach_copy "{\"guid\":\"$G2\",\"from\":\"$G\",\"name\":\"смета.txt\",\"as\":\"ts_ivan\"}" | q "d['copy']")
sync
echo "вторая задача: $A $(show_files $A $G2), $B $(show_files $B $G2) (копия #$CB)"
ok "ADR-032: на $B вторая задача — копия Диска" $B "[f['DISK_ID'] for f in $T['FILES']]==[int(sys.argv[3])] and int(sys.argv[3]) not in json.loads(sys.argv[4])" "$G2" "$CB" "$T1B"
ok "ADR-032: прикрепление с $B дошло до $A (смета, то же содержимое)" $A "[f['SHA256'] for f in $T['FILES']]==[f['SHA256'] for f in [x for x in d['tasks'] if x['GUID']==sys.argv[3]][0]['FILES'] if f['NAME']=='смета.txt']" "$G2" "$G"
t $A task_update "{\"guid\":\"$G2\",\"fields\":{\"FILES\":[]},\"as\":\"ts_ivan\"}" >/dev/null; sync
ok "ADR-032: открепление на $A дошло до $B" $B "$T['FILES']==[]" "$G2"
ok "ADR-032: исходник в первой задаче на $B не тронут" $B "sorted(f['DISK_ID'] for f in $T['FILES'])==json.loads(sys.argv[3])" "$G" "$T1B"

step "10f. ADR-032: повторное прикрепление копии и удаление копии на Диске (в корзину) — доходят в обе стороны"
CA=$(t $A attach_copy "{\"guid\":\"$G2\",\"from\":\"$G\",\"name\":\"смета.txt\",\"as\":\"ts_ivan\"}" | q "d['copy']"); sync
ok "ADR-032: повторное прикрепление на $A дошло до $B" $B "len($T['FILES'])==1" "$G2"
t $A file_trash "{\"id\":$CA,\"as\":\"ts_ivan\"}" | q "d['ok']" >/dev/null; sync
echo "после удаления копии #$CA на $A: $A $(show_files $A $G2), $B $(show_files $B $G2)"
ok "ADR-032: удаление копии на $A (в корзину Диска) — на $B вторая задача без файла" $B "$T['FILES']==[]" "$G2"
CB=$(t $B attach_copy "{\"guid\":\"$G2\",\"from\":\"$G\",\"name\":\"смета.txt\",\"as\":\"ts_ivan\"}" | q "d['copy']"); sync
ok "ADR-032: повторное прикрепление на $B дошло до $A" $A "len($T['FILES'])==1" "$G2"
t $B file_trash "{\"id\":$CB,\"as\":\"ts_ivan\"}" | q "d['ok']" >/dev/null; sync
ok "ADR-032: удаление копии на $B (в корзину Диска) — на $A вторая задача без файла" $A "$T['FILES']==[]" "$G2"
ok "ADR-032: исходник в первой задаче на $A не тронут" $A "sorted(f['DISK_ID'] for f in $T['FILES'])==json.loads(sys.argv[3])" "$G" "$T1A"
ok "ADR-032: исходник в первой задаче на $B не тронут" $B "sorted(f['DISK_ID'] for f in $T['FILES'])==json.loads(sys.argv[3])" "$G" "$T1B"

step "11. Итог: очереди"
for s in $A $B; do echo "$s outbox: $(t $s state | q "sorted(set((o['ENTITY_TYPE'], o['STATUS']) for o in d['outbox']))")"; done
ok "на $A нет dead/retry" $A "not any(o['STATUS'] in ('dead','retry','waiting_dep') for o in d['outbox'])"
ok "на $B нет dead/retry" $B "not any(o['STATUS'] in ('dead','retry','waiting_dep') for o in d['outbox'])"
ok "очереди скачивания файлов пусты" $B "d['file_jobs']==[]"
for s in $A $B; do ok "п. 14: на $s нет clock_skew с отрицательным «впереди»" $s "not any(s['CODE']=='clock_skew' and 'на -' in s['MESSAGE'] for s in d['signals'])"; done
for s in $A $B; do echo "$s ID задачи: $(t $s state | q "$T['ID']" "$G")"; done
echo "G=$G G2=$G2"
echo
[ "$FAILS" -eq 0 ] && echo "ИТОГ: все проверки OK" || { echo "ИТОГ: FAIL=$FAILS"; exit 1; }
