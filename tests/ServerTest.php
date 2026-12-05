<?php

declare(strict_types=1);

namespace BoltRpc\Tests;

use Bolt\Core\Application;
use BoltRpc\RpcError;
use BoltRpc\Server;
use PHPUnit\Framework\TestCase;

/**
 * Движок целиком: разбор запроса, проверка параметров, поиск обработчика,
 * идемпотентность и ошибки.
 *
 * Тесты поднимают настоящее приложение Bolt во временном каталоге: настройки
 * бандла читаются из `Runtime`, поэтому подделать их иначе не выйдет. Бандл
 * объявляется абсолютным путём — так же, как проект объявляет соседний
 * каталог `../bundles/bolt-rpc`.
 */
final class ServerTest extends TestCase
{
    private const HANDLER = <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo\Rpc;

final class Orders
{
    public static int $calls = 0;

    public static ?string $token = null;

    public static function add(array $params, string $userId): array
    {
        self::$calls++;

        return [
            'id' => 42,
            'title' => (string) ($params['title'] ?? ''),
            'user' => $userId,
        ];
    }

    public static function auth(?string $token): ?string
    {
        self::$token = $token;

        return $token === 'good' ? 'u-7' : null;
    }

    public static function user(string $userId): array
    {
        return ['id' => $userId, 'name' => 'Семён'];
    }

    public static function describe(\Throwable $error): array
    {
        return [
            'error' => 'demo_failed',
            'message' => 'Демо не сработало: ' . $error->getMessage(),
            'status' => 502,
        ];
    }

    public static function touch(array $params, string $userId): array
    {
        return ['ok' => true, 'user' => $userId];
    }

    public static function boom(array $params, string $userId): array
    {
        throw new \RuntimeException('внутренняя поломка');
    }
}
PHP;

    private const SPEC = <<<'JSON'
{
    "version": "1",
    "title": "Демо",
    "description": "Проверочный контракт",
    "methods": {
        "orders.add": {
            "title": "Создать заказ",
            "description": "Пишущий метод",
            "write": true,
            "params": {
                "type": "object",
                "required": ["title"],
                "properties": {
                    "title": {"type": "string", "title": "Название", "minLength": 2},
                    "idempotency_key": {"type": "string"}
                }
            },
            "handler": "Orders.php#add"
        },
        "orders.touch": {
            "title": "Отметить",
            "write": true,
            "params": {"type": "object", "properties": {"idempotency_key": {"type": "string"}}},
            "handler": "Orders.php#touch"
        },
        "orders.alt": {
            "title": "Через имя класса",
            "params": {"type": "object", "properties": {"title": {"type": "string"}}},
            "handler": "\\Demo\\Rpc\\Orders::add"
        },
        "orders.boom": {
            "title": "Падает",
            "params": {"type": "object"},
            "handler": "Orders.php#boom"
        },
        "orders.public": {
            "title": "Публичный",
            "public": true,
            "params": {"type": "object"},
            "handler": "Orders.php#touch"
        }
    }
}
JSON;

    private const SPEC_YAML = <<<'YAML'
version: '1'
title: Демо в YAML
methods:
  orders.touch:
    title: Отметить
    write: true
    params:
      type: object
      properties:
        idempotency_key:
          type: string
    handler: Orders.php#touch
YAML;

    private const AUTH_COUNTER = <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo\Rpc;

final class AuthCounter
{
    public static int $calls = 0;

    public static function check(?string $token): ?string
    {
        self::$calls++;

        return $token === 'good' ? 'u-7' : null;
    }
}
PHP;

    private string $root;

