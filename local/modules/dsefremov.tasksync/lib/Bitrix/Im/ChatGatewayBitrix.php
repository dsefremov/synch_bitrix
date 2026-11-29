<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Im;

use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Dsefremov\Tasksync\Entity\Chat\ChatGateway;

/**
 * Чат задачи в im (#24, ADR-006/007, prototypes/README #5, #9): чат — b_im_chat ENTITY_TYPE=TASKS_TASK;
 * отправка CIMMessenger::Add от имени автора с MESSAGE_DATE в формате сайта и PARAMS[TASKSYNC_GUID];
 * правка и удаление — CIMMessenger::Update/Delete от имени автора. SKIP_USER_CHECK не используется:
 * автор к этому моменту уже участник задачи (обработчик) и, значит, участник чата.
 */
final class ChatGatewayBitrix implements ChatGateway
{
    public const MARKER = 'TASKSYNC_GUID';

    public function get(int $messageId): ?array
    {
        $row = Application::getConnection()->query(
            'SELECT m.ID, m.AUTHOR_ID, m.MESSAGE, UNIX_TIMESTAMP(m.DATE_CREATE) AS TS, c.ENTITY_ID,'
            . " (SELECT p.PARAM_VALUE FROM b_im_message_param p WHERE p.MESSAGE_ID = m.ID AND p.PARAM_NAME = 'IS_DELETED' LIMIT 1) AS IS_DELETED"
            . " FROM b_im_message m JOIN b_im_chat c ON c.ID = m.CHAT_ID AND c.ENTITY_TYPE = 'TASKS_TASK' WHERE m.ID = " . $messageId,
        )->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'TASK_ID' => (int) $row['ENTITY_ID'],
            'AUTHOR_ID' => (int) $row['AUTHOR_ID'],
            'MESSAGE' => (string) $row['MESSAGE'],
            'DATE' => gmdate('Y-m-d\TH:i:s+00:00', (int) $row['TS']),
            'SYSTEM' => (int) $row['AUTHOR_ID'] === 0,
            'DELETED' => $row['IS_DELETED'] === 'Y',
        ];
    }

    public function findByMarker(int $taskId, string $guid): ?int
    {
        $c = Application::getConnection();
        $row = $c->query(
            'SELECT m.ID FROM b_im_message_param p JOIN b_im_message m ON m.ID = p.MESSAGE_ID'
            . " JOIN b_im_chat c ON c.ID = m.CHAT_ID AND c.ENTITY_TYPE = 'TASKS_TASK' AND c.ENTITY_ID = '" . $taskId . "'"
            . " WHERE p.PARAM_NAME = '" . self::MARKER . "' AND p.PARAM_VALUE = '" . $c->getSqlHelper()->forSql($guid) . "' LIMIT 1",
        )->fetch();

        return $row === false ? null : (int) $row['ID'];
    }

    public function add(int $taskId, int $authorId, string $message, string $dateIso, string $guid): int
    {
        $chatId = $this->chatId($taskId);
        if (!$this->isMember($chatId, $authorId)) {
            // наблюдатель только что добавлен — участие в чате может прийти фоновым заданием
            $app = Application::getInstance();
            (new \ReflectionMethod($app, 'runBackgroundJobs'))->invoke($app);
            if (!$this->isMember($chatId, $authorId)) {
                throw new \RuntimeException(sprintf('автор #%d ещё не участник чата задачи #%d', $authorId, $taskId));
            }
        }
        global $APPLICATION;
        $APPLICATION->ResetException();
        $id = (int) \CIMMessenger::Add([
            'DIALOG_ID' => 'chat' . $chatId,
            'MESSAGE_TYPE' => 'X',
            'FROM_USER_ID' => $authorId,
            'MESSAGE' => $message,
            // формат сайта: ISO даёт TypeError (prototypes/README #9)
            'MESSAGE_DATE' => (string) DateTime::createFromTimestamp((int) strtotime($dateIso)),
            'PARAMS' => [self::MARKER => $guid],
        ]);
        if ($id <= 0) {
            $ex = $APPLICATION->GetException();
            throw new \RuntimeException('CIMMessenger::Add: ' . ($ex ? $ex->GetString() : 'сообщение не создано'));
        }

        return $id;
    }

    public function update(int $messageId, string $message): void
    {
        $current = $this->get($messageId);
        if ($current === null || $message === '') {
            return; // пустой текст в Update означает удаление — не путать
        }
        if (!\CIMMessenger::Update($messageId, $message, true, true, $current['AUTHOR_ID'], true)) {
            throw new \RuntimeException('CIMMessenger::Update: сообщение #' . $messageId . ' не изменено');
        }
    }

    public function delete(int $messageId): void
    {
        $current = $this->get($messageId);
        if ($current !== null && !$current['DELETED']) {
            \CIMMessenger::Delete($messageId, $current['AUTHOR_ID'], false, true);
        }
    }

    private function chatId(int $taskId): int
    {
        $row = Application::getConnection()->query("SELECT ID FROM b_im_chat WHERE ENTITY_TYPE = 'TASKS_TASK' AND ENTITY_ID = '" . $taskId . "'")->fetch();
        if ($row === false) {
            throw new \RuntimeException('у задачи #' . $taskId . ' ещё нет чата');
        }

        return (int) $row['ID'];
    }

    private function isMember(int $chatId, int $userId): bool
    {
        return Application::getConnection()->query('SELECT 1 FROM b_im_relation WHERE CHAT_ID = ' . $chatId . ' AND USER_ID = ' . $userId)->fetch() !== false;
    }
}
