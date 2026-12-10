<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Envelope;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Guid\Uuid;

/**
 * Конверт `tasksync.envelope/1` (#14, ARCH.md 3.10, 3.13.1). Событие — подсказка: в fields текущее
 * состояние сущности, а не цепочка правок. Удаление — op=delete с меткой удаления в `hlc`.
 *
 * Сверх списка ARCH добавлены `seq` (порядковый номер направления, 3.13.2) и `hlc` (метка операции,
 * нужна надгробию на получателе) — ADR-010, схема остаётся `tasksync.envelope/1` (релизов ещё не было).
 * Операции: upsert, delete (`ref.deleted_hlc` — метка удаления: повторное удаление после restore имеет
 * другой op_key), restore (восстановление после удаления, `ref.deleted_hlc` — какое надгробие снимается, ADR-011) и служебная gap (seq, которого получатель не дождётся, `ref.event_id`, ADR-012).
 */
final readonly class Envelope
{
    public const SCHEMA = 'tasksync.envelope/1';
    public const OP_UPSERT = 'upsert';
    public const OP_DELETE = 'delete';
    public const OP_RESTORE = 'restore';
    public const OP_GAP = 'gap';
    public const OPS = [self::OP_UPSERT, self::OP_DELETE, self::OP_RESTORE, self::OP_GAP];

    private const KNOWN = [
        'schema', 'event_id', 'op_key', 'origin_node', 'seq', 'entity_type', 'entity_schema_version', 'guid',
        'op', 'base_version', 'version', 'hlc', 'fields', 'depends_on', 'files', 'ref', 'actor',
    ];

    /**
     * @param array<string, array{v: mixed, hlc: Hlc}> $fields
     * @param list<string>                             $dependsOn GUID
     * @param list<array<string, mixed>>               $files     метаданные файлов (этап файлов)
     * @param array<string, string>                    $ref       delete, restore: deleted_hlc; gap: event_id, reason
     * @param string|null                              $actor     GUID пользователя — автора изменения (ADR-018); не входит в op_key
     */
    public function __construct(
        public string $eventId,
        public string $opKey,
        public string $originNode,
        public int $seq,
        public string $entityType,
        public int $entitySchemaVersion,
        public string $guid,
        public string $op,
        public int $baseVersion,
        public int $version,
        public Hlc $hlc,
        public array $fields,
        public array $dependsOn = [],
        public array $files = [],
        public array $ref = [],
        public ?string $actor = null,
    ) {}

    /**
     * op_key = sha256(entity_type|guid|op|base_version|payload_hash) (ARCH.md 3.5)
     *
     * ref входит в payload только непустым — для upsert ключ прежний.
     *
     * @param array<string, array{v: mixed, hlc: Hlc}> $fields
     * @param array<string, string>                    $ref
     */
    public static function opKey(string $entityType, string $guid, string $op, int $baseVersion, array $fields, array $ref = []): string
    {
        $payload = [];
        foreach ($fields as $name => $f) {
            $payload[$name] = ['v' => $f['v'], 'hlc' => (string) $f['hlc']];
        }
        ksort($payload);
        if ($ref !== []) {
            ksort($ref);
            $payload = ['fields' => $payload, 'ref' => $ref];
        }
        $payloadHash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));

        return hash('sha256', implode('|', [$entityType, $guid, $op, (string) $baseVersion, $payloadHash]));
    }

    /**
     * Копия с каноническими GUID (ADR-017): op_key и event_id прежние — это та же операция.
     *
     * @param list<string>                             $dependsOn
     * @param array<string, array{v: mixed, hlc: Hlc}> $fields
     */
    public function withGuids(string $guid, array $dependsOn, array $fields, ?string $actor): self
    {
        return new self(
            $this->eventId,
            $this->opKey,
            $this->originNode,
            $this->seq,
            $this->entityType,
            $this->entitySchemaVersion,
            $guid,
            $this->op,
            $this->baseVersion,
            $this->version,
            $this->hlc,
            $fields,
            $dependsOn,
            $this->files,
            $this->ref,
            $actor,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $fields = [];
        foreach ($this->fields as $name => $f) {
            $fields[$name] = ['v' => $f['v'], 'hlc' => (string) $f['hlc']];
        }

        return [
            'schema' => self::SCHEMA,
            'event_id' => $this->eventId,
            'op_key' => $this->opKey,
            'origin_node' => $this->originNode,
            'seq' => $this->seq,
            'entity_type' => $this->entityType,
            'entity_schema_version' => $this->entitySchemaVersion,
            'guid' => $this->guid,
            'op' => $this->op,
            'base_version' => $this->baseVersion,
            'version' => $this->version,
            'hlc' => (string) $this->hlc,
            'fields' => (object) $fields,
            'depends_on' => $this->dependsOn,
            'files' => $this->files,
        ] + ($this->ref === [] ? [] : ['ref' => $this->ref]) + ($this->actor === null ? [] : ['actor' => $this->actor]);
    }

    /**
     * Разбор и валидация. Неизвестные поля верхнего уровня не ошибка — их имена в $unknown для журнала.
     *
     * @param array<mixed>  $data
     * @param list<string> &$unknown
     *
     * @param-out list<string> $unknown
     */
    public static function fromArray(array $data, ?array &$unknown = null): self
    {
        $unknown = [];
        foreach (array_keys($data) as $key) {
            if (!\in_array($key, self::KNOWN, true)) {
                $unknown[] = (string) $key;
            }
        }
        if (($data['schema'] ?? null) !== self::SCHEMA) {
            throw new EnvelopeException('schema: ожидается ' . self::SCHEMA);
        }
        $eventId = self::str($data, 'event_id');
        if (!Uuid::isValid($eventId)) {
            throw new EnvelopeException('event_id: нужен UUID v4');
        }
        $guid = self::str($data, 'guid');
        if (!Uuid::isValid($guid)) {
            throw new EnvelopeException('guid: нужен UUID v4');
        }
        $opKey = self::str($data, 'op_key');
        if (preg_match('/^[0-9a-f]{64}$/', $opKey) !== 1) {
            throw new EnvelopeException('op_key: нужен sha256 hex');
        }
        $origin = self::str($data, 'origin_node');
        $type = self::str($data, 'entity_type');
        foreach (['origin_node' => $origin, 'entity_type' => $type] as $name => $value) {
            if (preg_match('/^[a-z0-9_]{1,32}$/', $value) !== 1) {
                throw new EnvelopeException($name . ': недопустимое значение');
            }
        }
        $op = self::str($data, 'op');
        if (!\in_array($op, self::OPS, true)) {
            throw new EnvelopeException('op: upsert, delete, restore или gap');
        }
        $hlc = self::hlc(self::str($data, 'hlc'), 'hlc');
        if (!\array_key_exists('fields', $data) || !\is_array($data['fields'])) {
            throw new EnvelopeException('fields: ожидается объект');
        }
        $fields = [];
        foreach ($data['fields'] as $name => $f) {
            if (!\is_string($name) || preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) !== 1) {
                throw new EnvelopeException('fields: недопустимое имя поля');
            }
            if (!\is_array($f) || !\array_key_exists('v', $f) || !isset($f['hlc']) || !\is_string($f['hlc'])) {
                throw new EnvelopeException('fields.' . $name . ': нужны v и hlc');
            }
            $fields[$name] = ['v' => $f['v'], 'hlc' => self::hlc($f['hlc'], 'fields.' . $name . '.hlc')];
        }
        if (($op === self::OP_UPSERT || $op === self::OP_RESTORE) && $fields === []) {
            throw new EnvelopeException('fields: пусто для ' . $op);
        }
        if ($op === self::OP_GAP && $fields !== []) {
            throw new EnvelopeException('fields: у gap полей нет');
        }
        $ref = [];
        $rawRef = $data['ref'] ?? [];
        if (!\is_array($rawRef)) {
            throw new EnvelopeException('ref: ожидается объект');
        }
        foreach ($rawRef as $k => $v) {
            if (!\is_string($k) || !\is_string($v)) {
                throw new EnvelopeException('ref: только строки');
            }
            $ref[$k] = $v;
        }
        if ($op === self::OP_RESTORE) {
            self::hlc($ref['deleted_hlc'] ?? '', 'ref.deleted_hlc');
        }
        if ($op === self::OP_GAP && !Uuid::isValid($ref['event_id'] ?? '')) {
            throw new EnvelopeException('ref.event_id: нужен UUID v4');
        }
        $dependsOn = [];
        foreach (self::list($data, 'depends_on') as $dep) {
            if (!\is_string($dep) || !Uuid::isValid($dep)) {
                throw new EnvelopeException('depends_on: только GUID');
            }
            $dependsOn[] = $dep;
        }
        $files = [];
        foreach (self::list($data, 'files') as $file) {
            if (!\is_array($file)) {
                throw new EnvelopeException('files: ожидается список объектов');
            }
            $clean = [];
            foreach ($file as $k => $v) {
                $clean[(string) $k] = $v;
            }
            $files[] = $clean;
        }
        $actor = $data['actor'] ?? null;
        if ($actor !== null && (!\is_string($actor) || !Uuid::isValid($actor))) {
            throw new EnvelopeException('actor: нужен GUID');
        }
        $envelope = new self(
            $eventId,
            $opKey,
            $origin,
            self::int($data, 'seq', 1),
            $type,
            self::int($data, 'entity_schema_version', 1),
            $guid,
            $op,
            self::int($data, 'base_version', 0),
            self::int($data, 'version', 1),
            $hlc,
            $fields,
            $dependsOn,
            $files,
            $ref,
            $actor,
        );
        if (!hash_equals(self::opKey($type, $guid, $op, $envelope->baseVersion, $fields, $ref), $opKey)) {
            throw new EnvelopeException('op_key: не совпадает с содержимым');
        }

        return $envelope;
    }

    /** @param array<mixed> $data */
    private static function str(array $data, string $key): string
    {
        if (!isset($data[$key]) || !\is_string($data[$key]) || $data[$key] === '') {
            throw new EnvelopeException($key . ': обязательная строка');
        }

        return $data[$key];
    }

    /** @param array<mixed> $data */
    private static function int(array $data, string $key, int $min): int
    {
        if (!isset($data[$key]) || !\is_int($data[$key]) || $data[$key] < $min) {
            throw new EnvelopeException(sprintf('%s: целое ≥ %d', $key, $min));
        }

        return $data[$key];
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<mixed>
     */
    private static function list(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (!\is_array($value) || !array_is_list($value)) {
            throw new EnvelopeException($key . ': ожидается список');
        }

        return $value;
    }

    private static function hlc(string $value, string $name): Hlc
    {
        try {
            return Hlc::parse($value);
        } catch (\InvalidArgumentException) {
            throw new EnvelopeException($name . ': неверная метка HLC');
        }
    }
}
