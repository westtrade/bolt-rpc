<?php

declare(strict_types=1);

/**
 * Бандл «rpc» — JSON-RPC 2.0 по спецификации.
 *
 * Общий бандл: движок (разбор запроса, проверка параметров, идемпотентность,
 * ответ) живёт здесь, а методы — в проекте. Контракт лежит в спецификации
 * (YAML или JSON): там список методов, их описания и JSON Schema параметров.
 * Обработчики находятся по `handler` из спецификации.
 *
 * Живёт вне фреймворка: пакет кладут рядом с проектом (`../bundles/bolt-rpc`)
 * и объявляют строкой в `bundles`. Поэтому `boot()` подключает свои классы
 * сам — composer-автозагрузки у такого подключения нет.
 *
 * Что настраивается (ключ `configSchema()` ниже): путь к спецификации,
 * namespace и каталог обработчиков, функция доступа по токену, хранилище
 * ключей идемпотентности, макет песочницы.
 */

use Bolt\Core\Application;
use Bolt\Core\Bundle\BundleBootInterface;
use Bolt\Core\Bundle\BundleConfigInterface;
use Bolt\Core\Bundle\BundleInterface;
use Bolt\Core\Http\Response;
use Bolt\Core\Routing\Route;

return new class implements BundleInterface, BundleBootInterface, BundleConfigInterface {
    public function name(): string
    {
        return 'rpc';
    }

    public function boot(Application $app): void
    {
        // Классы бандла подключаются здесь, а не composer-ом: пакет часто
        // лежит соседним каталогом и в автозагрузку проекта не попадает.
        // Порядок важен только для читаемости — зависимости разрешает PHP.
        foreach ([
            'RpcError.php',
            'Config.php',
            'Schema.php',
            'IdempotencyStore.php',
            'MemoryIdempotencyStore.php',
            'PdoIdempotencyStore.php',
            'Server.php',
            'System.php',
            'OpenRpc.php',
            'Endpoint.php',
        ] as $file) {
            require_once __DIR__ . '/src/' . $file;
        }

        // YAML-спецификация требует symfony/yaml. Когда бандл лежит соседним
        // каталогом, зависимости проекта его не видят — подключаем свой
        // autoload, если он есть. Без него спецификация читается из JSON.
        $vendor = __DIR__ . '/vendor/autoload.php';

        if (!class_exists(\Symfony\Component\Yaml\Yaml::class) && is_file($vendor)) {
            require_once $vendor;
        }

        // Документ OpenRPC по обычному адресу: генератору клиентов нужен URL,
        // а не вызов JSON-RPC (иначе получается замкнутый круг — клиента ещё
        // нет, а метод уже надо вызвать). Маршрут регистрируется здесь, а не
        // страницей: страница отдала бы HTML.
        $path = trim((string) $app->bundles()->get('rpc')->configValue('openrpc', '/rpc.json'), '/');

        if ($path !== '') {
            $app->router()->add(new Route(
                $path,
                name: 'rpc.openrpc',
                view: static fn (): Response => Response::json(\BoltRpc\OpenRpc::document()),
            ));
        }
    }

    public function configSchema(): array
    {
        return [
            'spec' => [
                'type' => 'string',
                'default' => '/public/rpc.yaml',
                'description' => 'Спецификация: путь от корня приложения (или существующий абсолютный). .yaml требует symfony/yaml, .json работает всегда',
            ],
            'endpoint' => [
                'type' => 'string',
                'default' => '/rpc.php',
                'description' => 'Адрес входа: показывается в песочнице и уходит в curl-пример',
            ],
            'handler_dir' => [
                'type' => 'string',
                'default' => 'app/rpc',
                'description' => 'Каталог обработчиков от корня приложения',
            ],
            'handler_namespace' => [
                'type' => 'string',
                'default' => 'App\\Rpc',
                'description' => 'Namespace обработчиков: «Day.php#addRow» → App\\Rpc\\Day::addRow',
            ],
            'auth' => [
                'type' => 'callable',
                'nullable' => true,
                'default' => null,
                'description' => 'Статический метод «Класс::метод» с сигнатурой (?string $token): ?string — id пользователя или null (401). В конфиге бандла допустимы только строки, поэтому замыкание сюда не положить. Без него доступ открыт: только для разработки',
            ],
            'user' => [
                'type' => 'callable',
                'nullable' => true,
                'default' => null,
                'description' => 'Статический метод «Класс::метод»: (string $userId): array — данные пользователя для system.ping',
            ],
            'errors' => [
                'type' => 'callable',
                'nullable' => true,
                'default' => null,
                'description' => 'Статический метод «Класс::метод»: (\\Throwable): ?array — превратить исключение проекта в код ошибки {error, message, status, field}',
            ],
            'idempotency' => [
                'type' => 'mixed',
                'nullable' => true,
                'default' => null,
                'description' => 'Имя класса IdempotencyStore или статический метод «Класс::метод», возвращающий его. По умолчанию — хранилище в памяти запроса',
            ],
            'session' => [
                'type' => 'bool',
                'default' => false,
                'description' => 'Переключить session.save_path на var/sessions проекта (системный temp в контейнере бывает только для чтения)',
            ],
            'layout' => [
                'type' => 'string',
                'nullable' => true,
                'default' => null,
                'description' => 'Макет Plates для песочницы (например components::layout/page). Без него страница — самостоятельный HTML',
            ],
            'openrpc' => [
                'type' => 'string',
                'default' => '/rpc.json',
                'description' => 'Адрес документа OpenRPC для генераторов клиентов; пустая строка — не регистрировать маршрут',
            ],
            'openrpc_names' => [
                'type' => 'string',
                'default' => 'dotted',
                'enum' => ['dotted', 'flat'],
                'description' => 'Имена методов в OpenRPC: dotted (`app.info`) или flat (`app_info`) — flat нужен генераторам, которые подставляют имя в код; сервер принимает оба',
            ],
            'openrpc_url' => [
                'type' => 'string',
                'default' => '',
                'description' => 'Абсолютный адрес входа в документе OpenRPC; пусто — собрать из запроса (за прокси задайте явно)',
            ],
            'title' => [
                'type' => 'string',
                'default' => 'JSON-RPC',
                'description' => 'Заголовок песочницы, если в спецификации нет title',
            ],
            'realm' => [
                'type' => 'string',
                'default' => 'bolt',
                'description' => 'realm в заголовке WWW-Authenticate при 401',
            ],
        ];
    }
};
