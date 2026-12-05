<?php

declare(strict_types=1);

namespace BoltRpc;

/**
 * Ключи идемпотентности в памяти процесса.
 *
 * Годится для тестов и для одного запроса с батчем: ответ живёт, пока жив
 * процесс. В веб-запросе это значит, что повтор из другого запроса защиту
 * не увидит — для настоящей работы нужно хранилище на диске
 * (`PdoIdempotencyStore`).
 *
 * Устроено просто намеренно: это эталон интерфейса, а не рабочая лошадка.
 */
final class MemoryIdempotencyStore implements IdempotencyStore
{
    /** @var array<string, array{method: string, result: array<string,mixed>}> */
    private array $rows = [];

    public function find(string $userId, string $key): ?array
    {
        return $this->rows[$this->index($userId, $key)] ?? null;
    }

    public function remember(string $userId, string $key, string $method, array $result): void
    {
        $index = $this->index($userId, $key);

        // Первый ответ главнее: повтор не должен переписывать то, что клиент
        // уже получил.
        $this->rows[$index] ??= ['method' => $method, 'result' => $result];
    }

    /** Ключ разделён NUL: он не встречается ни в id, ни в ключе клиента. */
    private function index(string $userId, string $key): string
    {
        return $userId . "\0" . $key;
    }
}
