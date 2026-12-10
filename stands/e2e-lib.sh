# Общие помощники e2e-сценариев (подключаются через «. ./e2e-lib.sh»; t — вызов stands/tasks.sh сценария).
# newtask <стенд> '<json task_add>' — GUID новой задачи. Пустой GUID (событие модуля не записало задачу) —
# стоп сразу (этап 5, п. 7а), а не каскад непонятных FAIL дальше: при set -e «G=$(newtask …)» прерывает сценарий.
# провал проверки в конвейере («cli … | okj …») должен увеличивать FAILS основного сценария
shopt -s lastpipe
newtask() {
    local raw g
    raw=$(t "$1" task_add "$2")
    g=$(python3 -c "
import json,sys
try: d=json.loads(sys.argv[1])
except ValueError: d={}
g=d.get('guid') if isinstance(d, dict) else None
print(g if isinstance(g, str) else '')" "$raw")
    if [ -z "$g" ]; then
        echo "STOP: $1 task_add $2 — GUID пуст, ответ: ${raw:0:300}" >&2
        echo "ИТОГ: стоп — task_add без GUID на $1" >&2
        return 3
    fi
    echo "$g"
}
