<?php
// Проверка ядра на стенде образцовой сущностью stub_note (#19): stands/stub.sh <stand> <action> [json-аргументы]
//   add {"title":..,"body":..,"tags":[..]} | update {"guid":..,"fields":{..}} | delete {"guid":..}
//   state — заметки, реестр, outbox, inbox, курсоры, журнал конфликтов (JSON)
//   reset — очистить таблицы модуля и заметки (только тестовые стенды)
//   replay {"seq":N} — вернуть отправленный конверт в очередь (имитация потерянного ответа)
//   caps — подписанный GET capabilities второго стенда
//   echo {"guid":..} — повторное «событие» без правки (проверка гашения эха по хешу)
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
    case 'caps':
        $r = $s->peerClient()->call('capabilities', null);
        $out['peer_capabilities'] = ['http' => $r->status, 'body' => $r->json() ?? $r->body, 'error' => $r->error];
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
        exit;
    case 'reset': // только для тестовых стендов: очистить таблицы модуля и заметки
        foreach (['guid', 'guid_alias', 'state', 'field_state', 'outbox', 'inbox', 'conflict_log', 'nonce', 'cursor', 'stub_note'] as $t) {
            $s->db->execute('DELETE FROM b_tasksync_' . $t);
        }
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
$out['registry'] = $db->fetchAll("SELECT LOWER(HEX(GUID)) AS GUID, ENTITY_TYPE, LOCAL_ID, ORIGIN_NODE, STATE, HLC_DELETED FROM b_tasksync_guid ORDER BY ID");
$out['outbox'] = $db->fetchAll('SELECT ID, SEQ, OP, STATUS, ATTEMPTS, LAST_ERROR FROM b_tasksync_outbox ORDER BY ID');
$out['inbox'] = $db->fetchAll('SELECT SEQ, ORIGIN_NODE, STATUS, RESULT FROM b_tasksync_inbox ORDER BY ID');
$out['cursors'] = $db->fetchAll('SELECT NAME, VALUE FROM b_tasksync_cursor ORDER BY NAME');
$out['conflicts'] = $db->fetchAll('SELECT FIELD, RULE_CODE, WINNER_HLC, LOSER_HLC, LOSER_VALUE FROM b_tasksync_conflict_log ORDER BY ID');
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
