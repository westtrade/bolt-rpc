<?php

declare(strict_types=1);

namespace BoltRpc;

/**
 * Спецификация → OpenRPC 1.2.6.
 *
 * Зачем: спецификация бандла удобна человеку (`handler`, `write`, YAML-якоря),
 * но не генератору клиентов. У JSON-RPC есть свой стандарт описания —
 * OpenRPC, — и его понимают готовые инструменты: по документу генерируют
 * клиентов, типы и коллекции запросов, а не пишут их руками.
 *
 * Что меняется при экспорте:
 *
 * - `params` из одного объекта JSON Schema превращается в список параметров
 *   по имени: у каждого своё имя, обязательность и схема. Сервер принимает
 *   `{"title": "…"}`, а не список значений, поэтому `paramStructure` —
 *   `by-name`;
 * - `handler` не попадает в документ: это адрес реализации, клиенту он не
 *   нужен и, главное, выдаёт внутреннее устройство сервера;
 * - появляется `result` — схема ответа. Без неё генератор не знает, что
 *   метод возвращает, и делает из ответа `mixed`;
 * - ошибки становятся ссылками на `components.errors`: коды те же, что
 *   реально возвращает движок.
 *
 * Документ собирается из той же спецификации, что проверяет параметры,
 * поэтому контракт и проверка не расходятся.
 */
final class OpenRpc
{
    /** Версия OpenRPC, под которую собран документ. */
    public const VERSION = '1.2.6';

    /**
     * Какие заголовки схем переживают экспорт.
     *
     * Генераторы превращают `title` в имя типа, поэтому имя должно быть
     * латиницей: кириллицу `lodash.deburr` вычищает, и `@open-rpc/generator`
     * падает на пустом имени.
     */
    private const SAFE_TITLE = '/^[A-Za-z0-9_$][A-Za-z0-9_$ .\-]*$/';

    /**
     * Ошибки, которые может вернуть любой метод.
     *
     * Коды взяты из JSON-RPC 2.0 и из движка: `-32000` — ошибка самого метода
     * (`RpcError`), остальное — обвязка запроса. Клиент по этому списку
     * строит обработку ошибок, поэтому он не должен быть выдуманным.
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const ERRORS = [
        'invalid_params' => [-32602, 'Параметры не прошли проверку по схеме'],
        'rpc_error' => [-32000, 'Метод сообщил об ошибке'],
        'internal_error' => [-32603, 'Обработчик упал с исключением'],
    ];

    /**
     * Документ OpenRPC целиком.
     *
     * @return array<string,mixed>
     */
    public static function document(): array
    {
        $config = Config::current();
        $spec = Server::spec();

        $methods = [];
        $flat = $config->openrpcNames() === 'flat';

        foreach ($spec['methods'] ?? [] as $name => $entry) {
            $name = (string) $name;
            $methods[] = self::method(
                $flat ? self::clientName($name) : $name,
                is_array($entry) ? $entry : [],
                $name,
                self::clientName($name),
            );
        }

        return [
            'openrpc' => self::VERSION,
            'info' => self::info($config, $spec),
            'servers' => [[
                'name' => 'default',
                'url' => self::serverUrl($config, $spec),
                'summary' => 'JSON-RPC 2.0: POST с телом JSON',
            ]],
            'methods' => $methods,
            'components' => [
                'errors' => self::errors(),
            ],
        ];
    }

    /**
     * `info` документа.
     *
     * `title` здесь — не подпись для человека, а имя API: генераторы берут его
     * как имя класса клиента (`export class APIПолигона` — так и было, пока
     * заголовок был русским). Поэтому в `title` уходит только латиница, а
     * русская подпись переезжает в начало `description` — её видно и в
     * песочнице, и в документации сгенерированного клиента.
     *
     * @param array<string,mixed> $spec
     * @return array<string,string>
     */
    private static function info(Config $config, array $spec): array
    {
        $title = (string) ($spec['title'] ?? $config->title());
        $description = (string) ($spec['description'] ?? '');

        if ($title === '' || preg_match(self::SAFE_TITLE, $title) !== 1) {
            $description = $title === '' ? $description : ($description === '' ? $title : $title . '. ' . $description);
            $title = 'JSON-RPC API';
        }

        return [
            'title' => $title,
            'description' => $description,
            'version' => (string) ($spec['version'] ?? Server::VERSION),
        ];
    }

