<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

final class Json
{
    /** @return array<mixed> */
    public static function decode(string $json): array
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($data)) {
            throw new \UnexpectedValueException('ожидался JSON-объект');
        }

        return $data;
    }

    /** @return array<mixed> через JSON туда и обратно (как по проводу) */
    public static function wire(mixed $value): array
    {
        return self::decode(json_encode($value, JSON_THROW_ON_ERROR));
    }

    /** Значение по пути ключей */
    public static function at(mixed $data, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                throw new \UnexpectedValueException('нет ключа ' . $key);
            }
            $data = $data[$key];
        }

        return $data;
    }

    /** @return array<mixed> */
    public static function arrayAt(mixed $data, int|string ...$path): array
    {
        $v = self::at($data, ...$path);
        if (!\is_array($v)) {
            throw new \UnexpectedValueException('ожидался массив');
        }

        return $v;
    }
}
