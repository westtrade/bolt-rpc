<?php

declare(strict_types=1);

namespace BoltRpc;

use Bolt\Core\Application;
use Bolt\Core\Runtime;

/**
 * Настройки бандла, собранные из `configSchema()` и конфига проекта.
 *
 * Всё, что движку нужно знать о проекте, приходит отсюда: где спецификация,
 * где обработчики, как проверить доступ, куда складывать ключи
 * идемпотентности. Дефолты объявлены в `bundle.php`, поэтому проект пишет
 * только отличия.
 *
 * Пути трактуются одинаково: если значение существует как путь от текущего
 * каталога — берётся как есть (так работает абсолютный путь), иначе
 * считается от корня приложения. Поэтому `/public/rpc.yaml` — это файл в
 * проекте, а `/srv/spec.yaml` — файл в `/srv`.
 */
final class Config
{
    /** Имя бандла: по нему настройки находятся в реестре. */
    public const BUNDLE = 'rpc';

    /**
     * @param array<string,mixed> $values
     */
    public function __construct(
        private readonly array $values,
        private readonly string $root,
    ) {
    }

    /** Настройки текущего приложения. */
    public static function current(): self
    {
        try {
            $app = Runtime::app();
        } catch (\Throwable $error) {
            throw RpcError::broken(
                'rpc_not_booted',
                'Приложение Bolt не загружено: Endpoint::run() и песочницу можно звать только после '
                . 'Application::boot() или Application::bootFromEntry() (второй нужен, если конфиг проекта '
                . 'описан прямо в public/index.php) — ' . $error->getMessage(),
            );
        }

        return self::fromApplication($app);
    }

    public static function fromApplication(Application $app): self
    {
        $bundles = $app->bundles();

        if (!$bundles->has(self::BUNDLE)) {
            throw RpcError::broken(
                'rpc_config_missing',
                'Бандл "rpc" не объявлен в config.php — добавьте "../bundles/bolt-rpc" (или "composer://bsti/bolt-rpc") в список bundles',
            );
        }

        return new self($bundles->get(self::BUNDLE)->configValues(), $app->basePath());
    }

    /** Корень приложения: от него считаются относительные пути. */
    public function root(): string
    {
        return $this->root;
    }

    public function value(string $key, mixed $default = null): mixed
    {
        $value = $this->values[$key] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }

    /** Абсолютный путь к спецификации. */
    public function specPath(): string
    {
        return $this->path((string) $this->value('spec', '/public/rpc.yaml'));
    }

    /** Адрес входа: показывается в песочнице, уходит в curl-пример. */
    public function endpoint(): string
    {
        return (string) $this->value('endpoint', '/rpc.php');
    }

    /** Каталог обработчиков: от него считается `handler` вида `Day.php#addRow`. */
    public function handlerDir(): string
    {
        return $this->path((string) $this->value('handler_dir', 'app/rpc'));
    }

    /** Namespace обработчиков, всегда с хвостовым `\` (или пустой). */
    public function handlerNamespace(): string
    {
        $namespace = trim((string) $this->value('handler_namespace', 'App\\Rpc'), '\\');

        return $namespace === '' ? '' : $namespace . '\\';
    }

    /** Доступ: `fn(?string $token): ?string`. `null` — проверка не настроена. */
    public function auth(): ?callable
    {
        return $this->callable('auth');
    }

    /** Данные пользователя для `system.ping`: `fn(string $userId): array`. */
    public function user(): ?callable
    {
        return $this->callable('user');
    }

