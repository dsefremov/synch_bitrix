<?php
// Проверка ядра на стенде образцовой сущностью stub_note (#19): stands/stub.sh <stand> <action> [json-аргументы]
//   add {"title":..,"body":..,"tags":[..]} | update {"guid":..,"fields":{..}} | delete {"guid":..}
//   state — заметки, реестр, outbox, inbox, курсоры, журнал конфликтов, «грязные» GUID, сигналы (JSON)
//   reset — очистить таблицы модуля и заметки (только тестовые стенды)
//   replay {"seq":N} — вернуть отправленный конверт в очередь (имитация потерянного ответа)
//   caps — подписанный GET capabilities второго стенда
//   echo {"guid":..} — повторное «событие» без правки (проверка гашения эха по хешу)
//   restore {"guid":..} — вернуть заметку из «корзины» (ADR-011)
//   dead — имитация исчерпанных попыток у замороженных pending-записей (ADR-012), только стенды
//   heartbeat_age {"seconds":N} — «состарить» пульс воркера (ADR-014), только стенды
declare(strict_types=1);
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Entity\Stub\NoteHandler;

Loader::includeModule('dsefremov.tasksync') || exit(1);
Option::set('dsefremov.tasksync', 'enable_stub_handler', 'Y');
$s = ServiceFactory::get();
$notes = $s->stubNotes ?? exit("stub handler выключен\n");
$action = getenv('STUB_ACTION') ?: 'state';
$args = json_decode(getenv('STUB_ARGS') ?: '{}', true) ?: [];
$localId = static function (array $args) use ($s): int {
    $r = $s->node->registry->findByGuid((string) ($args['guid'] ?? ''));

    return (int) ($r?->localId ?? exit("guid не найден\n"));
};
$out = ['node' => $s->node->nodeId, 'action' => $action];
switch ($action) {
    case 'add':
        $id = $notes->add((string) ($args['title'] ?? ''), (string) ($args['body'] ?? ''), array_values((array) ($args['tags'] ?? [])));
        $out['guid'] = $s->node->registry->findByLocal(NoteHandler::TYPE, $id)?->guid;
        break;
    case 'update':
        $notes->update($localId($args), (array) ($args['fields'] ?? []));
        break;
    case 'delete':
        $notes->delete($localId($args));
        break;
    case 'restore': // из «корзины» заглушки — событие restore (ADR-011)
        $out['restored'] = $notes->restore($localId($args));
        break;
    case 'dead': // только для стендов: имитация исчерпанных попыток у замороженных записей (ADR-012)
        foreach ($s->db->fetchAll("SELECT ID, LOWER(HEX(GUID)) AS H, ENTITY_TYPE FROM b_tasksync_outbox WHERE STATUS = 'pending' AND SEQ IS NOT NULL") as $row) {
            $status = $s->node->outbox->markRetry((int) $row['ID'], 'стенд: попытки исчерпаны (имитация)', $s->node->now(), new Dsefremov\Tasksync\Queue\Backoff(maxAttempts: 1));
            if ($status === 'dead') {
                $guid = Dsefremov\Tasksync\Guid\Uuid::fromBinary((string) hex2bin((string) $row['H']));
                $s->node->dirty->add($guid, (string) $row['ENTITY_TYPE'], 'dead', $s->node->now());
                $s->node->signal('outbox_dead', sprintf('outbox #%d (%s) — dead (имитация на стенде)', (int) $row['ID'], $guid));
            }
            $out['dead'][] = (int) $row['ID'];
        }
        break;
    case 'heartbeat_age': // только для стендов: «состарить» пульс воркера (ADR-014)
        $s->node->cursors->set('worker_heartbeat', $s->node->now() - (int) ($args['seconds'] ?? 400));
        break;
    case 'caps':
        $r = $s->peerClient()->call('capabilities', null);
        $out['peer_capabilities'] = ['http' => $r->status, 'body' => $r->json() ?? $r->body, 'error' => $r->error];
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
        exit;
    case 'reset': // только для тестовых стендов: очистить таблицы модуля и заметки
        foreach (['guid', 'guid_alias', 'state', 'field_state', 'outbox', 'inbox', 'conflict_log', 'nonce', 'cursor', 'signal', 'dirty', 'set_state', 'stub_note', 'run', 'file_lineage'] as $t) {
            $s->db->execute('DELETE FROM b_tasksync_' . $t);
        }
        $s->node->epochMarker?->clear(); // метка эпохи (#29): иначе пустые таблицы выглядели бы восстановлением из бэкапа
        break;
    case 'replay': // имитация потерянного ответа: отправленный конверт снова в очередь (тот же event_id)
        $s->db->execute('UPDATE b_tasksync_outbox SET STATUS = ?, NEXT_ATTEMPT_AT = 0 WHERE SEQ = ?', ['pending', (int) ($args['seq'] ?? 0)]);
        break;
    case 'echo':
        $out['recorder'] = $s->recorder->onLocalChange(NoteHandler::TYPE, $localId($args));
        break;
}
$db = $s->db;
$out['notes'] = $notes->all();
$out['registry'] = $db->fetchAll("SELECT LOWER(HEX(GUID)) AS GUID, ENTITY_TYPE, LOCAL_ID, ORIGIN_NODE, STATE, HLC_DELETED, HLC_RESTORED FROM b_tasksync_guid ORDER BY ID");
$out['outbox'] = $db->fetchAll('SELECT ID, SEQ, OP, STATUS, ATTEMPTS, LAST_ERROR, GAP_STATE FROM b_tasksync_outbox ORDER BY ID');
$out['inbox'] = $db->fetchAll('SELECT SEQ, ORIGIN_NODE, STATUS, RESULT FROM b_tasksync_inbox ORDER BY ID');
$out['cursors'] = $db->fetchAll('SELECT NAME, VALUE FROM b_tasksync_cursor ORDER BY NAME');
$out['conflicts'] = $db->fetchAll('SELECT FIELD, RULE_CODE, WINNER_HLC, LOSER_HLC, LOSER_VALUE FROM b_tasksync_conflict_log ORDER BY ID');
$out['dirty'] = $db->fetchAll('SELECT LOWER(HEX(GUID)) AS GUID, ENTITY_TYPE, REASON FROM b_tasksync_dirty ORDER BY SINCE');
$out['signals'] = $db->fetchAll('SELECT CODE, MESSAGE FROM b_tasksync_signal ORDER BY ID');
$out['sets'] = $db->fetchAll('SELECT LOWER(HEX(GUID)) AS GUID, FIELD, ELEM, PRESENT, HLC FROM b_tasksync_set_state ORDER BY GUID, FIELD, ELEM');
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
