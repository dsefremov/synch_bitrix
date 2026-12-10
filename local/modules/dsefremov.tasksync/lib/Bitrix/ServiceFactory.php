<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix;

use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Dsefremov\Tasksync\Bitrix\Disk\FileGatewayBitrix;
use Dsefremov\Tasksync\Bitrix\Im\ChatGatewayBitrix;
use Dsefremov\Tasksync\Bitrix\Tasks\ChecklistGatewayBitrix;
use Dsefremov\Tasksync\Bitrix\Tasks\ClassicTaskGateway;
use Dsefremov\Tasksync\Bitrix\Tasks\GroupGatewayBitrix;
use Dsefremov\Tasksync\Bitrix\Tasks\UserGatewayBitrix;
use Dsefremov\Tasksync\Clock\SystemTimeSource;
use Dsefremov\Tasksync\Entity\AutocreateLimit;
use Dsefremov\Tasksync\Entity\Chat\ChatMessageHandler;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistHandler;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistReconciler;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\HandlerRegistry;
use Dsefremov\Tasksync\Entity\Stub\NoteHandler;
use Dsefremov\Tasksync\Entity\Stub\NoteStore;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\NodeRefs;
use Dsefremov\Tasksync\Transport\CurlPeerClient;
use Dsefremov\Tasksync\Transport\PeerFileFetcher;
use Dsefremov\Tasksync\Transport\RequestVerifier;
use Dsefremov\Tasksync\Transport\SqlNonceStore;
use Dsefremov\Tasksync\Transport\TransportConfig;

/**
 * Сборка служб модуля на портале. Настройки пары — .settings_extra.php (`dsefremov.tasksync`) и env;
 * обработчики сущностей — событие модуля OnTaskSyncCollectHandlers (docs/handlers.md).
 */
final class ServiceFactory
{
    public const RECONCILE_LOCK = 'tasksync_reconcile';
    public const EVENT_COLLECT_HANDLERS = 'OnTaskSyncCollectHandlers';

    private static ?self $instance = null;

    public readonly TransportConfig $config;
    public readonly BitrixDb $db;
    public readonly HandlerRegistry $handlers;
    public readonly Node $node;
    public readonly ChangeRecorder $recorder;
    public ?NoteStore $stubNotes = null;
    /** сверка чек-листов (#23): по активности задачи и ночью; null — задачи не синхронизируются */
    public ?ChecklistReconciler $checklists = null;
    public ?\Dsefremov\Tasksync\Entity\Checklist\ChecklistRevisionWatch $checklistWatch = null;
    /** напоминания пользователей в задачах (ADR-034): правка и удаление без событий — отпечатки на каждом проходе */
    public ?\Dsefremov\Tasksync\Entity\Reminder\ReminderWatch $reminderWatch = null;