    protected function setUp(): void
    {
        if (!class_exists(Application::class)) {
            self::markTestSkipped('Нужен фреймворк Bolt: ../bolt/vendor/autoload.php');
        }

        $this->root = sys_get_temp_dir() . '/bolt-rpc-' . bin2hex(random_bytes(6));

        mkdir($this->root . '/handlers', 0o777, true);
        file_put_contents($this->root . '/handlers/Orders.php', self::HANDLER);
        file_put_contents($this->root . '/spec.json', self::SPEC);
        file_put_contents($this->root . '/spec.yaml', self::SPEC_YAML);

        // Обработчик подключаем сами: в тестах он лежит во временном каталоге,
        // а не в composer-автозагрузке. Класс объявляется один раз на прогон,
        // поэтому второй файл с тем же именем не подключаем.
        if (!class_exists(\Demo\Rpc\Orders::class)) {
            require_once $this->root . '/handlers/Orders.php';
        }

        file_put_contents($this->root . '/handlers/AuthCounter.php', self::AUTH_COUNTER);

        if (!class_exists(\Demo\Rpc\AuthCounter::class)) {
            require_once $this->root . '/handlers/AuthCounter.php';
        }

        Server::reset();
    }

    protected function tearDown(): void
    {
        Server::reset();

        if (isset($this->root)) {
            self::remove($this->root);
        }
    }

    public function testSystemPingIsBuiltIn(): void
    {
        $this->app();

        $answer = Server::handle($this->rpc('system.ping'), null);

        self::assertSame('2.0', $answer['jsonrpc']);
        self::assertTrue($answer['result']['ok']);
        self::assertSame(Server::VERSION, $answer['result']['version']);
        self::assertSame('anonymous', $answer['result']['user']['id']);
    }

    public function testSystemMethodsListsTheContract(): void
    {
        $this->app();

        $answer = Server::handle($this->rpc('system.methods'), null);

        self::assertSame('Демо', $answer['result']['title']);
        self::assertArrayHasKey('orders.add', $answer['result']['methods']);
        self::assertArrayHasKey('system.ping', $answer['result']['methods']);
    }

    public function testUnknownMethodIsReported(): void
    {
        $this->app();

        $answer = Server::handle($this->rpc('nope.method'), null);

        self::assertSame(-32601, $answer['error']['code']);
        self::assertSame('rpc_method_not_found', $answer['error']['data']['error']);
    }

    /**
     * Клиент, сгенерированный по документу в режиме `flat`, зовёт `orders_add`.
     * Оба имени ведут к одному обработчику: документ можно брать как есть.
     */
    public function testFlatMethodNameReachesTheSameHandler(): void
    {
        $this->app();

        $dotted = Server::handle($this->rpc('orders.add', ['title' => 'Раз']), null);
        $flat = Server::handle($this->rpc('orders_add', ['title' => 'Раз']), null);

        self::assertArrayNotHasKey('error', $flat);
        self::assertSame($dotted['result'], $flat['result']);
    }

    /**
     * Алиас не превращает любой неизвестный метод в существующий: `nope_method`
     * по-прежнему `-32601`.
     */
    public function testAliasDoesNotInventMethods(): void
    {
        $this->app();

        $answer = Server::handle($this->rpc('nope_method'), null);

        self::assertSame(-32601, $answer['error']['code']);
    }

    public function testParamsAreValidatedBeforeTheHandlerRuns(): void
    {
        $this->app();
        \Demo\Rpc\Orders::$calls = 0;

        $answer = Server::handle($this->rpc('orders.add', ['idempotency_key' => 'k-1']), null);

        self::assertSame(-32602, $answer['error']['code']);
        self::assertSame('rpc_params_invalid', $answer['error']['data']['error']);
        self::assertSame('title', $answer['error']['data']['field']);
        self::assertSame(0, \Demo\Rpc\Orders::$calls);
    }

    public function testHandlerIsFoundByFileAndCalled(): void
    {
        $this->app();
        \Demo\Rpc\Orders::$calls = 0;

        $answer = Server::handle($this->rpc('orders.add', ['title' => 'Первый']), null);

        self::assertSame('Первый', $answer['result']['title']);
        self::assertSame('anonymous', $answer['result']['user']);
        self::assertSame(1, \Demo\Rpc\Orders::$calls);
    }

