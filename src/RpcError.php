<?php

declare(strict_types=1);

namespace BoltRpc;

/**
 * Ошибка приложения внутри RPC-вызова.
 *
 * Несёт код (`errorCode`) — по нему ветвится клиент, текст для человека и
 * HTTP-подобный статус. Код и текст намеренно разные: «no_product» читает
 * скрипт, «Товар не найден» — человек в песочнице.
 *
 * Статус нужен не для HTTP-ответа (у JSON-RPC он почти всегда 200), а для
 * клиента: 401 — переспросить токен, 409 — не повторять запись, 404 — не
 * искать объект. Исключение одно: 401 превращается в настоящий HTTP 401,
 * потому что тогда не выполнился даже разбор запроса.
 *
 * Проект может не пользоваться этим классом: `config['rpc']['auth']` и
 * обработчики вправе бросать свои исключения — их коды и тексты подставит
 * маппер ошибок проекта (см. `errors` в README).
 */
final class RpcError extends \RuntimeException
{
    /**
     * @param array<string,mixed> $details `field` — поле формы, которое стоит переспросить
     */
    public function __construct(
        public readonly string $errorCode,
        ?string $message = null,
        public readonly array $details = [],
        public readonly int $status = 400,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message ?? $errorCode, 0, $previous);
    }

    /** Нет доступа: токена нет, он отозван или не подошёл. */
    public static function unauthorized(string $message = 'Нужен заголовок Authorization: Bearer <токен>'): self
    {
        return new self('unauthorized', $message, [], 401);
    }

    /** Параметры не прошли проверку по схеме. */
    public static function invalid(string $message, string $field = ''): self
    {
        return new self('rpc_params_invalid', $message, $field === '' ? [] : ['field' => $field], 422);
    }

    /** Объекта нет: клиенту нечего повторять. */
    public static function notFound(string $message): self
    {
        return new self('not_found', $message, [], 404);
    }

    /** Запись уже сделана с другим методом или ключ занят. */
    public static function conflict(string $message, string $field = ''): self
    {
        return new self('rpc_idempotency_conflict', $message, $field === '' ? [] : ['field' => $field], 409);
    }

    /** Контракт сломан: спека или обработчик описаны неверно. Это ошибка разработчика. */
    public static function broken(string $errorCode, string $message): self
    {
        return new self($errorCode, $message, [], 500);
    }
}
