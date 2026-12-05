<?php

declare(strict_types=1);

namespace BoltRpc;

use Bolt\Core\Diagnostics;
use Symfony\Component\Yaml\Yaml;

/**
 * JSON-RPC 2.0: движок, который читает спецификацию.
 *
 * Зачем отдельный вход: страницы отдают HTML-формы, и скрипту приходится
 * разбирать разметку, таскать `_csrf` и угадывать, к какому приёму относится
 * строка. Здесь то же самое, но контрактом: метод, параметры, ответ, код
 * ошибки. Веб-страницы при этом остаются как есть — это второй вход, а не
 * замена первому.
 *
 * Методы не перечислены в этом классе: они лежат в спецификации (по
 * умолчанию `public/rpc.yaml`) — там же их описания и JSON Schema
 * параметров. Отсюда три вещи:
 *
 * - диспетчер находит обработчик по `handler` из спеки (`Day.php#addRow`);
 * - параметры проверяются по `params` из спеки — до вызова обработчика;
 * - песочница строится по той же спеке, поэтому форма в браузере и проверка
 *   на сервере не расходятся.
 *
 * Новый метод — запись в спеке и статический метод в каталоге обработчиков.
 * Правок здесь не нужно.
 *
 * Правила, от которых не отступаем:
 *
 * - Ошибка приложения приходит кодом (`data.error`), а не редиректом с
 *   флешем. HTTP-статус: 200 у любого разобранного тела — ошибка часть
 *   ответа; 401 — только когда все ответы запроса отказаны доступом; 204 —
 *   когда отвечать нечем: запрос состоял из одних уведомлений.
 * - Доступ проверяется на каждом вызове, а не на весь запрос сразу: отказ —
 *   ответу своего вызова (`-32000`/`unauthorized`), поэтому батч всегда
 *   получает список ответов, а не один ранний 401. У метода со спековым
 *   флагом `"public": true` доступа нет: обработчик получает `#guest#`,
 *   `auth` проекта не зовётся.
 * - Уведомление — вызов без поля `id`: исполняется, но ответа не получает
 *   (спецификация 4.1). Батч из одних уведомлений не отвечает ничего.
 * - Запись идёт с `idempotency_key` (у методов с `write: true`). Повтор с
 *   тем же ключом возвращает сохранённый ответ и не создаёт вторую строку.
 *   Без ключа повтор создаёт новую строку — как и форма.
 * - Контракт проверяется до вызова: обработчик получает уже проверенные
 *   значения и не обязан повторять `required` и типы.
 */
final class Server
{
    /** Версия контракта: клиент может сверить, что говорит с тем же сервером. */
    public const VERSION = '1';

    /**
     * Идентификатор публичного вызова. У метода со спековым флагом
     * `"public": true` доступа нет: обработчик получает этот id и не дёргает
     * хранилище токенов. В `auth` проекта тот же id — значит «любой с токеном
     * — гость», если ты решил, что так и надо.
     */
    public const GUEST = '#guest#';

    /** Разобранная спека: файл читается один раз за запрос. */
    private static ?array $spec = null;

    /** Хранилище ключей идемпотентности: живёт столько же, сколько запрос. */
    private static ?IdempotencyStore $store = null;

    /**
     * Кто есть вызывающий по токену — за один запрос.
     *
     * Ключ — токен, значение — `['user' => …]` либо `['error' => \Throwable]`.
     * Проверка доступа — функция проекта, и звать её на каждый вызов батча
     * значит hundred раз стучать в его хранилище; за запрос токен один, поэтому
     * результат запоминается. Сбрасывается вместе со спекой (`reset()`).
     *
     * @var array<string, array{user?: string, error?: \Throwable}>
     */
    private static array $identity = [];

    /** Сбросить кэш спецификации (нужно тестам и `bolt check`). */
    public static function reset(): void
    {
        self::$spec = null;
        self::$store = null;
        self::$identity = [];
    }

