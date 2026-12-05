<?php

declare(strict_types=1);

namespace BoltRpc\Tests;

use Bolt\Core\Application;
use Bolt\Testing\TestClient;
use BoltRpc\Server;
use PHPUnit\Framework\TestCase;

/**
 * Песочница: страница `/rpc` рендерится без Tailwind и Alpine, а инлайновые
 * стили и скрипт переживают `extract_assets()`.
 *
 * Это проверка не «красиво ли», а того, что страница самодостаточна: чужой
 * проект, поставивший бандл, не обязан приносить CSS-фреймворк и Alpine —
 * иначе песочница окажется пустым белым листом без единой ошибки.
 */
final class PageTest extends TestCase
{
    private const SPEC = <<<'JSON'
{
    "version": "1",
    "title": "Демо",
    "methods": {
        "orders.touch": {
            "title": "Отметить",
            "description": "Пишущий метод",
            "write": true,
            "params": {
                "type": "object",
                "properties": {
                    "id": {"type": "integer", "title": "Номер"},
                    "kind": {"type": "string", "enum": ["a", "b"], "title": "Вид"},
                    "flag": {"type": "boolean", "title": "Флаг"}
                }
            },
            "handler": "Orders.php#touch"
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

        $this->root = sys_get_temp_dir() . '/bolt-rpc-page-' . bin2hex(random_bytes(6));

        mkdir($this->root . '/handlers', 0o777, true);
        mkdir($this->root . '/app/components/layout', 0o777, true);
        file_put_contents(
            $this->root . '/app/components/layout/page.php',
            '<main class="shell"><?= $this->section(\'body\') ?></main>',
        );
        file_put_contents($this->root . '/spec.json', self::SPEC);
        file_put_contents(
            $this->root . '/handlers/Orders.php',
            "<?php\n\nnamespace Demo\\Page;\n\nfinal class Orders\n{\n    public static function touch(array \$params, string \$userId): array\n    {\n        return ['ok' => true];\n    }\n}\n",
        );

        if (!class_exists(\Demo\Page\Orders::class)) {
            require_once $this->root . '/handlers/Orders.php';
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

    public function testSandboxRendersWithItsOwnStylesAndScript(): void
    {
        $client = new TestClient($this->app());

        $response = $client->get('/rpc-console');

        $response->assertOk();
        $response->assertSee('id="rpc-spec"');
        $response->assertSee('orders.touch');

        $body = $response->body();

        self::assertStringContainsString('<style>', $body);
        self::assertStringContainsString('class="rpc', $body);
        self::assertStringContainsString('<script>', $body);
        self::assertStringNotContainsString('<style inline', $body);
        self::assertStringNotContainsString('<script inline', $body);
        self::assertStringNotContainsString('x-data', $body);
        self::assertStringNotContainsString('class="px-', $body);
    }

    /**
     * Спецификацию можно скачать: страница уже держит её целиком в `#rpc-spec`,
     * и кнопка собирает файл из того же JSON, а не из второго запроса.
     */
    public function testSandboxOffersTheSpecAsADownload(): void
    {
        $response = (new TestClient($this->app()))->get('/rpc-console');

        $response->assertOk();
        $response->assertSee('id="rpc-download"');
        $response->assertSee('Скачать спецификацию');

        $body = $response->body();

        self::assertStringContainsString("link.download = 'rpc-spec.json'", $body);
        self::assertStringContainsString('JSON.stringify(spec', $body);
        self::assertStringContainsString('URL.createObjectURL', $body);
    }

    /**
     * Сырая спецификация годится человеку, а генератору клиентов нужен
     * OpenRPC: у него описаны схема ответа и форма параметров. Ссылка ведёт на
     * тот же адрес, который регистрирует бандл, — без JavaScript, чтобы её
     * можно было открыть и сохранить как обычный файл.
     */
    public function testSandboxLinksToTheOpenRpcDocument(): void
    {
        $response = (new TestClient($this->app()))->get('/rpc-console');

        $response->assertOk();
        $response->assertSee('Скачать OpenRPC');
        $response->assertSee('href="/rpc.json"');
        $response->assertSee('download="openrpc.json"');
    }

    public function testOpenRpcLinkIsHiddenWhenTheRouteIsOff(): void
    {
        $response = (new TestClient($this->app(['openrpc' => ''])))->get('/rpc-console');

        $response->assertOk();
        $response->assertDontSee('Скачать OpenRPC');
    }

    public function testSandboxUsesTheLayoutWhenConfigured(): void
    {
        $client = new TestClient($this->app(['layout' => 'components::layout/page']));

        $response = $client->get('/rpc-console');

        $response->assertOk();
        $response->assertSee('id="rpc-spec"');
        $response->assertSee('class="shell"');
        self::assertStringNotContainsString('<!doctype html>', strtolower($response->body()));
    }

    private function app(array $meta = []): Application
    {
        $meta += [
            'spec' => '/spec.json',
            'handler_dir' => 'handlers',
            'handler_namespace' => 'Demo\\Page',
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
