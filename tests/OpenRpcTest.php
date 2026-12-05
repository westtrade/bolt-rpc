<?php

declare(strict_types=1);

namespace BoltRpc\Tests;

use Bolt\Core\Application;
use BoltRpc\OpenRpc;
use BoltRpc\Server;
use PHPUnit\Framework\TestCase;

/**
 * Документ OpenRPC: то, что забирает генератор клиентов.
 *
 * Проверяется не «есть ли поле», а пригодность для кодогенерации: параметры
 * идут по имени (сервер принимает объект, а не список), у каждого метода есть
 * схема ответа, `handler` наружу не уезжает, а ошибки — те коды, которые
 * движок действительно возвращает.
 */
final class OpenRpcTest extends TestCase
{
    private const SPEC = <<<'JSON'
{
    "version": "2",
    "title": "Заказы",
    "description": "Демонстрационный контракт",
    "endpoint": "/rpc.php",
    "methods": {
        "orders.add": {
            "title": "Создать заказ",
            "description": "Пишущий метод",
            "write": true,
            "params": {
                "type": "object",
                "required": ["title"],
                "additionalProperties": false,
                "properties": {
                    "title": {"type": "string", "title": "Название", "minLength": 2},
                    "count": {"type": "integer", "title": "Количество", "minimum": 1},
                    "idempotency_key": {"type": "string", "title": "Ключ"}
                }
            },
            "result": {
                "type": "object",
                "required": ["id", "title"],
                "additionalProperties": false,
                "properties": {
                    "id": {"type": "integer", "title": "Номер"},
                    "title": {"type": "string", "title": "Название"}
                }
            },
            "examples": [
                {"title": "Один", "params": {"title": "Раз"}, "result": {"id": 1, "title": "Раз"}}
            ],
            "handler": "Orders.php#add"
        },
        "orders.list": {
            "title": "Список",
            "public": true,
            "params": {"type": "object"},
            "handler": "Orders.php#list"
        }
    }
}
JSON;

    private string $root;

    protected function setUp(): void
    {
        if (!class_exists(Application::class)) {
            self::markTestSkipped('Нужен фреймворк Bolt: ../bolt/vendor/autoload.php');
        }

        $this->root = sys_get_temp_dir() . '/bolt-rpc-openrpc-' . bin2hex(random_bytes(6));

        mkdir($this->root, 0o777, true);
        file_put_contents($this->root . '/spec.json', self::SPEC);

        Server::reset();
    }

    protected function tearDown(): void
    {
        Server::reset();

        if (isset($this->root)) {
            self::remove($this->root);
        }
    }

    public function testDocumentHasVersionAndInfoFromSpec(): void
    {
        $document = $this->document();

        self::assertSame(OpenRpc::VERSION, $document['openrpc']);
        self::assertSame('JSON-RPC API', $document['info']['title'], 'Русский заголовок не годится в имя класса клиента');
        self::assertStringContainsString('Заказы', $document['info']['description'], 'Подпись не теряется');
        self::assertStringContainsString('Демонстрационный контракт', $document['info']['description']);
        self::assertSame('2', $document['info']['version']);
    }

    /**
     * Латинский заголовок остаётся заголовком — он и есть имя класса клиента.
     */
    public function testLatinInfoTitleIsKept(): void
    {
        file_put_contents($this->root . '/spec.json', str_replace('"title": "Заказы"', '"title": "Orders"', self::SPEC));

        Server::reset();

        $document = $this->document();

        self::assertSame('Orders', $document['info']['title']);
        self::assertSame('Демонстрационный контракт', $document['info']['description']);
    }

    /**
     * OpenRPC требует в `servers[].url` URI, а не путь: относительный
     * `/rpc.php` мета-схема отвергает (`should match format "uri"`), и
     * генератор клиента падает до первого шага.
     */
    public function testServerUrlIsAbsolute(): void
    {
        $url = (string) $this->document()['servers'][0]['url'];
        $parts = parse_url($url);

        self::assertNotFalse($parts, 'Адрес сервера — не URI: ' . $url);
        self::assertArrayHasKey('scheme', $parts);
        self::assertArrayHasKey('host', $parts);
        self::assertSame('/rpc.php', $parts['path']);
    }

