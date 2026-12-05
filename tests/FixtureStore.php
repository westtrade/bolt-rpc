<?php

declare(strict_types=1);

namespace BoltRpc\Tests;

use BoltRpc\IdempotencyStore;

/**
 * Хранилище для проверки настройки `idempotency` именем класса.
 *
 * Лежит в автозагрузке пакета (tests/), поэтому проверяет именно ветку
 * «класс, доступный автозагрузке», а не «статический метод».
 */
final class FixtureStore implements IdempotencyStore
{
    /** @var array<string, array{method: string, result: array<string,mixed>}> */
    public static array $rows = [];

    public function find(string $userId, string $key): ?array
    {
        return self::$rows[$userId . "\0" . $key] ?? null;
    }

    public function remember(string $userId, string $key, string $method, array $result): void
    {
        self::$rows[$userId . "\0" . $key] ??= ['method' => $method, 'result' => $result];
    }
}
