<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Envelope;

use Dsefremov\Tasksync\Entity\HandlerRegistry;
use Dsefremov\Tasksync\Module;

/** Ответ GET /capabilities (#14) и проверка совместимости с пиром */
final class Capabilities
{
    /** @return array{node: string, primary_node: string, envelope: string, module: string, entities: array<string, array{current: int, supported: list<int>}>} */
    public static function describe(string $node, HandlerRegistry $handlers, string $primaryNode): array
    {
        return [
            'node' => $node,
            'primary_node' => $primaryNode,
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
    public static function incompatibilities(HandlerRegistry $local, array $peer, ?string $primaryNode = null): array
    {
        $problems = [];
        if (($peer['envelope'] ?? null) !== Envelope::SCHEMA) {
            return ['*' => 'другая версия конверта'];
        }
        if ($primaryNode !== null && ($peer['primary_node'] ?? null) !== $primaryNode) {
            // ничья по HLC решается в пользу primary_node — стенды обязаны считать главным один и тот же (ADR-013)
            return ['*' => sprintf('primary_node не совпадает: у нас %s, у пира %s', $primaryNode, \is_string($peer['primary_node'] ?? null) ? $peer['primary_node'] : '-')];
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