    /**
     * Хранилище ключей идемпотентности. По умолчанию — в памяти запроса.
     *
     * Память запроса означает ровно это: повтор с тем же ключом в другом
     * запросе создаст запись заново. Для идемпотентности между запросами
     * задайте класс или статический метод, возвращающий `PdoIdempotencyStore`.
     */
    public function store(): IdempotencyStore
    {
        $value = $this->values['idempotency'] ?? null;

        if ($value === null || $value === '') {
            return new MemoryIdempotencyStore();
        }

        if ($value instanceof IdempotencyStore) {
            return $value;
        }

        if (is_string($value) && class_exists($value) && is_subclass_of($value, IdempotencyStore::class)) {
            return new $value();
        }

        if (is_callable($value)) {
            $store = $value();

            if ($store instanceof IdempotencyStore) {
                return $store;
            }

            throw RpcError::broken(
                'rpc_config_invalid',
                sprintf('config["rpc"]["idempotency"]: метод вернул %s, а нужен объект, реализующий %s', get_debug_type($store), IdempotencyStore::class),
            );
        }

        // Настроенное хранилище, которое не нашлось, — ошибка, а не повод
        // молча перейти на память: иначе защита от повторов тихо исчезает.
        throw RpcError::broken(
            'rpc_config_invalid',
            sprintf(
                'config["rpc"]["idempotency"] = "%s" — это не класс IdempotencyStore и не вызываемый статический метод. Класс должен быть доступен автозагрузке проекта (composer) или задан как "Класс::метод"',
                is_scalar($value) ? (string) $value : get_debug_type($value),
            ),
        );
    }

    /** Переключать ли `session.save_path` на `var/sessions` проекта. */
    public function session(): bool
    {
        return (bool) $this->value('session', false);
    }

    /** Макет Plates для песочницы; `null` — страница рисует себя целиком. */
    /**
     * Адрес документа OpenRPC; `null` — маршрут выключен пустой строкой.
     *
     * Отдельный метод, а не `value()`: пустая строка здесь значит «не
     * регистрировать маршрут», а `value()` считает пустую строку отсутствием
     * значения и вернула бы адрес по умолчанию.
     */
    public function openrpc(): ?string
    {
        $value = $this->values['openrpc'] ?? null;

        if ($value === null) {
            return '/rpc.json';
        }

        $path = trim((string) $value);

        return $path === '' ? null : $path;
    }

    /**
     * Какие имена методов класть в документ OpenRPC.
     *
     * `dotted` (по умолчанию) — как в спеке: `app.info`. Так пишут в JSON-RPC,
     * и так имя совпадает с тем, что видит сервер.
     *
     * `flat` — `app_info`: точка недопустима в идентификаторе почти любого
     * языка, и генераторы, которые подставляют имя метода в код напрямую
     * (`@open-rpc/generator` для TypeScript выдаёт `public app.info = …`),
     * без этого выдают невалидный код. Сервер принимает оба имени.
     */
    public function openrpcNames(): string
    {
        $value = strtolower(trim((string) $this->value('openrpc_names', 'dotted')));

        return $value === 'flat' ? 'flat' : 'dotted';
    }

    public function layout(): ?string
    {
        $layout = trim((string) $this->value('layout', ''));

        return $layout === '' ? null : $layout;
    }

    public function title(): string
    {
        return (string) $this->value('title', 'JSON-RPC');
    }

    /** realm в `WWW-Authenticate` при 401. */
    public function realm(): string
    {
        return (string) $this->value('realm', 'bolt');
    }

    /**
     * Значение-вызываемое: строка `Класс::метод` или замыкание.
     *
     * Замыкание сюда может прийти только при ручной сборке `Config`: конфиг
     * бандла (`[путь, meta]`) хранит исключительно скаляры, поэтому в
     * `config.php` пишут строкой — `'App\\Rpc\\Auth::check'`. Строка, которую
     * нельзя вызвать, — ошибка настройки, а не «проверка не задана»: иначе
     * опечатка в имени класса молча открывала бы доступ.
     */
    private function callable(string $key): ?callable
    {
        $value = $this->values[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (is_callable($value)) {
            return $value;
        }

        throw RpcError::broken(
            'rpc_config_invalid',
            sprintf(
                'config["rpc"]["%s"] = "%s" не вызывается. В конфиге бандла допустимы только строки, поэтому задайте публичный статический метод: "App\\Rpc\\Auth::check"',
                $key,
                is_scalar($value) ? (string) $value : get_debug_type($value),
            ),
        );
    }

    /**
     * Путь: существующий — как есть, иначе от корня приложения.
     *
     * Проверка на существование идёт первой: так абсолютный путь к
     * спецификации работает без отдельного синтаксиса, а `/public/rpc.yaml`
     * остаётся путём внутри проекта.
     */
    private function path(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return $this->root;
        }

        if (is_file($value) || is_dir($value)) {
            return $value;
        }

        return rtrim($this->root, '/\\') . '/' . ltrim($value, '/\\');
    }
}