    /**
     * Хранилище ключей идемпотентности на время запроса.
     *
     * Создаётся один раз: `Config::store()` возвращает новый объект при каждом
     * вызове, а повтор с тем же ключом должен видеть запись, сделанную первым
     * вызовом.
     */
    private static function store(Config $config): IdempotencyStore
    {
        return self::$store ??= $config->store();
    }

    /**
     * Спецификация целиком.
     *
     * Встроенные `system.*` подмешиваются, если проект их не описал: клиенту
     * всегда есть чем проверить связь и узнать версию контракта.
     *
     * @return array<string,mixed>
     */
    public static function spec(): array
    {
        if (self::$spec !== null) {
            return self::$spec;
        }

        $path = Config::current()->specPath();

        if (!is_file($path)) {
            throw RpcError::broken('rpc_spec_missing', 'Нет файла спецификации: ' . $path . ' (config["rpc"]["spec"])');
        }

        $spec = self::parse($path);

        if (!is_array($spec) || !is_array($spec['methods'] ?? null)) {
            throw RpcError::broken('rpc_spec_invalid', 'Спецификация должна содержать ключ methods: ' . $path);
        }

        // Свои определения главнее встроенных: `+` оставляет левый операнд.
        $spec['methods'] = $spec['methods'] + self::builtin();

        self::warnPublicWrite($spec['methods']);

        self::$spec = $spec;

        return $spec;
    }

    /**
     * Публичный `write` — редкая и опасная пара: открытый изменяющий метод.
     * Запрещать нельзя (регистрация без входа — законный кейс), но сказать
     * вслух стоит: в `bolt check` и в лог, чтобы пара не была случайной.
     *
     * @param array<string,mixed> $methods
     */
    private static function warnPublicWrite(array $methods): void
    {
        foreach ($methods as $name => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            if (($entry['public'] ?? false) === true && ($entry['write'] ?? false) === true) {
                Diagnostics::warn('rpc', sprintf(
                    'метод "%s" помечен public и write: открытый изменяющий метод — проверь, что так задумано',
                    (string) $name,
                ));
            }
        }
    }

    /**
     * Обработать тело запроса.
     *
     * Разбор тела идёт раньше проверки доступа: доступ — функция проекта и
     * относится к вызову, а не к запросу в целом. Поэтому отказ доступа —
     * ответу своего вызова (`-32000`/`unauthorized`), а не один ранний 401 на
     * весь батч: клиент, ждущий список, получает список.
     *
     * Уведомление (вызов без поля `id`) исполняется, но ответа не получает —
     * спецификация 4.1. Если отвечать нечему (запрос состоял из одних
     * уведомлений), возвращается `null`: пустого массива сервер не отдаёт
     * (спецификация 6), а `Endpoint` в этом случае отвечает 204 без тела.
     *
     * @return array<string,mixed>|list<array<string,mixed>>|null
     *         ответ: один, батч или null — когда отвечать нечем
     */
    public static function handle(string $raw, ?string $token): ?array
    {
        Config::current();

        //_assoc: объекты разбираются в ассоциативные массивы, поэтому
        // `{jsonrpc:…}` и `[]` различимы (первый — массив с ключами, второй —
        // пустой список).
        $payload = json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return self::error(null, -32700, new RpcError('rpc_invalid_request', 'Тело запроса — не JSON'));
        }

        if (!is_array($payload)) {
            return self::error(null, -32600, new RpcError('rpc_invalid_request', 'Запрос должен быть объектом или массивом объектов'));
        }

        // Пустой объект `{}` — не батч и не вызов: по спецификации это
        // одиночный невалидный запрос (нет поля `method`). Пустой массив `[]` —
        // пустой батч, тоже ошибка. В _assoc-разборе оба дают `[]`, поэтому
        // различаем их по первому значащему символу.
        if ($payload === []) {
            return ltrim($raw, " \t\n\r\0\x0B") === '[]'
                ? self::error(null, -32600, new RpcError('rpc_invalid_request', 'Пустой батч'))
                : self::error(null, -32600, new RpcError('rpc_invalid_request', 'Запрос без поля method'));
        }

