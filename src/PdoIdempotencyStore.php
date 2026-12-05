<?php

declare(strict_types=1);

namespace BoltRpc;

/**
 * Ключи идемпотентности в таблице базы.
 *
 * Одна таблица, три колонки по смыслу: чей ключ, какой метод, что ответили.
 * Схема создаётся сама (`CREATE TABLE IF NOT EXISTS`) — бандл не требует
 * миграций, потому что это единственная его таблица и она служебная.
 *
 * SQL намеренно переносимый: `VARCHAR(191)` вместо `TEXT` в первичном ключе
 * (ограничение индекса MySQL на utf8mb4), `TEXT` для ответа, никаких
 * `ON DUPLICATE KEY UPDATE` и `ON CONFLICT` — гонку двух одновременных
 * повторов разрешает сама база, а мы гасим ошибку дубликата. Поэтому код
 * одинаково работает на MySQL 8, MariaDB, SQLite и PostgreSQL.
 *
 * Ответ хранится JSON-ом: движку он нужен целиком, а разбирать его по
 * колонкам незачем.
 */
final class PdoIdempotencyStore implements IdempotencyStore
{
    private bool $ready = false;

    private readonly string $table;

    /**
     * @param \PDO $pdo   соединение проекта
     * @param string $table имя таблицы (только буквы, цифры и подчёркивания)
     */
    public function __construct(
        private readonly \PDO $pdo,
        string $table = 'rpc_idempotency',
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw RpcError::broken('rpc_config_invalid', 'Имя таблицы ключей идемпотентности: только буквы, цифры и подчёркивания — ' . $table);
        }

        $this->table = $table;
    }

    public function find(string $userId, string $key): ?array
    {
        $this->ensureTable();

        $statement = $this->pdo->prepare(sprintf(
            'SELECT method, response FROM %s WHERE user_id = :user AND idem_key = :key',
            $this->table,
        ));
        $statement->execute(['user' => $userId, 'key' => $key]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        $result = json_decode((string) $row['response'], true);

        return [
            'method' => (string) $row['method'],
            'result' => is_array($result) ? $result : [],
        ];
    }

    public function remember(string $userId, string $key, string $method, array $result): void
    {
        $this->ensureTable();

        $statement = $this->pdo->prepare(sprintf(
            'INSERT INTO %s (user_id, idem_key, method, response) VALUES (:user, :key, :method, :response)',
            $this->table,
        ));

        try {
            $statement->execute([
                'user' => $userId,
                'key' => $key,
                'method' => $method,
                'response' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        } catch (\PDOException $error) {
            // Два одновременных повтора: второй упирается в первичный ключ.
            // Это не ошибка — первый ответ уже сохранён, и он главнее.
            if (!$this->isDuplicate($error)) {
                throw $error;
            }
        }
    }

    private function ensureTable(): void
    {
        if ($this->ready) {
            return;
        }

        $this->pdo->exec(sprintf(
            'CREATE TABLE IF NOT EXISTS %s (
                user_id VARCHAR(191) NOT NULL,
                idem_key VARCHAR(191) NOT NULL,
                method VARCHAR(191) NOT NULL,
                response TEXT NOT NULL,
                PRIMARY KEY (user_id, idem_key)
            )',
            $this->table,
        ));

        $this->ready = true;
    }

    /** Нарушение уникальности: SQLSTATE 23000, MySQL 1062, SQLite 19. */
    private function isDuplicate(\PDOException $error): bool
    {
        if ((string) $error->getCode() === '23000') {
            return true;
        }

        return in_array((int) ($error->errorInfo[1] ?? 0), [1062, 19], true);
    }
}