    /**
     * Абсолютный адрес входа.
     *
     * OpenRPC требует здесь URI: относительный `/rpc.php` мета-схема
     * отвергает, и генератор клиента падает до первого шага (проверено на
     * `@open-rpc/generator`: `should match format "uri"`). Поэтому адрес
     * собирается из запроса — документ скачивают с того же хоста, где он
     * живёт, — а `openrpc_url` перекрывает его, когда за прокси или в CLI
     * нужен другой.
     *
     * @param array<string,mixed> $spec
     */
    private static function serverUrl(Config $config, array $spec): string
    {
        $configured = trim((string) $config->value('openrpc_url', ''));

        if ($configured !== '') {
            return $configured;
        }

        $endpoint = '/' . trim((string) ($spec['endpoint'] ?? $config->endpoint()), '/');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');

        // Имя хоста приходит из заголовка запроса: пускаем только то, что
        // бывает в Host, иначе берём заглушку — документ должен оставаться
        // валидным и при сборке из CLI.
        if (preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host) !== 1) {
            $host = '127.0.0.1';
        }

        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

        return ($https ? 'https' : 'http') . '://' . $host . $endpoint;
    }

    /**
     * Один метод.
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    private static function method(string $name, array $entry, string $rpcName, string $clientName): array
    {
        $method = [
            // `name` — то, что уходит в поле `method` JSON-RPC. В режиме `flat`
            // здесь `app_info`: точка недопустима в идентификаторе почти любого
            // языка, и генераторы, подставляющие имя метода в код напрямую
            // (`@open-rpc/generator` для TypeScript выдаёт `public app.info = …`
            // — невалидный код), без этого не работают. Сервер принимает оба
            // имени, поэтому документ не врёт.
            'name' => $name,
            // Параметры приходят объектом по имени, а не списком по позициям.
            // Генератору это нужно знать: иначе он сделает позиционный вызов,
            // и сервер ответит `-32602`.
            'paramStructure' => 'by-name',
            'params' => self::params($entry['params'] ?? null, self::pascal($name)),
            'result' => self::result($entry['result'] ?? null, self::pascal($name) . 'Result'),
            'errors' => self::references(),
        ];

        if ((string) ($entry['title'] ?? '') !== '') {
            $method['summary'] = (string) $entry['title'];
        }

        if ((string) ($entry['description'] ?? '') !== '') {
            $method['description'] = (string) $entry['description'];
        }

        // Группа — префикс до точки: так методы одного раздела попадают в один
        // тег, и генератор складывает их в один класс или модуль.
        $method['tags'] = [['name' => self::group($rpcName)]];

        if ($clientName !== $name) {
            $method['x-client-name'] = $clientName;
        }

        if ($rpcName !== $name) {
            $method['x-rpc-name'] = $rpcName;
        }

        // Публичность — часть контракта: клиент по документу знает, какой
        // метод можно звать без токена.
        if (($entry['public'] ?? false) === true) {
            $method['x-public'] = true;
        }

        $examples = self::examples($entry['examples'] ?? null);

        if ($examples !== []) {
            $method['examples'] = $examples;
        }

        return $method;
    }

    /**
     * Параметры метода: объект JSON Schema → список параметров по имени.
     *
     * @return list<array<string,mixed>>
     */
    private static function params(mixed $schema, string $base = ''): array
    {
        if (!is_array($schema)) {
            return [];
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $params = [];

        foreach ($properties as $name => $property) {
            $property = is_array($property) ? $property : [];

            $param = [
                'name' => (string) $name,
                'required' => in_array($name, $required, true),
            ];

            if ((string) ($property['title'] ?? '') !== '') {
                $param['summary'] = (string) $property['title'];
            }

            if ((string) ($property['description'] ?? '') !== '') {
                $param['description'] = (string) $property['description'];
            }

            $param['schema'] = self::schema($property, $base . self::pascal((string) $name));

            $params[] = $param;
        }

        return $params;
    }

    /**
     * Схема ответа.
     *
     * Метод без `result` всё равно должен его получить: без обязательного
     * поля документ невалиден. Схема при этом пустая — «что угодно», и в
     * описании прямо сказано, чего не хватает.
     *
     * @return array<string,mixed>
     */
    private static function result(mixed $schema, string $base = 'Result'): array
    {
        if (!is_array($schema)) {
            return [
                'name' => 'result',
                'description' => 'Форма ответа не описана: добавьте `result` в спецификацию метода, чтобы клиент знал, что он получает',
                'schema' => self::schema(null),
            ];
        }

        $result = ['name' => 'result'];

        if ((string) ($schema['title'] ?? '') !== '') {
            $result['summary'] = (string) $schema['title'];
        }

        if ((string) ($schema['description'] ?? '') !== '') {
            $result['description'] = (string) $schema['description'];
        }

        $result['schema'] = self::schema($schema, $base);

        return $result;
    }

    /**
     * Схема как объект JSON: пустая схема — это `{}`, а не `[]`.
     *
     * Разница видна только в JSON, но именно её читает генератор: `[]` — это
     * массив, и схема `[]` невалидна.
     *
     * @return array<string,mixed>|\stdClass
     */
    private static function schema(mixed $schema, string $name = 'Schema'): array|\stdClass
    {
        if (!is_array($schema) || $schema === []) {
            return new \stdClass();
        }

        return self::named($schema, $name);
    }

    /**
     * Дать схеме и всем её вложенным схемам латинские имена.
     *
     * `title` схемы генераторы берут как имя типа. Русский заголовок для этого
     * не годится: `@open-rpc/generator` прогоняет его через `lodash.deburr`
     * (тот вычищает кириллицу) и падает на пустом имени —
     * `Cannot read properties of undefined (reading 'toUpperCase')`, проверено
     * на документе полигона. Поэтому:
     *
     * - латинский `title` автора остаётся как есть: он и есть имя типа;
     * - русский `title` переезжает в `description` (человеку видно, генератору
     *   не мешает), а имя типа собирается из пути: метод `app.info` и поле
     *   `counts` дают `AppInfoResultCounts`. Так имена читаемы и не совпадают
     *   у разных схем — совпадение склеило бы разные типы в один.
     *
     * @param array<string,mixed> $schema
     * @return array<string,mixed>
     */
    private static function named(array $schema, string $name): array
    {
        $title = $schema['title'] ?? null;

        if (is_string($title) && $title !== '' && preg_match(self::SAFE_TITLE, $title) === 1) {
            $name = $title;
        } else {
            if (is_string($title) && $title !== '' && (string) ($schema['description'] ?? '') === '') {
                $schema['description'] = $title;
            }

            $schema['title'] = $name;
        }

        $properties = $schema['properties'] ?? null;

        if (is_array($properties)) {
            foreach ($properties as $property => $value) {
                if (is_array($value)) {
                    $schema['properties'][$property] = self::named($value, $name . self::pascal((string) $property));
                }
            }
        }

        if (is_array($schema['items'] ?? null)) {
            $schema['items'] = self::named($schema['items'], $name . 'Item');
        }

        return $schema;
    }

    /**
     * `app.info` → `AppInfo`: имя типа из имени метода.
     */
    private static function pascal(string $value): string
    {
        $parts = preg_split('/[^A-Za-z0-9]+/', $value) ?: [];
        $name = '';

        foreach ($parts as $part) {
            if ($part !== '') {
                $name .= ucfirst($part);
            }
        }

        return $name === '' ? 'Schema' : $name;
    }

    /**
     * Примеры вызова.
     *
     * В OpenRPC пример — это пара «параметры + результат»: `ExamplePairing`
     * требует оба поля. Пример из одних параметров туда не переносится:
     * генератор падает на нём ещё до разбора документа
     * (`Cannot read properties of undefined (reading '$ref')` в
     * `dereference-document`), а дописывать за автора пустой результат — врать
     * о форме ответа. Такие примеры остаются в песочнице, где они и полезны.
     *
     * Форма в спецификации:
     * `{title: …, params: {…}, result: …}` — подпись необязательна.
     *
     * @return list<array<string,mixed>>
     */
    private static function examples(mixed $examples): array
    {
        if (!is_array($examples)) {
            return [];
        }

        $result = [];
        $index = 0;

        foreach ($examples as $example) {
            $index++;

            if (!is_array($example) || !is_array($example['params'] ?? null) || !array_key_exists('result', $example)) {
                continue;
            }

            $pairing = [
                'name' => (string) ($example['title'] ?? 'пример ' . $index),
                'params' => [],
            ];

            foreach ($example['params'] as $key => $value) {
                $pairing['params'][] = ['name' => (string) $key, 'value' => $value];
            }

            $pairing['result'] = ['name' => 'result', 'value' => $example['result']];

            $result[] = $pairing;
        }

        return $result;
    }

    /**
     * @return array<string, array{code: int, message: string}>
     */
    private static function errors(): array
    {
        $errors = [];

        foreach (self::ERRORS as $name => [$code, $message]) {
            $errors[$name] = ['code' => $code, 'message' => $message];
        }

        return $errors;
    }

    /**
     * @return list<array{'\$ref': string}>
     */
    private static function references(): array
    {
        $references = [];

        foreach (array_keys(self::ERRORS) as $name) {
            $references[] = ['$ref' => '#/components/errors/' . $name];
        }

        return $references;
    }

    /**
     * Имя метода, пригодное для идентификатора в языке клиента.
     *
     * `app.info` → `app_info`: точка в имени функции недопустима почти везде,
     * кроме самого JSON-RPC. Исходное имя остаётся в `name`, так что вызов
     * по-прежнему уходит с `"method": "app.info"`.
     */
    public static function clientName(string $name): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_]+/', '_', $name) ?? $name;
        $safe = trim($safe, '_');

        if ($safe === '') {
            return 'method';
        }

        if (ctype_digit($safe[0])) {
            $safe = '_' . $safe;
        }

        return $safe;
    }

    private static function group(string $name): string
    {
        return str_contains($name, '.') ? explode('.', $name, 2)[0] : 'other';
    }
}
