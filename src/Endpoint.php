<?php

declare(strict_types=1);

namespace BoltRpc;

/**
 * Вход для JSON-RPC: `POST /rpc.php`.
 *
 * Отдельная точка входа, а не маршрут внутри `index.php`, по двум причинам.
 * Гейт фронт-контроллера уводит анонимный запрос на `/login` редиректом —
 * скрипту такой ответ ничего не говорит, ему нужен код ошибки. И сессия
 * здесь не нужна: доступ даёт токен, а не кука, поэтому HTML-обвязка
 * (макет, флеши, CSRF) только мешала бы. Поэтому в `public/` лежит файл,
 * который зовёт `Endpoint::run()`, а весь разбор запроса — здесь.
 *
 * Приложение должно быть уже загружено: точка входа поднимает его сама
 * (`Application::boot()`), а `run()` читает настройки бандла. Без загрузки
 * отвечаем JSON-ом с кодом 500, а не белой страницей.
 *
 * Токен приходит заголовком `Authorization: Bearer <токен>` (или
 * `X-Api-Token: <токен>` — для клиентов, которые не умеют `Authorization`).
 *
 * Ответ всегда JSON. HTTP-статус 200 у любого разобранного тела — ошибка
 * приложения живёт в теле (`error.data.error`). Два исключения:
 *
 * - 401 — когда доступа нет у каждого вызова и исполнить нечего;
 * - 204 без тела — когда отвечать нечем: батч состоял из одних уведомлений.
 */
final class Endpoint
{
    /** Предел тела: это точка входа наружу, гигабайт JSON в ней не нужен. */
    private const LIMIT = 1024 * 1024;

    /** Разобрать запрос, ответить JSON и выйти. */
    public static function run(): never
    {
        try {
            $config = Config::current();
        } catch (\Throwable $error) {
            self::respond(self::failure(-32603, $error->getMessage(), 'rpc_not_booted'), 500);
        }

        if ($config->session()) {
            @ini_set('session.save_path', $config->root() . '/var/sessions');
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if ($method !== 'POST') {
            header('Allow: POST');

            self::respond(self::failure(-32600, 'Нужен POST с телом JSON', 'rpc_invalid_request'), 405);
        }

        $raw = file_get_contents('php://input', false, null, 0, self::LIMIT + 1);

        if ($raw === false) {
            self::respond(self::failure(-32700, 'Не удалось прочитать тело запроса', 'rpc_invalid_request'), 400);
        }

        if (strlen($raw) > self::LIMIT) {
            self::respond(self::failure(-32600, 'Тело запроса больше 1 МБ', 'rpc_invalid_request'), 413);
        }

        // Сеть безопасности: что бы ни случилось внутри, наружу уходит JSON.
        // Иначе фатальная ошибка PHP отдала бы клиенту HTML и код 200.
        try {
            $answer = Server::handle((string) $raw, self::token());
        } catch (\Throwable $error) {
            $answer = Server::error(null, -32603, $error);
        }

        // Ответа нет — батч состоял из одних уведомлений: спецификация 6
        // запрещает пустой массив, поэтому 204 без тела.
        if ($answer === null) {
            http_response_code(204);
            header('Cache-Control: no-store');
            exit;
        }

        // 401 — единственный случай, когда статус говорит сам за себя: доступа
        // нет ни у одного вызова и исполнить нечего. В батче статус общий,
        // поэтому считаем: 401 только когда ОБО ВСЕХ ответах — unauthorized;
        // если хоть один вызов разобран и исполнен, это 200.
        $answers = array_is_list($answer) ? $answer : [$answer];
        $status = 200;

        foreach ($answers as $one) {
            if (($one['error']['data']['error'] ?? null) !== 'unauthorized') {
                $status = 200;
                break;
            }

            $status = 401;
        }

        if ($status === 401) {
            header('WWW-Authenticate: Bearer realm="' . self::quote($config->realm()) . '"');
        }

        self::respond($answer, $status);
    }

    /**
     * Токен из заголовков.
     *
     * `Authorization` до PHP доходит не всегда: Apache с CGI/FastCGI отдаёт
     * его как `REDIRECT_HTTP_AUTHORIZATION`, а часть клиентов шлёт
     * `X-Api-Token`.
     */
    private static function token(): string
    {
        $headers = [];

        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_API_TOKEN'] as $key) {
            if (isset($_SERVER[$key])) {
                $headers[] = (string) $_SERVER[$key];
            }
        }

        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                $lower = strtolower((string) $name);

                if ($lower === 'authorization' || $lower === 'x-api-token') {
                    $headers[] = (string) $value;
                }
            }
        }

        foreach ($headers as $header) {
            $header = trim($header);

            if (preg_match('/^Bearer\s+(.+)$/i', $header, $found) === 1) {
                return trim($found[1]);
            }

            if (!str_contains($header, ' ')) {
                return $header;
            }
        }

        return '';
    }

    /**
     * Конверт ошибки до разбора тела: кода и текста достаточно.
     *
     * @return array<string,mixed>
     */
    private static function failure(int $code, string $message, string $errorCode): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => [
                'code' => $code,
                'message' => $message,
                'data' => ['error' => $errorCode, 'status' => $code === -32603 ? 500 : 400],
            ],
        ];
    }

    /** Ответ в формате JSON-RPC и выход. */
    private static function respond(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** realm в заголовке: кавычки и обратные слэши сломали бы WWW-Authenticate. */
    private static function quote(string $realm): string
    {
        return str_replace(['"', '\\'], '', $realm);
    }
}
