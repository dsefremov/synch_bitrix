<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Im;

use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Delete\DeleteService;
use Bitrix\Im\V2\Message\Delete\DeletionMode;
use Bitrix\Im\V2\Message\Update\UpdateService;
use Bitrix\Im\V2\Service\Context;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use Dsefremov\Tasksync\Entity\Chat\ChatGateway;

/**
 * Чат задачи в im (#24, ADR-006/007, prototypes/README #5, #9): чат — b_im_chat ENTITY_TYPE=TASKS_TASK;
 * отправка CIMMessenger::Add от имени автора с MESSAGE_DATE в формате сайта и PARAMS[TASKSYNC_GUID];
 * правка и удаление — V2 UpdateService/DeleteService (CIMMessenger::Update/Delete требуют push-сервер). SKIP_USER_CHECK не используется:
 * автор к этому моменту уже участник задачи (обработчик) и, значит, участник чата.
 */
final class ChatGatewayBitrix implements ChatGateway
{
    /**
     * @param (\Closure(string): void)|null $log строка журнала (от чьего имени создана копия файла в чате)
     */
    public function __construct(private readonly ?\Closure $log = null) {}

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
            'FILE_IDS' => array_map(
                static fn(array $p): int => (int) $p['PARAM_VALUE'],
                Application::getConnection()->query('SELECT PARAM_VALUE FROM b_im_message_param WHERE MESSAGE_ID = ' . $messageId . " AND PARAM_NAME = 'FILE_ID' ORDER BY ID")->fetchAll(),
            ),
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

    public function add(int $taskId, int $authorId, string $message, string $dateIso, string $guid, array $fileIds = []): int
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
        // вложения (#25): копия файла в папку чата от имени автора — как «прикрепить с Диска»
        $copies = [];
        foreach ($fileIds as $fileId) {
            // нет прав автора на папку модуля (не сотрудник) — копия от системного пользователя: файл уже
            // прошёл проверку прав на стенде автора (как откат на администратора в шлюзе задач, ADR-018)
            $asUser = $authorId;
            $copy = \CIMDisk::SaveFromLocalDisk($chatId, $fileId, false, $authorId);
            if (!$copy instanceof \Bitrix\Disk\File) {
                $asUser = 0;
                $copy = \CIMDisk::SaveFromLocalDisk($chatId, $fileId, false, 0);
            }
            if (!$copy instanceof \Bitrix\Disk\File) {
                throw new \RuntimeException(sprintf('файл #%d не скопирован в чат задачи #%d', $fileId, $taskId));
            }
            $copies[] = (int) $copy->getId();
            if ($this->log !== null) {
                ($this->log)(sprintf(
                    'копия файла Диска #%d → #%d в чат задачи #%d (сообщение %s) создана от %s',
                    $fileId,
                    (int) $copy->getId(),
                    $taskId,
                    $guid,
                    $asUser === $authorId
                        ? sprintf('имени автора #%d', $authorId)
                        : sprintf('системного пользователя (ID 0): у автора #%d нет прав на файл в папке модуля', $authorId),
                ));
            }
        }
        global $APPLICATION;
        $APPLICATION->ResetException();
        $extra = $copies === [] ? [] : ['FILES' => $copies];
        $id = (int) \CIMMessenger::Add($extra + [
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
        if ($current === null || $current['DELETED'] || $message === '') {
            return; // пустой текст при правке означает удаление — не путать
        }
        // правка уже разрешена на стенде-источнике; CIMMessenger::Update без push-сервера всегда false
        $r = (new UpdateService(new Message($messageId)))->withoutCheckAccess()->setUrlPreview(false)->update(['MESSAGE' => $message]);
        if (!$r->isSuccess()) {
            throw new \RuntimeException('UpdateService: ' . implode('; ', $r->getErrorMessages()));
        }
    }

    public function delete(int $messageId): void
    {
        $current = $this->get($messageId);
        if ($current === null || $current['DELETED']) {
            return;
        }
        // мягкое удаление, как из чата: остаётся «сообщение удалено»
        $r = DeleteService::getInstanceByMessage(new Message($messageId))
            ->setContext((new Context())->setUserId($current['AUTHOR_ID']))
            ->setMode(DeletionMode::Soft)
            ->delete();
        if (!$r->isSuccess()) {
            throw new \RuntimeException('DeleteService: ' . implode('; ', $r->getErrorMessages()));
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