    public function testServerUrlCanBeSetExplicitly(): void
    {
        $this->app(['openrpc_url' => 'https://api.example.com/rpc']);

        self::assertSame(
            'https://api.example.com/rpc',
            OpenRpc::document()['servers'][0]['url'],
        );
    }

    /**
     * Сервер принимает `{"title": …}`, а не `["…"]`. Генератор, который этого
     * не знает, сделает позиционный вызов — и получит `-32602` на первом же
     * запросе. Поэтому `paramStructure` обязателен и обязателен именно такой.
     */
    public function testParamsAreDescribedByName(): void
    {
        $method = $this->method('orders.add');

        self::assertSame('by-name', $method['paramStructure']);
        self::assertSame(['title', 'count', 'idempotency_key'], array_column($method['params'], 'name'));

        $required = [];

        foreach ($method['params'] as $param) {
            if ($param['required'] === true) {
                $required[] = $param['name'];
            }
        }

        self::assertSame(['title'], $required, 'Обязательность берётся из params.required');
        self::assertSame('Название', $method['params'][0]['summary']);
        self::assertSame('string', $method['params'][0]['schema']['type']);
        self::assertSame(2, $method['params'][0]['schema']['minLength']);
    }

    public function testEveryMethodHasAResultSchema(): void
    {
        foreach ($this->document()['methods'] as $method) {
            self::assertArrayHasKey('result', $method, 'У метода ' . $method['name'] . ' нет схемы ответа');
            self::assertArrayHasKey('schema', $method['result']);
        }
    }

    /**
     * Метод без `result` — законный случай: форма ответа ещё не описана.
     * Поле всё равно обязано быть (иначе документ невалиден), но пустое, с
     * подсказкой автору спеки.
     */
    public function testMethodWithoutResultGetsAnEmptySchemaAndAHint(): void
    {
        $result = $this->method('orders.list')['result'];

        self::assertSame('result', $result['name']);
        self::assertInstanceOf(\stdClass::class, $result['schema'], 'Пустая схема должна быть {} в JSON, а не []');
        self::assertStringContainsString('result', $result['description']);
    }

    /**
     * `handler` — адрес реализации. Клиенту он не нужен, а наружу выдаёт
     * внутреннее устройство сервера: имя файла и метод.
     */
    public function testHandlerIsNotExposed(): void
    {
        $encoded = (string) json_encode($this->document(), JSON_UNESCAPED_UNICODE);

        self::assertStringNotContainsString('handler', $encoded);
        self::assertStringNotContainsString('Orders.php', $encoded);
    }

    /**
     * Публичность — часть контракта: по документу клиент знает, какой метод
     * можно звать без токена. Закрытые методы флага не несут.
     */
    public function testPublicFlagReachesTheDocument(): void
    {
        self::assertTrue($this->method('orders.list')['x-public'], 'Публичный метод должен нести x-public');
        self::assertArrayNotHasKey('x-public', $this->method('orders.add'), 'Закрытый метод не должен нести x-public');
    }

    public function testBuiltinMethodsAreIncluded(): void
    {
        $names = array_column($this->document()['methods'], 'name');

        self::assertContains('system.ping', $names);
        self::assertContains('system.methods', $names);
        self::assertContains('system.openrpc', $names);
    }

    public function testErrorsAreReferencesToComponents(): void
    {
        $document = $this->document();
        $errors = array_keys($document['components']['errors']);

        self::assertNotEmpty($errors);

        foreach ($document['methods'] as $method) {
            foreach ($method['errors'] as $reference) {
                $name = substr((string) $reference['$ref'], strlen('#/components/errors/'));

                self::assertArrayHasKey($name, $document['components']['errors'], 'Ссылка на несуществующую ошибку: ' . $name);
            }
        }

        self::assertSame(-32602, $document['components']['errors']['invalid_params']['code']);
    }

    public function testExamplesAreConvertedToOpenRpcPairing(): void
    {
        $examples = $this->method('orders.add')['examples'];

        self::assertCount(1, $examples);
        self::assertSame('Один', $examples[0]['name']);
        self::assertSame([['name' => 'title', 'value' => 'Раз']], $examples[0]['params']);
        self::assertSame(['name' => 'result', 'value' => ['id' => 1, 'title' => 'Раз']], $examples[0]['result']);
    }