    private function __construct()
    {
        $settings = Configuration::getValue(Module::ID);
        $this->config = TransportConfig::fromArray(\is_array($settings) ? $settings : [], getenv());
        $this->db = BitrixDb::portal();
        $this->handlers = new HandlerRegistry();
        if (Option::get(Module::ID, 'enable_stub_handler', 'N') === 'Y') {
            $this->stubNotes = new NoteStore($this->db);
            $this->stubNotes->ensureTable();
            $this->handlers->register(new NoteHandler($this->stubNotes));
        }
        // другие модули (и обработчики задач/чата этого модуля) регистрируют свои типы здесь
        (new Event(Module::ID, self::EVENT_COLLECT_HANDLERS, ['registry' => $this->handlers]))->send();

        $this->node = new Node($this->db, $this->config->nodeId, $this->config->peerNodeId, $this->config->primaryNode, $this->handlers, new SystemTimeSource());
        $this->node->actAs = ActingUser::run(...);
        // срок хранения и лимит outbox (#28, ARCH 3.13.3): опции outbox_retention_days, outbox_max_rows, outbox_max_mb
        $this->node->limits = new \Dsefremov\Tasksync\Queue\OutboxLimits(
            max(1, (int) Option::get(Module::ID, 'outbox_retention_days', '14')) * 86400,
            max(10, (int) Option::get(Module::ID, 'outbox_max_rows', '100000')),
            max(1, (int) Option::get(Module::ID, 'outbox_max_mb', '500')) * 1024 * 1024,
        );
        // запрос недостающей зависимости у пира (#28): через dependency_request_minutes ожидания, по умолчанию 10, минимум 1
        $depMinutes = trim((string) Option::get(Module::ID, 'dependency_request_minutes', '10'));
        $this->node->dependencyRequestAfter = ($depMinutes === '' ? 10 : max(1, (int) $depMinutes)) * 60;
        // метка эпохи вне БД (#29): БД восстановлена из бэкапа без этого файла — новая эпоха и полная пересинхронизация.
        // Опция epoch_marker_path — файл вне каталогов, попадающих в бэкап БД (по умолчанию upload модуля)
        $this->node->epochMarker = new \Dsefremov\Tasksync\Sync\FileEpochMarker(self::epochMarkerPath());
        $this->node->signalSink = static function (string $code, string $message): void {
            AddMessage2Log(sprintf('[tasksync] сигнал %s: %s', $code, $message), Module::ID);
        };
        // задачи, пользователи, группы (#20–#22): после узла — обработчикам нужен реестр GUID
        if (Option::get(Module::ID, 'enable_task_sync', 'Y') === 'Y' && Loader::includeModule('tasks') && Loader::includeModule('socialnetwork')) {
            $refs = new NodeRefs($this->node);
            $limit = (int) Option::get(Module::ID, 'autocreate_user_limit', (string) AutocreateLimit::DEFAULT_LIMIT);
            $this->handlers->register(new UserHandler(new UserGatewayBitrix($this->config->nodeId), new AutocreateLimit($this->node->cursors, 'user', $limit, $this->node->bumpDepsEpoch(...))));
            $this->handlers->register(new GroupHandler(new GroupGatewayBitrix(), $refs));
            $taskGateway = new ClassicTaskGateway();
            $this->handlers->register(new TaskHandler($taskGateway, $refs));
            if (Loader::includeModule('disk')) {
                // #25: лимит файла — 100 МБ по умолчанию (опция max_file_size_mb); содержимое — по подписанной ссылке пира
                $maxMb = (int) Option::get(Module::ID, 'max_file_size_mb', (string) intdiv(FileHandler::DEFAULT_MAX_BYTES, 1024 * 1024));
                $this->handlers->register(new FileHandler(new FileGatewayBitrix(), new PeerFileFetcher(
                    fn(): CurlPeerClient => $this->peerClient(),
                    static fn(): int => time(),
                ), max(1, $maxMb) * 1024 * 1024));
            }
            if (Loader::includeModule('im')) {
                $this->handlers->register(new ChatMessageHandler(new ChatGatewayBitrix(function (string $line): void {
                    $this->node->signal(SqlSignalLog::CHAT_FILE_COPY, $line); // уровень info; в журнал портала — через signalSink
                }), $taskGateway, $refs, $this->node->owners, (new \Dsefremov\Tasksync\Sync\AttachmentStates($this->node))(...), $this->node->signal(...)));
            }
            if (\Dsefremov\Tasksync\Bitrix\Tasks\ReminderGatewayBitrix::isAvailable()) {
                $reminderGateway = new \Dsefremov\Tasksync\Bitrix\Tasks\ReminderGatewayBitrix();
                $reminderSets = new \Dsefremov\Tasksync\State\SqlReminderSets($this->db);
                $this->handlers->register(new \Dsefremov\Tasksync\Entity\Reminder\ReminderHandler($reminderGateway, $reminderSets, $refs));
            }
            $checklistGateway = new ChecklistGatewayBitrix();
            $this->handlers->register(new ChecklistHandler($checklistGateway, $refs, $this->node->owners, function (string $key, string $message): void {
                $this->node->signalOnce($key, ChecklistHandler::SIGNAL_PARENT_CHANGED, $message);
            }));
        }
        $this->recorder = new ChangeRecorder($this->node);
        if (isset($checklistGateway)) {
            $this->checklists = new ChecklistReconciler($this->node, $this->recorder, $checklistGateway, $this->node->owners);
            // tasks 26.1100: удаление пункта в новой карточке видно только по ревизии чек-листа (ADR-031)
            $db = $this->db;
            $this->checklistWatch = new \Dsefremov\Tasksync\Entity\Checklist\ChecklistRevisionWatch($this->node, $this->checklists, static function () use ($db): array {
                if ($db->fetchOne("SELECT 1 AS X FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'b_tasks_checklist_revision'") === null) {
                    return []; // ядро до ревизий чек-листа: хватает ACTIVITY_DATE
                }
                $out = [];
                foreach ($db->fetchAll("SELECT ENTITY_ID, REVISION FROM b_tasks_checklist_revision WHERE ENTITY_TYPE = 'task'") as $row) {
                    $out[(int) $row['ENTITY_ID']] = (int) $row['REVISION'];
                }

                return $out;
            });
        }
        if (isset($reminderGateway, $reminderSets)) {
            $this->reminderWatch = new \Dsefremov\Tasksync\Entity\Reminder\ReminderWatch($this->node, $this->recorder, $reminderGateway, $reminderSets);
        }
        $this->stubNotes?->listen(function (string $op, int $id): void {
            $this->recorder->onLocalChange(NoteHandler::TYPE, $id, match ($op) {
                'delete' => 'delete',
                'restore' => 'restore',
                default => 'upsert',
            });
        });
    }