        if (array_is_list($payload)) {
            $answers = [];

            foreach ($payload as $one) {
                if (!is_array($one)) {
                    $answers[] = self::error(null, -32600, new RpcError('rpc_invalid_request', 'Элемент батча — не объект'));

                    continue;
                }

                $answer = self::dispatch($one, $token);

                if ($answer !== null) {
                    $answers[] = $answer;
                }
            }

            // Ответов нет — пустого массива сервер не отдаёт (спецификация 6):
            // возвращаем null, Endpoint ответит 204 без тела.
            return $answers === [] ? null : $answers;
        }

        return self::dispatch($payload, $token);
    }

    /**
     * Конверт ошибки.
     *
     * Код приложения уходит в `data.error` — по нему ветвится клиент; текст в
     * `message` — для человека. Поле формы, если оно есть, лежит рядом: так
     * клиент знает, что именно переспросить.
     *
     * @return array<string,mixed>
     */
    public static function error(mixed $id, int $code, \Throwable $error): array
    {
        $described = self::describe($error);
        $data = ['error' => $described['error'], 'status' => $described['status']];

        if ($described['field'] !== '') {
            $data['field'] = $described['field'];
        }

        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $described['message'], 'data' => $data],
        ];
    }

    /**
     * Один вызов.
     *
     * Доступ проверяется здесь, а не в `handle()`: отказ — ответу своего
     * вызова. Уведомление (нет поля `id`) исполняется, но ответа не получает —
     * возвращаем `null`.
     *
     * @param array<mixed> $request
     * @return array<string,mixed>|null ответ или null — для уведомления
     */
    private static function dispatch(array $request, ?string $token): ?array
    {
        $id = $request['id'] ?? null;

        $invalid = self::shapeError($request);

        if ($invalid !== null) {
            return self::error($id, -32600, $invalid);
        }

        $config = Config::current();
        $method = (string) $request['method'];

        // Уведомление: поля `id` нет — исполняем, но не отвечаем.
        $notification = !array_key_exists('id', $request);

        $spec = self::spec();
        $entry = $spec['methods'][$method] ?? null;

        // Клиент, сгенерированный по документу в режиме `flat`, зовёт `app_info`
        // вместо `app.info`: точка в имени метода недопустима почти во всех
        // языках. Оба имени ведут к одному обработчику, поэтому документ можно
        // брать как есть; точное совпадение всегда главнее.
        if ($method !== '' && !is_array($entry)) {
            $method = self::aliased($method, $spec['methods']);
            $entry = $spec['methods'][$method] ?? null;
        }

        if ($method === '' || !is_array($entry)) {
            $error = new RpcError('rpc_method_not_found', 'Метод «' . $method . '» не поддерживается');

            return $notification ? self::logNotification($method, $error) : self::error($id, -32601, $error);
        }

        // Публичный метод (`"public": true` в спеке): доступ не проверяется —
        // обработчик получает `self::GUEST` и не дёргает хранилище токенов.
        $public = ($entry['public'] ?? false) === true;

        if ($public) {
            $userId = self::GUEST;
        } else {
            try {
                $userId = self::user($config, $token);
            } catch (\Throwable $error) {
                return $notification ? self::logNotification($method, $error) : self::error($id, -32000, $error);
            }
        }

        $params = $request['params'] ?? [];

        // Пустой массив — это «параметров нет», а не список значений: так
        // присылают `params: []` почти все клиенты.
        if (!is_array($params) || ($params !== [] && array_is_list($params))) {
            $error = RpcError::invalid('params должен быть объектом');

            return $notification ? self::logNotification($method, $error) : self::error($id, -32602, $error);
        }

        $schema = is_array($entry['params'] ?? null) ? $entry['params'] : ['type' => 'object'];
        $invalid = Schema::check($schema, $params);

        if ($invalid !== null) {
            $error = RpcError::invalid($invalid['message'], self::fieldName($invalid['path']));

            return $notification ? self::logNotification($method, $error) : self::error($id, -32602, $error);
        }

        $key = ($entry['write'] ?? false) === true ? self::idempotencyKey($params) : null;

        try {
            if ($key !== null) {
                $stored = self::stored($config, $userId, $key, $method);

                if ($stored !== null) {
                    // Повтор: отдаём ровно тот ответ, что был, и помечаем его,
                    // чтобы клиент видел — запись не создавалась заново.
                    $stored['idempotent'] = true;

                    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $stored];
                }
            }

            $result = self::call($config, $method, $entry, $params, $userId);

            // Схема ответа — обещание клиенту. Если обработчик его нарушает,
            // молчать нельзя: сгенерированный клиент сломается на первом же
            // расхождении, и искать причину будут в клиенте, а не здесь.
            self::checkResult($method, $entry, $result);

            // Публичный вызов: гость — внутренняя конвенция, её id наружу не
            // отдаём. Убираем только значение-константу: если обработчик
            // вернул своё поле `user` с другим смыслом, оно остаётся.
            if ($public && ($result['user'] ?? null) === self::GUEST) {
                unset($result['user']);
            }

            if ($key !== null) {
                self::store($config)->remember($userId, $key, $method, $result);
            }

            return $notification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (RpcError $error) {
            return $notification ? self::logNotification($method, $error) : self::error($id, -32000, $error);
        } catch (\Throwable $error) {
            return $notification ? self::logNotification($method, $error) : self::error($id, -32603, $error);
        }
    }

    /**
     * Проверить форму вызова: `jsonrpc` строго «2.0», `method` — строка,
     * `id` — строка, число или null. Всё, что не проходит, — `-32600`.
     *
     * Уведомление отличается от вызова наличием поля `id`, а не его значением:
     * `"id": null` — вызов с ответом null, поля нет вовсе — уведомление.
     *
     * @param array<mixed> $request
     */
    private static function shapeError(array $request): ?RpcError
    {
        if (($request['jsonrpc'] ?? null) !== '2.0') {
            return new RpcError('rpc_invalid_request', 'Поле jsonrpc должно быть строкой "2.0"');
        }

        if (!isset($request['method']) || !is_string($request['method']) || $request['method'] === '') {
            return new RpcError('rpc_invalid_request', 'Поле method должно быть непустой строкой');
        }

        if (array_key_exists('id', $request) && !is_string($request['id']) && !is_int($request['id']) && !is_float($request['id']) && $request['id'] !== null) {
            return new RpcError('rpc_invalid_request', 'Поле id должно быть строкой, числом или null');
        }

        return null;
    }

    /**
     * Пользователь по токену.
     *
     * Проверка доступа — функция проекта: движок не знает, где у него
     * токены и что считается пользователем. Функция возвращает id или
     * бросает `RpcError::unauthorized()`.
     *
     * Результат запоминается по токену на время запроса: доступ теперь
     * проверяется на каждом вызове, а батч зовёт эту функцию столько раз,
     * сколько в нём вызовов — стучать в хранилище проекта hundred раз за
     * запрос не нужно.
     *
     * @throws RpcError когда доступа нет
     */
    private static function user(Config $config, ?string $token): string
    {
        $token = trim((string) $token);
        $key = $token === '' ? "\0нет" : $token;

        if (!array_key_exists($key, self::$identity)) {
            $auth = $config->auth();

            if ($auth === null) {
                Diagnostics::warn(
                    'rpc',
                    'auth не настроен: config["rpc"]["auth"] пуст, запросы принимаются без проверки токена — так можно только в разработке',
                );

                self::$identity[$key] = ['user' => 'anonymous'];
            } else {
                try {
                    $userId = $auth($token);
                } catch (RpcError $error) {
                    self::$identity[$key] = ['error' => $error];

                    throw $error;
                } catch (\Throwable $error) {
                    $error = RpcError::unauthorized($error->getMessage());
                    self::$identity[$key] = ['error' => $error];

                    throw $error;
                }

                if (!is_string($userId) || trim($userId) === '') {
                    $error = RpcError::unauthorized();
                    self::$identity[$key] = ['error' => $error];

                    throw $error;
                }

                self::$identity[$key] = ['user' => $userId];
            }
        }

        $identity = self::$identity[$key];

        if (isset($identity['error'])) {
            throw $identity['error'];
        }

        return $identity['user'];
    }

    /**
     * Ошибка уведомления — только в лог, без ответа.
     *
     * Уведомление по спецификации не отвечает, и клиент об ошибке не узнает —
     * молчать о поломке нельзя: пишем в лог. Одинаковые сообщения `Diagnostics`
     * дедуплицирует, поэтому поток из одинаковых уведомлений лог не зальёт.
     */
    private static function logNotification(string $method, \Throwable $error): ?array
    {
        $described = self::describe($error);

        Diagnostics::error(
            'rpc',
            sprintf(
                'уведомление "%s" завершилось ошибкой: %s — %s (код %d)',
                $method,
                $described['error'],
                $described['message'],
                $described['status'],
            ),
        );

        return null;
    }

    /**
     * Вызвать обработчик из спеки.
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private static function call(Config $config, string $method, array $entry, array $params, string $userId): array
    {
        $handler = self::resolve($config, $method, $entry);
        $result = $handler($params, $userId);

        if (!is_array($result)) {
            throw RpcError::broken('rpc_handler_invalid', 'Метод «' . $method . '» вернул не массив');
        }

        return $result;
    }

    /**
     * Найти обработчик по записи из спеки.
     *
     * Две формы записи:
     *
     * - `Day.php#addRow` — файл в каталоге обработчиков; класс собирается из
     *   `handler_namespace` и пути файла (`Day.php` → `App\Rpc\Day`);
     * - `\App\Rpc\Day::addRow` — класс как есть, без догадок. Так ссылаются на
     *   обработчики из другого пакета.
     *
     * Проверяется всё сразу — файл, класс, метод, публичная статика, — чтобы
     * опечатка в спеке падала внятной ошибкой, а не фатальной.
     *
     * @param array<string,mixed> $entry
     */
    private static function resolve(Config $config, string $method, array $entry): callable
    {
        $reference = trim((string) ($entry['handler'] ?? ''));

        if ($reference === '') {
            throw RpcError::broken('rpc_handler_invalid', 'У метода «' . $method . '» не указан handler');
        }

        if (str_contains($reference, '::')) {
            [$class, $function] = explode('::', $reference, 2);
            $class = ltrim(trim($class), '\\');

            // Класс может лежать в каталоге обработчиков, а не в
            // composer-автозагрузке: тогда подключаем файл по короткому имени.
            if (!class_exists($class)) {
                $path = $config->handlerDir() . '/' . basename(str_replace('\\', '/', $class)) . '.php';

                if (is_file($path)) {
                    require_once $path;
                }
            }

            return self::callableOf($class, $function);
        }

        $parts = explode('#', $reference, 2);

        if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
            throw RpcError::broken('rpc_handler_invalid', 'У метода «' . $method . '» handler записан не как «файл#метод» и не как «Класс::метод»');
        }

        [$file, $function] = $parts;
        $file = trim($file);
        $path = $config->handlerDir() . '/' . $file;

        if (!is_file($path)) {
            throw RpcError::broken('rpc_handler_invalid', 'Нет файла обработчика: ' . $file . ' (искали ' . $path . ')');
        }

        $class = $config->handlerNamespace() . str_replace('/', '\\', (string) preg_replace('/\.php$/', '', $file));

        // Файл может лежать вне composer-автозагрузки: тогда подключаем его
        // сами — иначе класс «не найден», хотя файл на месте.
        if (!class_exists($class)) {
            require_once $path;
        }

        if (!class_exists($class)) {
            throw RpcError::broken('rpc_handler_invalid', 'Нет класса обработчика: ' . $class . ' (файл ' . $file . '). Если классы в другом namespace, задайте config["rpc"]["handler_namespace"]');
        }

        return self::callableOf($class, $function);
    }

    /** Проверить, что это публичный статический метод, и вернуть callable. */
    private static function callableOf(string $class, string $function): callable
    {
        $function = trim($function);

        if (!class_exists($class)) {
            throw RpcError::broken('rpc_handler_invalid', 'Нет класса обработчика: ' . $class);
        }

        if (!method_exists($class, $function)) {
            throw RpcError::broken('rpc_handler_invalid', 'Нет метода обработчика: ' . $class . '::' . $function . '()');
        }

        $reflection = new \ReflectionMethod($class, $function);

        if (!$reflection->isPublic() || !$reflection->isStatic()) {
            throw RpcError::broken('rpc_handler_invalid', 'Обработчик должен быть публичным статическим: ' . $class . '::' . $function . '()');
        }

        return [$class, $function];
    }

    /** Имя поля из пути ошибки: `params.grams` → `grams`. */
    /**
     * Настоящее имя метода по «плоскому» алиасу.
     *
     * `app_info` → `app.info`, если такого метода нет под точным именем.
     * Поиск идёт по спецификации: алиас — это то же имя, из которого убрали
     * всё, кроме латиницы, цифр и подчёркиваний (`OpenRpc::clientName`).
     *
     * @param array<string,mixed> $methods
     */
    private static function aliased(string $method, array $methods): string
    {
        if (!str_contains($method, '_')) {
            return $method;
        }

        foreach (array_keys($methods) as $name) {
            $name = (string) $name;

            if ($name !== $method && OpenRpc::clientName($name) === $method) {
                return $name;
            }
        }

        return $method;
    }

    private static function fieldName(string $path): string
    {
        return (string) preg_replace('/^params\./', '', $path);
    }

    /**
     * Ключ идемпотентности из параметров.
     *
     * `null`, если ключа нет: тогда повтор работает как обычный вызов.
     *
     * @param array<string,mixed> $params
     */
    private static function idempotencyKey(array $params): ?string
    {
        $key = trim((string) ($params['idempotency_key'] ?? ''));

        return $key === '' ? null : $key;
    }

    /**
     * Сохранённый ответ на этот ключ.
     *
     * Ключ принадлежит методу: тот же ключ с другим методом — ошибка, иначе
     * `row.delete` вернул бы ответ `day.addRow`.
     *
     * @return array<string,mixed>|null
     */
    private static function stored(Config $config, string $userId, string $key, string $method): ?array
    {
        $row = self::store($config)->find($userId, $key);

        if ($row === null) {
            return null;
        }

        if ($row['method'] !== $method) {
            throw RpcError::conflict('Ключ идемпотентности уже использован методом ' . $row['method'], 'idempotency_key');
        }

        return $row['result'];
    }

    /**
     * Код и текст ошибки для конверта.
     *
     * Сначала маппер проекта (`errors` в конфиге) — он знает свои исключения;
     * затем `RpcError`; всё остальное — внутренняя ошибка без подробностей
     * стека наружу.
     *
     * @return array{error: string, message: string, status: int, field: string}
     */
    private static function describe(\Throwable $error): array
    {
        if ($error instanceof RpcError) {
            return [
                'error' => $error->errorCode,
                'message' => $error->getMessage(),
                'status' => $error->status,
                'field' => trim((string) ($error->details['field'] ?? '')),
            ];
        }

        try {
            $mapper = Config::current()->value('errors');
        } catch (\Throwable) {
            $mapper = null;
        }

        if (is_callable($mapper)) {
            try {
                $mapped = $mapper($error);
            } catch (\Throwable) {
                $mapped = null;
            }

            if (is_array($mapped)) {
                return [
                    'error' => (string) ($mapped['error'] ?? 'unknown_error'),
                    'message' => (string) ($mapped['message'] ?? $error->getMessage()),
                    'status' => (int) ($mapped['status'] ?? 500),
                    'field' => (string) ($mapped['field'] ?? ''),
                ];
            }
        }

        return ['error' => 'unknown_error', 'message' => $error->getMessage(), 'status' => 500, 'field' => ''];
    }

    /**
     * Встроенные методы.
     *
     * Оба читающие и не зависят от данных — по ним клиент проверяет токен и
     * узнаёт, с какой версией контракта говорит.
     *
     * @return array<string, array<string,mixed>>
     */
    /**
     * Сверить ответ со схемой `result`, если она описана.
     *
     * Не ошибка, а предупреждение в лог: ответ уже сформирован, и ронять
     * живой метод из-за расхождения в документации хуже, чем сказать о нём.
     * В debug-режиме строка видна сразу, в проде молчит.
     *
     * @param array<string,mixed> $entry
     * @param array<mixed>        $result
     */
    private static function checkResult(string $method, array $entry, array $result): void
    {
        $schema = $entry['result'] ?? null;

        if (!is_array($schema) || $schema === []) {
            return;
        }

        $invalid = Schema::check($schema, $result, 'result');

        if ($invalid !== null) {
            Diagnostics::warn('rpc', sprintf(
                'метод "%s" вернул не то, что описано в result: %s',
                $method,
                $invalid['message'],
            ));
        }
    }

    private static function builtin(): array
    {
        return [
            'system.ping' => [
                'title' => 'Проверка связи',
                'description' => 'Возвращает версию контракта и текущего пользователя.',
                'write' => false,
                'params' => ['type' => 'object'],
                'result' => [
                    'type' => 'object',
                    'title' => 'Ответ проверки связи',
                    'required' => ['ok', 'version', 'user', 'time'],
                    'additionalProperties' => false,
                    'properties' => [
                        'ok' => ['type' => 'boolean', 'title' => 'Связь есть'],
                        'version' => ['type' => 'string', 'title' => 'Версия контракта'],
                        'user' => [
                            'type' => 'object',
                            'title' => 'Пользователь',
                            'required' => ['id', 'name'],
                            'additionalProperties' => false,
                            'properties' => [
                                'id' => ['type' => 'string', 'title' => 'Идентификатор'],
                                'name' => ['type' => 'string', 'title' => 'Имя'],
                            ],
                        ],
                        'time' => ['type' => 'string', 'title' => 'Время сервера, ISO 8601'],
                    ],
                ],
                'handler' => '\\BoltRpc\\System::ping',
            ],
            'system.methods' => [
                'title' => 'Список методов',
                'description' => 'Отдаёт спецификацию целиком: методы, описания и схемы параметров.',
                'write' => false,
                'params' => ['type' => 'object'],
                'result' => ['type' => 'object'],
                'handler' => '\\BoltRpc\\System::methods',
            ],
            'system.openrpc' => [
                'title' => 'Описание API для генераторов',
                'description' => 'Документ OpenRPC 1.2.6: методы, параметры, схемы ответов и ошибки. Его забирают генераторы клиентов.',
                'write' => false,
                'params' => ['type' => 'object'],
                'result' => ['type' => 'object'],
                'handler' => '\\BoltRpc\\System::openrpc',
            ],
        ];
    }

    /**
     * Разобрать спецификацию: YAML, если есть symfony/yaml, или JSON.
     *
     * JSON работает без зависимостей — им можно пользоваться, если пакет
     * подключён без composer.
     */
    private static function parse(string $path): mixed
    {
        if (str_ends_with(strtolower($path), '.json')) {
            $raw = @file_get_contents($path);

            if ($raw === false) {
                throw RpcError::broken('rpc_spec_invalid', 'Спецификация не читается: ' . $path);
            }

            $spec = json_decode($raw, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw RpcError::broken('rpc_spec_invalid', 'Спецификация не разбирается как JSON: ' . json_last_error_msg() . ' (' . $path . ')');
            }

            return $spec;
        }

        if (!class_exists(Yaml::class)) {
            throw RpcError::broken(
                'rpc_spec_invalid',
                'Для спецификации в YAML нужен symfony/yaml (composer require symfony/yaml). '
                . 'Без него перепишите спеку в JSON и задайте config["rpc"]["spec"] с расширением .json',
            );
        }

        try {
            return Yaml::parseFile($path);
        } catch (\Throwable $error) {
            throw RpcError::broken('rpc_spec_invalid', 'Спецификация не разбирается: ' . $error->getMessage());
        }
    }
}