    /**
     * Пример без результата в документ не попадает.
     *
     * OpenRPC требует у примера и параметры, и результат, а генератор клиентов
     * падает на половинчатом примере ещё до разбора документа. Песочница такие
     * примеры по-прежнему показывает — там они и нужны.
     */
    public function testExampleWithoutResultIsNotExported(): void
    {
        file_put_contents($this->root . '/spec.json', str_replace(
            '{"title": "Один", "params": {"title": "Раз"}, "result": {"id": 1, "title": "Раз"}}',
            '{"bundle": "app"}',
            self::SPEC,
        ));

        Server::reset();

        self::assertArrayNotHasKey('examples', $this->method('orders.add'));
    }

    /**
     * Русский заголовок схемы уезжает в `description`, имя типа — латинское.
     *
     * Генераторы берут `title` как имя типа: `@open-rpc/generator` вычищает
     * кириллицу `lodash.deburr`-ом и падает на пустом имени. Подпись при этом
     * не теряется — она остаётся видна человеку, — а имя собирается из пути.
     */
    public function testCyrillicSchemaTitleBecomesDescription(): void
    {
        $method = $this->method('orders.add');
        $param = $method['params'][0];

        self::assertSame('Название', $param['summary'], 'Подпись параметра остаётся');
        self::assertSame('OrdersAddTitle', $param['schema']['title'], 'Имя типа латиницей, из пути');
        self::assertSame('Название', $param['schema']['description']);
    }

    /**
     * Латинский заголовок схемы остаётся заголовком: он и есть имя типа.
     */
    public function testLatinSchemaTitleIsKept(): void
    {
        file_put_contents($this->root . '/spec.json', str_replace(
            '{"type": "string", "title": "Название", "minLength": 2}',
            '{"type": "string", "title": "OrderTitle", "minLength": 2}',
            self::SPEC,
        ));

        Server::reset();

        self::assertSame('OrderTitle', $this->method('orders.add')['params'][0]['schema']['title']);
    }

    /**
     * Вложенные схемы именуются по тому же правилу: массив, его элементы и поля
     * элементов получают имя от родителя, а не безымянный хеш.
     */
    public function testNestedSchemaTitlesAreNamedFromTheirPath(): void
    {
        file_put_contents($this->root . '/spec.json', str_replace(
            '"result": {',
            '"result": {"type": "array", "title": "Список заказов", "items": {"type": "object", "title": "Заказ", "properties": {"id": {"type": "integer", "title": "Номер"}}}}, "unused": {',
            self::SPEC,
        ));

        Server::reset();

        $schema = $this->method('orders.add')['result']['schema'];

        self::assertSame('Список заказов', $schema['description']);
        self::assertSame('OrdersAddResult', $schema['title']);
        self::assertSame('Заказ', $schema['items']['description']);
        self::assertSame('OrdersAddResultItem', $schema['items']['title']);
        self::assertSame('Номер', $schema['items']['properties']['id']['description']);
        self::assertSame('OrdersAddResultItemId', $schema['items']['properties']['id']['title']);
    }

    /**
     * Режим `flat`: имя метода без точки, исходное — в `x-rpc-name`.
     *
     * Точка недопустима в идентификаторе почти любого языка, и генератор,
     * который подставляет имя метода в код напрямую, выдаёт невалидный код.
     */
    public function testFlatModeNamesMethodsWithoutDots(): void
    {
        $this->app(['openrpc_names' => 'flat']);

        $method = $this->method('orders_add');

        self::assertSame('orders_add', $method['name']);
        self::assertSame('orders.add', $method['x-rpc-name']);
        self::assertSame([['name' => 'orders']], $method['tags'], 'Группа остаётся по исходному имени');
    }

    /**
     * В режиме `dotted` (по умолчанию) имя как в спеке, а `x-client-name`
     * подсказывает генератору, как назвать функцию.
     */
    public function testDottedModeKeepsTheWireName(): void
    {
        $method = $this->method('orders.add');

        self::assertSame('orders.add', $method['name']);
        self::assertArrayNotHasKey('x-rpc-name', $method);
    }