    public static function get(): self
    {
        return self::$instance ??= new self();
    }

    public function verifier(): RequestVerifier
    {
        return new RequestVerifier($this->config, new SqlNonceStore($this->db));
    }

    /** Путь метки эпохи (#29): опция epoch_marker_path, по умолчанию upload модуля — тогда предупреждение (ADR-028) */
    public static function epochMarkerPath(): string
    {
        $path = trim((string) Option::get(Module::ID, 'epoch_marker_path', ''));

        return $path !== '' ? $path : \Dsefremov\Tasksync\Sync\FileEpochMarker::defaultPath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    }

    /** Предупреждение, если метка эпохи попадает в бэкап файлов сайта (null — всё в порядке) */
    public static function epochMarkerWarning(): ?string
    {
        return \Dsefremov\Tasksync\Sync\FileEpochMarker::backupWarning(self::epochMarkerPath(), (string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    }

    public function peerClient(): CurlPeerClient
    {
        return new CurlPeerClient($this->config);
    }

    /** Первичная выгрузка и решения по неоднозначным парам — общий вход для CLI (cli/initial.php) и админки */
    public function initialSync(): \Dsefremov\Tasksync\Initial\InitialSync
    {
        return new \Dsefremov\Tasksync\Initial\InitialSync(
            $this->node,
            new \Dsefremov\Tasksync\Bitrix\Initial\BitrixLocalInventory($this->db),
            new \Dsefremov\Tasksync\Bitrix\Initial\BitrixUfProbe($this->db),
            $this->peerClient(),
        );
    }

    /**
     * Сверка по хэшам (#30) под блокировкой БД tasksync_reconcile (общая с cli/reconcile.php): параллельный запуск
     * из cron, CLI и админки исключён. Отдельный процесс от воркера — живую отправку не блокирует.
     *
     * @return array<string, mixed>
     */
    public function reconcile(bool $dryRun, string $trigger): array
    {
        $connection = \Bitrix\Main\Application::getConnection();
        if (!$connection->lock(self::RECONCILE_LOCK, 0)) {
            throw new \RuntimeException('сверка уже идёт (блокировка ' . self::RECONCILE_LOCK . ')');
        }
        try {
            return (new \Dsefremov\Tasksync\Sync\Reconcile($this->node, $this->peerClient()))->run($dryRun, $trigger);
        } finally {
            $connection->unlock(self::RECONCILE_LOCK);
        }
    }

    /** Время ночной сверки «ЧЧ:ММ» (опция reconcile_at, пусто — выключена) */
    public static function reconcileAt(): string
    {
        return trim((string) Option::get(Module::ID, 'reconcile_at', '03:30'));
    }

    /** @return array<string, mixed> состояние пары (#31) — страница статуса и cli/status.php */
    public function pairStatus(): array
    {
        $status = (new \Dsefremov\Tasksync\Admin\PairStatus($this->node))->collect(array_values(array_filter([self::epochMarkerWarning()])));
        $status['reconcile_at'] = self::reconcileAt();
        $status['dependency_request_minutes'] = intdiv($this->node->dependencyRequestAfter, 60);

        return $status;
    }

    /**
     * @param array<string, mixed>|null $status
     *
     * @return list<array{code: string, level: string, text: string}> алерты (#32)
     */
    public function alerts(?array $status = null): array
    {
        return \Dsefremov\Tasksync\Admin\Alerts::evaluate($status ?? $this->pairStatus(), $this->node->signalLog->since($this->node->now() - \Dsefremov\Tasksync\Admin\Alerts::WINDOW_SECONDS));
    }
}