    public function testHandlerCanBeAddressedByClassName(): void
    {
        $this->app();

        $answer = Server::handle($this->rpc('orders.alt', ['title' => 'Так тоже']), null);

        self::assertSame('Так тоже', $answer['result']['title']);
    }

    public function testRepeatWithSameKeyDoesNotCallTheHandlerAgain(): void
    {
        $this->app();
        \Demo\Rpc\Orders::$calls = 0;

        $first = Server::handle($this->rpc('orders.add', ['title' => 'Раз', 'idempotency_key' => 'k-2']), null);
        $second = Server::handle($this->rpc('orders.add', ['title' => 'Раз', 'idempotency_key' => 'k-2']), null);

        self::assertSame(1, \Demo\Rpc\Orders::$calls);
        self::assertArrayNotHasKey('idempotent', $first['result']);
        self::assertTrue($second['result']['idempotent']);
        self::assertSame($first['result']['id'], $second['result']['id']);
    }

    public function testSameKeyWithAnotherMethodIsAConflict(): void
    {
        $this->app();

        Server::handle($this->rpc('orders.add', ['title' => 'Раз', 'idempotency_key' => 'k-3']), null);
        $answer = Server::handle($this->rpc('orders.touch', ['idempotency_key' => 'k-3']), null);

        self::assertSame('rpc_idempotency_conflict', $answer['error']['data']['error']);
        self::assertSame(409, $answer['error']['data']['status']);
        self::assertSame('idempotency_key', $answer['error']['data']['field']);
    }

    public function testHandlerExceptionBecomesInternalError(): void
    {
        $this->app();

        $answer = Server::handle($this->rpc('orders.boom'), null);

        self::assertSame(-32603, $answer['error']['code']);
        self::assertSame('unknown_error', $answer['error']['data']['error']);
        self::assertSame(500, $answer['error']['data']['status']);
        self::assertStringContainsString('внутренняя поломка', $answer['error']['message']);
    }

    public function testErrorMapperOfTheProjectIsUsed(): void
    {
        $this->app(['errors' => 'Demo\\Rpc\\Orders::describe']);

        $answer = Server::handle($this->rpc('orders.boom'), null);

        self::assertSame('demo_failed', $answer['error']['data']['error']);
        self::assertSame(502, $answer['error']['data']['status']);
        self::assertStringContainsString('Демо не сработало', $answer['error']['message']);
    }

    public function testAuthRejectionGivesUnauthorized(): void
    {
        $this->app(['auth' => 'Demo\\Rpc\\Orders::auth']);

        $answer = Server::handle($this->rpc('system.ping'), 'плохой');

        self::assertSame(-32000, $answer['error']['code']);
        self::assertSame('unauthorized', $answer['error']['data']['error']);
        self::assertSame(401, $answer['error']['data']['status']);
    }

    public function testAuthCallbackSeesTheTokenAndItsUserIsUsed(): void
    {
        \Demo\Rpc\Orders::$token = null;

        $this->app([
            'auth' => 'Demo\\Rpc\\Orders::auth',
            'user' => 'Demo\\Rpc\\Orders::user',
        ]);

        $answer = Server::handle($this->rpc('system.ping'), 'good');

        self::assertSame('good', \Demo\Rpc\Orders::$token);
        self::assertSame('u-7', $answer['result']['user']['id']);
        self::assertSame('Семён', $answer['result']['user']['name']);
    }

    public function testConfiguredStoreClassIsUsed(): void
    {
        FixtureStore::$rows = [];
        $this->app(['idempotency' => FixtureStore::class]);

        Server::handle($this->rpc('orders.add', ['title' => 'Раз', 'idempotency_key' => 'k-5']), null);

        self::assertArrayHasKey("anonymous\0k-5", FixtureStore::$rows);
    }