    /**
     * У каждой схемы в документе есть латинское имя: без него генератор падает.
     */
    public function testEverySchemaHasALatinName(): void
    {
        $document = $this->document();
        $checked = 0;

        foreach ($document['methods'] as $method) {
            $schemas = [$method['result']['schema']];

            foreach ($method['params'] as $param) {
                $schemas[] = $param['schema'];
            }

            foreach ($schemas as $schema) {
                $checked += $this->assertNamedRecursively($schema);
            }
        }

        self::assertGreaterThan(0, $checked);
    }

    /**
     * @param array<string,mixed>|\stdClass $schema
     */
    private function assertNamedRecursively(array|\stdClass $schema): int
    {
        if ($schema instanceof \stdClass) {
            return 0;
        }

        $title = $schema['title'] ?? null;

        self::assertIsString($title, 'У схемы нет имени: ' . json_encode($schema, JSON_UNESCAPED_UNICODE));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_$][A-Za-z0-9_$ .\-]*$/', $title, 'Имя схемы не латиницей: ' . $title);

        $count = 1;

        foreach ($schema['properties'] ?? [] as $property) {
            if (is_array($property)) {
                $count += $this->assertNamedRecursively($property);
            }
        }

        if (is_array($schema['items'] ?? null)) {
            $count += $this->assertNamedRecursively($schema['items']);
        }

        return $count;
    }

    /**
     * Точка в имени метода — законна для JSON-RPC, но не для идентификатора в
     * языке клиента: генератор подставит `name` как есть и выдаст
     * `public app.info = …` — невалидный TypeScript. Поэтому рядом едет
     * `x-client-name`, а исходное имя остаётся в `name`.
     */
    public function testDottedMethodGetsAClientSafeName(): void
    {
        $method = $this->method('orders.add');

        self::assertSame('orders.add', $method['name'], 'Сервер ждёт имя с точкой');
        self::assertSame('orders_add', $method['x-client-name']);
    }

    /**
     * Имя без точки лишнего поля не получает.
     */
    public function testSimpleMethodHasNoClientName(): void
    {
        file_put_contents($this->root . '/spec.json', str_replace('"orders.add"', '"addOrder"', self::SPEC));

        Server::reset();

        self::assertArrayNotHasKey('x-client-name', $this->method('addOrder'));
    }

    public function testMethodIsTaggedByGroup(): void
    {
        self::assertSame([['name' => 'orders']], $this->method('orders.add')['tags']);
        self::assertSame([['name' => 'system']], $this->method('system.ping')['tags']);
    }

    public function testDocumentIsServedByItsOwnRoute(): void
    {
        $client = new \Bolt\Testing\TestClient($this->app());

        $response = $client->get('/rpc.json');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/json; charset=utf-8');

        $document = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(OpenRpc::VERSION, $document['openrpc']);
        self::assertNotEmpty($document['methods']);
    }

    public function testRouteCanBeTurnedOff(): void
    {
        $client = new \Bolt\Testing\TestClient($this->app(['openrpc' => '']));

        self::assertSame(404, $client->get('/rpc.json')->status());
    }

    /**
     * @return array<string,mixed>
     */
    private function document(): array
    {
        $this->app($this->meta);

        return OpenRpc::document();
    }

    /**
     * @return array<string,mixed>
     */
    private function method(string $name): array
    {
        foreach ($this->document()['methods'] as $method) {
            if ($method['name'] === $name) {
                return $method;
            }
        }

        self::fail('В документе нет метода ' . $name);
    }

    /** @var array<string,mixed> настройки бандла для текущего теста */
    private array $meta = [];

    private function app(array $meta = []): Application
    {
        $this->meta = $meta;
        $meta += [
            'spec' => '/spec.json',
            'handler_dir' => 'handlers',
            'handler_namespace' => 'Demo\\OpenRpc',
        ];

        return Application::boot($this->root, [
            'bundles' => [[dirname(__DIR__), $meta]],
        ]);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach ((array) @scandir($path) as $item) {
            if ($item === '.' || $item === '..' || $item === false) {
                continue;
            }

            self::remove($path . '/' . $item);
        }

        @rmdir($path);
    }
}
