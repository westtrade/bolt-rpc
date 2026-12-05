<?php

declare(strict_types=1);

namespace BoltRpc;

/**
 * Где помнить ответы на повторные записи.
 *
 * Методы, помеченные в спецификации `write: true`, принимают
 * `idempotency_key`. Повтор с тем же ключом возвращает сохранённый ответ и
 * не создаёт вторую строку — это защита от двойного клика, обрыва связи и
 * повторной отправки из очереди.
 *
 * Движку нужны две операции, и обе — по паре «пользователь + ключ»: ключ
 * принадлежит тому, кто его прислал, иначе чужой клиент мог бы прочитать
 * чужой ответ, угадав ключ.
 *
 * Реализаций в пакете две: в памяти (`MemoryIdempotencyStore`, годится для
 * тестов и одного запроса) и в PDO (`PdoIdempotencyStore`). Своя — это
 * класс, реализующий этот интерфейс.
 */
interface IdempotencyStore
{
    /**
     * Сохранённый ответ на ключ.
     *
     * Метод возвращается вместе с ответом: тот же ключ с другим методом —
     * ошибка, иначе `row.delete` вернул бы ответ `day.addRow`.
     *
     * @return array{method: string, result: array<string,mixed>}|null
     */
    public function find(string $userId, string $key): ?array;

    /**
     * Запомнить ответ.
     *
     * Повторная запись с тем же ключом ничего не меняет: первый ответ
     * главнее, потому что именно его получил клиент.
     *
     * @param array<string,mixed> $result
     */
    public function remember(string $userId, string $key, string $method, array $result): void;
}