    public function testUnresolvableStoreIsReportedInsteadOfFallingBackToMemory(): void
    {
        $this->app(['idempotency' => 'Demo\\Rpc\\Missing::make']);

        $answer = Server::handle($this->rpc('orders.add', ['title' => 'Раз', 'idempotency_key' => 'k-6']), null);

        self::assertSame('rpc_config_invalid', $answer['error']['data']['error']);
        self::assertStringContainsString('idempotency', $answer['error']['message']);
    }

    public function testUncallableConfigIsReportedInsteadOfIgnored(): void
    {
        $this->app(['auth' => 'Demo\\Rpc\\Missing::check']);

        $answer = Server::handle($this->rpc('system.ping'), 'любой');

        self::assertSame('rpc_config_invalid', $answer['error']['data']['error']);
        self::assertStringContainsString('App\\Rpc\\Auth::check', $answer['error']['message']);
    }

    public function testBatchIsAnsweredWithAList(): void
    {
        $this->app();

        $raw = json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'system.ping'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'nope.method'],
        ]);

        $answer = Server::handle((string) $raw, null);

        self::assertIsList($answer);
        self::assertCount(2, $answer);
        self::assertSame(1, $answer[0]['id']);
        self::assertSame(-32601, $answer[1]['error']['code']);
    }

    public function testBrokenJsonIsReportedAsParseError(): void
    {
        $this->app();

        $answer = Server::handle('{', null);

        self::assertSame(-32700, $answer['error']['code']);
        self::assertSame('rpc_invalid_request', $answer['error']['data']['error']);
    }

    public function testYamlSpecIsParsed(): void
    {
        $this->app(['spec' => '/spec.yaml']);

        $answer = Server::handle($this->rpc('orders.touch'), null);

        self::assertTrue($answer['result']['ok']);
    }

    public function testMissingSpecIsReported(): void
    {
        $this->app(['spec' => '/net-takoy.yaml']);

        $this->expectException(RpcError::class);
        $this->expectExceptionMessage('Нет файла спецификации');

        Server::handle($this->rpc('system.ping'), null);
    }

    /**
     * Уведомление — вызов без поля `id`: исполняется, но ответа не получает
     * (спецификация 4.1). `handle()` возвращает null — отвечать нечем.
     */
    public function testNotificationIsExecutedWithoutAnAnswer(): void
    {
        $this->app();
        \Demo\Rpc\Orders::$calls = 0;

        $answer = Server::handle((string) json_encode([
            'jsonrpc' => '2.0',
            'method' => 'orders.add',
            'params' => ['title' => 'Уведомление'],
        ]), null);

        self::assertNull($answer);
        self::assertSame(1, \Demo\Rpc\Orders::$calls);
    }

    /** Уведомление с ошибкой не отвечает и не падает — поломка уходит в лог. */
    public function testFailingNotificationIsLoggedAndStaysSilent(): void
    {
        $this->app();
        \Bolt\Core\Diagnostics::reset();
        \Bolt\Core\Diagnostics::silent(true);

        $answer = Server::handle((string) json_encode([
            'jsonrpc' => '2.0',
            'method' => 'orders.boom',
        ]), null);

        self::assertNull($answer);

        $logged = implode("\n", \Bolt\Core\Diagnostics::messages());

        self::assertStringContainsString('orders.boom', $logged);
        self::assertStringContainsString('уведомление', $logged);
    }

    /** Батч из одних уведомлений: пустого массива сервер не отдаёт (6). */
    public function testBatchOfOnlyNotificationsAnswersNothing(): void
    {
        $this->app();

        $answer = Server::handle((string) json_encode([
            ['jsonrpc' => '2.0', 'method' => 'system.ping'],
            ['jsonrpc' => '2.0', 'method' => 'nope.method'],
        ]), null);

        self::assertNull($answer);
    }

    /** Батч с уведомлениями и вызовами: в списке только ответы на вызовы. */
    public function testBatchWithNotificationsReturnsOnlyCallAnswers(): void
    {
        $this->app();

        $answer = Server::handle((string) json_encode([
            ['jsonrpc' => '2.0', 'method' => 'system.ping'],
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'system.ping'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'nope.method'],
        ]), null);

        self::assertIsList($answer);
        self::assertCount(2, $answer);
        self::assertSame(1, $answer[0]['id']);
        self::assertSame(2, $answer[1]['id']);
        self::assertSame(-32601, $answer[1]['error']['code']);
    }

    /** `"id": null` — вызов с ответом, а не уведомление: поле есть. */
    public function testNullIdIsACallNotANotification(): void
    {
        $this->app();

        $answer = Server::handle((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => null,
            'method' => 'system.ping',
        ]), null);

        self::assertIsArray($answer);
        self::assertArrayHasKey('result', $answer);
        self::assertNull($answer['id']);
    }

    public function testMissingJsonrpcFieldIsRejected(): void
    {
        $this->app();

        $answer = Server::handle((string) json_encode([
            'id' => 1,
            'method' => 'system.ping',
        ]), null);

        self::assertSame(-32600, $answer['error']['code']);
        self::assertSame('rpc_invalid_request', $answer['error']['data']['error']);
    }

    /** `jsonrpc` должен быть ровно строкой "2.0": число и "1.0" — не годятся. */
    public function testWrongJsonrpcValueIsRejected(): void
    {
        $this->app();

        foreach (['1.0', 2.0] as $version) {
            $answer = Server::handle((string) json_encode([
                'jsonrpc' => $version,
                'id' => 1,
                'method' => 'system.ping',
            ]), null);

            self::assertSame(-32600, $answer['error']['code'], 'jsonrpc=' . var_export($version, true));
        }
    }

    /** `method` не строка — ошибка формы вызова, а не warning из PHP. */
    public function testNonStringMethodIsInvalidRequest(): void
    {
        $this->app();

        $answer = Server::handle((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => ['system.ping'],
        ]), null);

        self::assertSame(-32600, $answer['error']['code']);
    }

    /** `id` — объект или булево: не строка, не число, не null. */
    public function testWrongIdTypeIsRejected(): void
    {
        $this->app();

        $answer = Server::handle((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => ['nested'],
            'method' => 'system.ping',
        ]), null);

        self::assertSame(-32600, $answer['error']['code']);
    }

    /** Отказ доступа — ответу своего вызова: батч получает список, не 401. */
    public function testBatchWithRejectedAuthStillGetsAList(): void
    {
        $this->app(['auth' => 'Demo\\Rpc\\Orders::auth']);

        $answer = Server::handle((string) json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'system.ping'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'system.methods'],
        ]), 'плохой');

        self::assertIsList($answer);
        self::assertCount(2, $answer);

        foreach ($answer as $one) {
            self::assertSame(-32000, $one['error']['code']);
            self::assertSame('unauthorized', $one['error']['data']['error']);
        }

        self::assertSame(1, $answer[0]['id']);
        self::assertSame(2, $answer[1]['id']);
    }

    /** Авторизация в батче проверяется один раз: вызовы исполняются под тем же пользователем. */
    public function testAuthIsCheckedOncePerBatch(): void
    {
        $this->app(['auth' => 'Demo\\Rpc\\Orders::auth']);
        \Demo\Rpc\Orders::$token = null;

        $answer = Server::handle((string) json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'orders.alt', 'params' => ['title' => 'Раз']],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'orders.alt', 'params' => ['title' => 'Два']],
        ]), 'good');

        self::assertSame('u-7', $answer[0]['result']['user']);
        self::assertSame('u-7', $answer[1]['result']['user']);
    }

    /** `{}` — одиночный невалидный вызов, `[]` — пустой батч: оба -32600. */
    public function testEmptyObjectAndEmptyBatchAreBothInvalidRequest(): void
    {
        $this->app();

        $object = Server::handle('{}', null);
        $batch = Server::handle('[]', null);

        self::assertSame(-32600, $object['error']['code']);
        self::assertSame('rpc_invalid_request', $object['error']['data']['error']);
        self::assertSame(-32600, $batch['error']['code']);
        self::assertNotSame($object['error']['message'], $batch['error']['message']);
    }

    /** Публичный метод исполняется без токена и без вызова auth. */
    public function testPublicMethodSkipsAuth(): void
    {
        $this->app(['auth' => 'Demo\\Rpc\\Orders::auth']);

        $answer = Server::handle($this->rpc('orders.public'), 'плохой');

        self::assertArrayNotHasKey('error', $answer);
        self::assertTrue($answer['result']['ok']);
        // Гость — внутренняя конвенция: его id наружу не отдаём.
        self::assertArrayNotHasKey('user', $answer['result']);
    }

    /** auth для публичного метода не зовётся вовсе: считаем обращения. */
    public function testAuthIsNeverCalledForPublicMethod(): void
    {
        $this->app(['auth' => 'Demo\\Rpc\\AuthCounter::check']);

        Server::handle($this->rpc('orders.public'), 'любой');
        self::assertSame(0, \Demo\Rpc\AuthCounter::$calls);

        Server::handle($this->rpc('orders.alt', ['title' => 'Раз']), 'good');
        self::assertSame(1, \Demo\Rpc\AuthCounter::$calls);
    }

    /** Закрытый метод под тем же токеном — по-прежнему требует доступа. */
    public function testPrivateMethodStillRequiresAuthNextToAPublicOne(): void
    {
        $this->app(['auth' => 'Demo\\Rpc\\Orders::auth']);

        $batch = Server::handle((string) json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'orders.public'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'orders.alt', 'params' => ['title' => 'Раз']],
        ]), 'плохой');

        self::assertArrayNotHasKey('user', $batch[0]['result']);
        self::assertTrue($batch[0]['result']['ok']);
        self::assertSame('unauthorized', $batch[1]['error']['data']['error']);
    }

    /** Публичный метод не отдаёт `#guest#`, даже если auth вернул его сам. */
    public function testPublicMethodHidesGuestFromTheAnswer(): void
    {
        $this->app(['auth' => 'Demo\\Rpc\\Orders::auth']);

        $answer = Server::handle($this->rpc('orders.public'), 'хороший');

        self::assertArrayNotHasKey('user', $answer['result']);
    }

    /** Публичный write — редкая пара: метод попадает в предупреждение. */
    public function testPublicWriteMethodIsWarnedAbout(): void
    {
        $spec = json_decode((string) file_get_contents($this->root . '/spec.json'), true, 512, JSON_THROW_ON_ERROR);
        $spec['methods']['orders.public']['write'] = true;
        file_put_contents($this->root . '/spec.json', (string) json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        Server::reset();
        \Bolt\Core\Diagnostics::reset();
        $this->app();

        Server::handle($this->rpc('orders.public'), null);

        $logged = implode("\n", \Bolt\Core\Diagnostics::messages());

        self::assertStringContainsString('orders.public', $logged);
        self::assertStringContainsString('public и write', $logged);
    }

    /** Обычный write метод предупреждения не даёт. */
    public function testPlainWriteMethodIsNotWarnedAbout(): void
    {
        Server::reset();
        \Bolt\Core\Diagnostics::reset();
        $this->app();

        Server::handle($this->rpc('orders.public'), null);

        $logged = implode("\n", \Bolt\Core\Diagnostics::messages());

        self::assertStringNotContainsString('public и write', $logged);
    }

    /** Поднять приложение с бандлом и заданными настройками. */
    private function app(array $meta = []): void
    {
        $meta += [
            'spec' => '/spec.json',
            'handler_dir' => 'handlers',
            'handler_namespace' => 'Demo\\Rpc',
        ];

        Application::boot($this->root, [
            'bundles' => [[dirname(__DIR__), $meta]],
        ]);
    }

    /** Тело запроса JSON-RPC. */
    private function rpc(string $method, array $params = []): string
    {
        return (string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params,
        ], JSON_UNESCAPED_UNICODE);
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
