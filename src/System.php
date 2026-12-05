<?php

declare(strict_types=1);

namespace BoltRpc;

/**
 * Методы `system.*`: проверка связи и список методов.
 *
 * Встроены в движок: клиенту всегда есть чем проверить токен и узнать, с
 * какой версией контракта он говорит, даже если проект не описал эти методы
 * в спеке. Своё определение в спеке главнее — тогда работает оно.
 */
final class System
{
    /**
     * Проверка связи.
     *
     * `user.name` берётся из `config['rpc']['user']`, если проект его задал:
     * движок не знает, где лежит имя пользователя.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function ping(array $params, string $userId): array
    {
        unset($params);

        $config = Config::current();
        $callback = $config->user();
        $user = $callback === null ? [] : $callback($userId);
        $user = is_array($user) ? $user : [];

        return [
            'ok' => true,
            'version' => Server::VERSION,
            'user' => [
                'id' => $userId,
                'name' => (string) ($user['name'] ?? ''),
            ],
            'time' => date('c'),
        ];
    }

    /**
     * Спецификация целиком: методы, описания и схемы параметров.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function methods(array $params, string $userId): array
    {
        unset($params, $userId);

        $spec = Server::spec();
        $config = Config::current();

        return [
            'version' => (string) ($spec['version'] ?? Server::VERSION),
            'title' => (string) ($spec['title'] ?? $config->title()),
            'description' => (string) ($spec['description'] ?? ''),
            'endpoint' => (string) ($spec['endpoint'] ?? $config->endpoint()),
            'methods' => $spec['methods'] ?? [],
        ];
    }

    /**
     * Документ OpenRPC — то, что берут генераторы клиентов.
     *
     * Тот же документ отдаётся маршрутом `openrpc` (по умолчанию `/rpc.json`):
     * генератору удобнее URL, а клиенту на JSON-RPC — метод.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function openrpc(array $params, string $userId): array
    {
        unset($params, $userId);

        return OpenRpc::document();
    }
}
