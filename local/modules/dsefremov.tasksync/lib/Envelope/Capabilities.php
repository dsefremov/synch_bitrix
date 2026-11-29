<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Envelope;

use Dsefremov\Tasksync\Entity\HandlerRegistry;
use Dsefremov\Tasksync\Module;

/** Ответ GET /capabilities (#14) и проверка совместимости с пиром */
final class Capabilities
{
    /** @return array{node: string, envelope: string, module: string, entities: array<string, array{current: int, supported: list<int>}>} */
    public static function describe(string $node, HandlerRegistry $handlers): array
    {
        return [
            'node' => $node,
            'envelope' => Envelope::SCHEMA,
            'module' => Module::ID,
            'entities' => $handlers->schemaVersions(),
        ];
    }

    /**
     * Типы, которыми можно обмениваться: есть у обоих и отправляемая версия принимается пиром.
     *
     * @param array<mixed> $peer ответ пира
     *
     * @return array<string, string> тип → причина несовместимости (пусто — всё совместимо)
     */
    public static function incompatibilities(HandlerRegistry $local, array $peer): array
    {
        $problems = [];
        if (($peer['envelope'] ?? null) !== Envelope::SCHEMA) {
            return ['*' => 'другая версия конверта'];
        }
        $peerEntities = \is_array($peer['entities'] ?? null) ? $peer['entities'] : [];
        foreach ($local->schemaVersions() as $type => $versions) {
            $theirs = $peerEntities[$type] ?? null;
            if (!\is_array($theirs)) {
                $problems[$type] = 'тип не поддерживается пиром';
                continue;
            }
            $supported = \is_array($theirs['supported'] ?? null) ? $theirs['supported'] : [];
            if (!\in_array($versions['current'], $supported, true)) {
                $problems[$type] = sprintf('пир не принимает схему v%d', $versions['current']);
            }
        }

        return $problems;
    }
}
