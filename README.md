# bolt-rpc — JSON-RPC 2.0 из спецификации

Общий бандл Bolt: движок JSON-RPC (разбор запроса, проверка параметров,
идемпотентность, ответ) живёт здесь, а методы — в проекте. Контракт лежит в
спецификации (YAML или JSON): список методов, их описания и JSON Schema
параметров. Из той же спецификации рисуется песочница `/rpc-console`.

Бандл вырос из `calorimetr/bundles/rpc`; тот остался в проекте как есть.

## Что даёт

| | |
|---|---|
| вход | `POST /rpc.php` (адрес настраивается) |
| контракт | `public/rpc.yaml` или `public/rpc.json` |
| обработчики | статические методы в каталоге `app/rpc`, находятся по `handler` |
| проверка параметров | JSON Schema до вызова обработчика, с русскими текстами |
| ошибки | конверт `{jsonrpc, id, error:{code, message, data:{error, status, field}}}` |
| идемпотентность | `idempotency_key` у методов с `write: true` |
| песочница | `/rpc-console`: список методов, форма по схеме, живой вызов, скачивание спецификации |
| OpenRPC | `/rpc.json`: документ для генераторов клиентов |

Без Tailwind, Alpine и сборки: страница песочницы приносит свои стили и скрипт.

## Установка

Бандл кладут рядом с проектом (как `../bundles/bolt-rpc`) и объявляют в
`config.php`. Composer-установка не обязательна: `boot()` подключает классы
сам.

```php
// config.php
return [
    'bundles' => [
        [
            '../bundles/bolt-rpc',
            [
                'spec' => '/public/rpc.yaml',
                'handler_dir' => 'app/rpc',
                'handler_namespace' => 'Demo\\Rpc',
            ],
        ],
    ],
];
```

```php
// public/rpc.php — фронт-контроллер
require dirname(__DIR__) . '/vendor/autoload.php';

if (!Bolt\Core\Runtime::has()) {
    Bolt\Core\Application::bootFromEntry(dirname(__DIR__));
}

BoltRpc\Endpoint::run();
```

Почему `bootFromEntry()`, а не `boot()`: `boot()` ищет `config.php`, а проект
может держать конфиг прямо в `public/index.php` (так делает полигон) — тогда
`boot()` поднимет приложение без бандлов, и запрос получит `rpc_config_missing`.
`bootFromEntry()` подгружает точку входа ради конфига и запрос не обрабатывает.
Проверка `Runtime::has()` нужна на второй случай: если `rpc.php` вызвали изнутри
уже поднятого приложения (`Kernel::endpointFile()`), повторный boot не нужен.

Можно и через composer: `"repositories": [{"type": "path", "url": "../bundles/bolt-rpc"}]`,
`composer require bsti/bolt-rpc`, затем `'composer://bsti/bolt-rpc'` в `bundles`.
Если бандла нет на диске — берите прямо из репозитория:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/westtrade/bolt-rpc" }
    ],
    "require": { "bsti/bolt-rpc": "^1.0" }
}
```
Так делают проекты, у которых `vendor/` уже собирается composer-ом: зависимости
бандла (`symfony/yaml`) приезжают в проект сами.

**YAML — из коробки.** `symfony/yaml` объявлен зависимостью пакета. При
подключении каталогом (без composer) `boot()` подхватывает собственный
`vendor/autoload.php` бандла, если он есть. Спецификацию можно писать и в
`.json` — тот же формат, только без комментариев и многострочных строк.

## Спецификация

```yaml
version: '1'
title: Демо API
description: Проверка общего бандла
endpoint: /rpc.php
methods:
  demo.add:
    title: Сложить
    description: Пишущий метод с проверкой параметров
    write: true
    examples:
      - {title: Раз, count: 3}
    params:
      type: object
      required: [title]
      additionalProperties: false
      properties:
        title:
          type: string
          title: Название
          minLength: 2
        count:
          type: integer
          title: Сколько
          minimum: 1
        idempotency_key:
          type: string
    handler: Demo.php#add
```

Что читает движок:

| Ключ метода | Что делает |
|---|---|
| `handler` | `Demo.php#add` (файл в `handler_dir`) или `\Demo\Rpc\Demo::add` (класс как есть) |
| `params` | JSON Schema параметров: `type`, `required`, `properties`, `enum`, `minLength`, `maxLength`, `pattern`, `minimum`, `maximum`, `minItems`, `maxItems`, `items`, `additionalProperties: false` |
| `write` | `true` — метод меняет данные; только тогда работает `idempotency_key` |
| `public` | `true` — метод публичный: доступ не проверяется, `auth` проекта не зовётся, обработчик получает `"#guest#"` |
| `title` / `description` | подписи в песочнице |
| `examples` | примеры для кнопки «подставить» |

Встроенные методы подмешиваются всегда: `system.ping` (версия, пользователь,
время) и `system.methods` (вся спецификация). Свои методы с теми же именами
главнее встроенных.

## Обработчики

Обработчик — публичный статический метод, принимающий параметры и id
пользователя:

```php
// app/rpc/Demo.php
namespace Demo\Rpc;

final class Demo
{
    public static function add(array $params, string $userId): array
    {
        return ['title' => $params['title'], 'count' => $params['count'] ?? 1];
    }
}
```

Возвращать нужно массив — он станет `result`. Исключение превращается в ошибку:
`RpcError` со своим кодом, любое другое — `-32603` / `unknown_error` / 500.

Файл подключается по требованию: класс не обязан быть в composer-автозагрузке.
Класс в форме `\Другой\Пакет\Класс::метод` тоже работает — файл ищется по
короткому имени в `handler_dir`.

## Доступ

```php
// app/rpc/Auth.php
namespace Demo\Rpc;

final class Auth
{
    public static function check(?string $token): ?string
    {
        return $token === getenv('DEMO_TOKEN') ? 'u-1' : null;
    }

    public static function user(string $userId): array
    {
        return ['id' => $userId, 'name' => 'Демо'];
    }
}
```

```php
'auth' => 'Demo\\Rpc\\Auth::check',
'user' => 'Demo\\Rpc\\Auth::user',
```

**В конфиге бандла допустимы только строки.** Метаданные бандла (`[путь, [...]]`)
хранят исключительно скаляры, поэтому замыкание сюда не положить — задавайте
публичный статический метод строкой `Класс::метод`. Строка, которую нельзя
вызвать, — ошибка `rpc_config_invalid`, а не «проверка не задана»: иначе
опечатка в имени класса молча открывала бы API.

Без `auth` запросы принимаются анонимно, а в лог уходит предупреждение
`[rpc] auth не настроен: …` — так можно только в разработке.

Токен берётся из `Authorization: Bearer <token>`, `X-Api-Token` или
`REDIRECT_HTTP_AUTHORIZATION`.

Доступ проверяется на каждом вызове, а не на запрос в целом: отказ — ответу
своего вызова (`-32000`, `data.error = unauthorized`). Батч с плохим токеном
получает список отказов по каждому элементу, а не один ранний 401; HTTP 401
с `WWW-Authenticate: Bearer realm="<realm>"` — только когда отказаны все
ответы запроса и исполнить нечего. Функция авторизации в батче зовётся один
раз: результат запоминается по токену на время запроса.

### Публичные методы

У метода в спецификации есть флаг `public`. У метода с `"public": true`
доступа нет: движок **не зовёт `auth`** и передаёт обработчику строку
`"#guest#"`. Токен в запросе при этом может быть любым — включая его
отсутствие; на публичный метод он не влияет.

```yaml
methods:
  catalog.list:
    public: true
    handler: Catalog.php#list
```

`"#guest#"` — это значение по умолчанию, его можно использовать и внутри
`auth`, если ты хочешь «с токеном — всё равно гость»:

```php
public static function check(?string $token): ?string
{
    // публичные методы сюда не доходят — auth их не зовёт;
    // эта ветка сработает, если ты решил пускать гостей и через токен
    return trim((string) $token) === '' || $token === Server::GUEST ? Server::GUEST : self::lookup($token);
}
```

`Server::GUEST === '#guest#'` — та же строка, что в спеке: сравнивай с
константой, а не набивай её вручную.

Гость — внутренняя конвенция движка, и его id наружу не отдаётся: если
ответ публичного метода содержит `user` со значением `"#guest#"`, поле
убирается. Обработчику `"#guest#"` передаётся — но это ключ для твоих нужд
(счётчики, логи), а не данные для клиента.

Публичность — свойство метода, а не проекта: в одном API могут быть закрытые
методы (нужен токен) и публичные (`catalog.list`). Встроенные `system.ping`
и `system.methods` — всегда закрытые: флаг `public` в них не подмешивается.

Пара `public` + `write` не запрещается — открытый изменяющий метод бывает
легитимен (регистрация без входа) — но движок предупреждает о такой паре в
`bolt check` и логе: пара может быть случайной.

## Уведомления

Вызов без поля `id` — уведомление (спецификация 4.1): он исполняется, но
ответа не получает. Ошибка уведомления не кому вернуть, поэтому уходит в лог:
`[rpc] уведомление "…" завершилось ошибкой: …`. Батч из одних уведомлений не
отвечает ничего — пустого массива сервер не отдаёт (спецификация 6), HTTP-код
204 и пустое тело. `"id": null` — не уведомление: поле есть, ответ будет.

## Батч

Тело — массив вызовов; ответ — список в том же порядке, по одному ответу на
каждый вызов (клиент сопоставляет по `id`). Элементы-не-объекты получают
`-32600`, остальные вызовы исполняются. Пустой массив `[]` — ошибка: по
спецификации батч обязан содержать хотя бы один элемент. `{}` и `[]` — разные
запросы: объект без `method` и пустой батч.

## Поле jsonrpc

`jsonrpc` обязан быть ровно строкой `"2.0"`: пропущенное поле, число или
«1.0» — ошибка формы вызова `-32600` с `id: null`. Требование то же, что к
`method` (непустая строка) и `id` (строка, число или null).

## Ошибки проекта

```php
'errors' => 'Demo\\Rpc\\Errors::describe',
```

```php
public static function describe(\Throwable $error): ?array
{
    return $error instanceof AppError
        ? ['error' => $error->errorCode, 'message' => $error->getMessage(), 'status' => 502, 'field' => 'title']
        : null; // null — пусть движок отдаст unknown_error
}
```

## Идемпотентность

Метод с `write: true` и параметром `idempotency_key` запоминает ответ: повтор с
тем же ключом не вызывает обработчик второй раз, а возвращает прежний результат
с пометкой `"idempotent": true`. Тот же ключ с другим методом — `409`
`rpc_idempotency_conflict`.

По умолчанию хранилище живёт в памяти запроса: повтор внутри батча защищён, а
следующий HTTP-запрос — уже нет. Для настоящей идемпотентности задайте
хранилище:

```php
'idempotency' => 'Demo\\Rpc\\Store::make',
```

```php
namespace Demo\Rpc;

use Bolt\Core\Runtime;
use BoltRpc\PdoIdempotencyStore;

final class Store
{
    public static function make(): PdoIdempotencyStore
    {
        return new PdoIdempotencyStore(Runtime::app()->pdo());
    }
}
```

`PdoIdempotencyStore` сам создаёт таблицу (`CREATE TABLE IF NOT EXISTS`), работает
на MySQL, MariaDB, SQLite и PostgreSQL и первым ответом выигрывает при гонке:
вставка дубликата гасится, а не перезаписывает запись.

## Песочница

`/rpc-console` — страница, собранная из спецификации: методы по группам (по
префиксу до точки), форма по `params.properties` (select для `enum`, checkbox
для `boolean`, number для чисел), примеры, готовый `curl` и живой вызов через
`fetch`.

Кнопка **«Скачать спецификацию»** отдаёт `rpc-spec.json` — тот же контракт,
что читает сервер, со встроенными `system.*` и с проверкой параметров. Файл
собирается в браузере из того же JSON, что нарисовал страницу: второго запроса
нет, а исходный YAML остаётся в репозитории проекта, где его и правят.

Адрес именно `/rpc-console`, а не `/rpc`: `public/rpc.php` перехватывает `/rpc`
раньше роутера (`Kernel::endpointFile()` ищет PHP-файл в docroot), и песочница
оказалась бы недоступна в самой обычной раскладке.

Свой макет — задайте `layout`, и страница отрисуется в секцию `body`:

```php
'layout' => 'components::layout/page',
'title' => 'API проекта',
```

## OpenRPC: генерация клиентов

Спецификация бандла удобна человеку — `handler`, `write`, YAML-якоря. Для
машины есть стандарт: **OpenRPC 1.2.6**. По нему готовые инструменты делают
клиентов, типы и коллекции запросов, а не пишут их руками.

Документ живёт по адресу из `openrpc` (по умолчанию `/rpc.json`):

```bash
curl -s http://127.0.0.1:8099/rpc.json > rpc.json

npx @open-rpc/generator generate -d rpc.json -o client -t client -l typescript
npx @open-rpc/generator generate -d rpc.json -o client -t client -l rust
```

Что меняется при экспорте:

- `params` из одного объекта JSON Schema превращается в список параметров по
  имени (`paramStructure: by-name`): сервер принимает `{"title": "…"}`, а не
  список значений;
- появляется `result` — схема ответа. Без неё генератор не знает, что метод
  возвращает, и делает из ответа `any`;
- `handler` наружу не уезжает: это адрес реализации;
- `public: true` из спеки переезжает в поле `x-public: true` — генератор
  клиента знает, какой метод можно звать без токена;
- ошибки становятся ссылками на `components.errors` с теми кодами, которые
  движок действительно возвращает.

### Имена методов: `dotted` и `flat`

Точка в имени метода законна для JSON-RPC (`app.info`), но недопустима в
идентификаторе почти любого языка. Генераторы, которые подставляют имя прямо
в код, выдают невалидное (`public app.info = …` в TypeScript). Поэтому есть
`openrpc_names`:

| Значение | `name` в документе | Кому |
|---|---|---|
| `dotted` (по умолчанию) | `app.info` | документация, curl, Postman |
| `flat` | `app_info` (+ `x-rpc-name: app.info`) | кодогенерация |

Сервер принимает **оба** имени: `app_info` уходит в тот же обработчик, что
`app.info`. Точное имя всегда главнее алиаса, а выдуманные имена по-прежнему
получают `-32601`. В режиме `dotted` у методов с точкой есть подсказка
`x-client-name: app_info` — для генераторов, которые её понимают.

### Что документ делает за вас

Две вещи, на которых спотыкается `@open-rpc/generator` (проверено на 2.1.1),
документ исправляет сам:

- **примеры без `result` не экспортируются.** `ExamplePairing` требует и
  параметры, и результат; генератор падает на половинчатом примере ещё до
  разбора документа. В песочнице такие примеры остаются;
- **русские `title` не попадают в `title` схемы.** Генераторы берут его как
  имя типа, а `lodash.deburr` вычищает кириллицу — падение на пустом имени.
  Русская подпись переезжает в `description` (её видно человеку), а имя типа
  собирается из пути: метод `app.info`, поле `counts` → `AppInfoResultCounts`.
  Латинский `title` автора остаётся как есть.

Документ проходит мета-схему OpenRPC 1.14.9 без ошибок — она же проверяет
`x-`поля.

## Настройки целиком

| Ключ | По умолчанию | Что это |
|---|---|---|
| `spec` | `/public/rpc.yaml` | путь к спецификации от корня приложения |
| `endpoint` | `/rpc.php` | адрес входа (для песочницы и curl) |
| `handler_dir` | `app/rpc` | каталог обработчиков |
| `handler_namespace` | `App\Rpc` | namespace для формы `файл#метод` |
| `auth` | `null` | `Класс::метод`: `(?string $token): ?string` |
| `user` | `null` | `Класс::метод`: `(string $userId): array` |
| `errors` | `null` | `Класс::метод`: `(\Throwable): ?array` |
| `idempotency` | память | класс `IdempotencyStore` или `Класс::метод`, возвращающий его |
| `session` | `false` | переключить `session.save_path` на `var/sessions` проекта |
| `layout` | `null` | макет Plates для песочницы |
| `title` | `JSON-RPC` | заголовок, если в спецификации нет `title` |
| `realm` | `bolt` | realm в `WWW-Authenticate` |
| `openrpc` | `/rpc.json` | адрес документа OpenRPC; пустая строка — не регистрировать |
| `openrpc_names` | `dotted` | `dotted` (`app.info`) или `flat` (`app_info`) |
| `openrpc_url` | пусто | абсолютный адрес входа в документе; пусто — собрать из запроса |

## Коды ошибок

| Код | HTTP | Когда |
|---|---|---|
| `-32700` | 200 | тело не JSON |
| `-32600` | 200 | не объект, пустой батч, нет `method`, `jsonrpc` ≠ `"2.0"`, `method` не строка, `id` не строка/число/null |
| `-32601` | 200 | метода нет в спецификации |
| `-32602` | 200 | параметры не прошли схему (`data.field` — виновное поле) |
| `-32000` | 200/401/409 | `RpcError` проекта: `unauthorized`, `rpc_idempotency_conflict`, `rpc_params_invalid` |
| `-32603` | 200 | любое другое исключение обработчика |
| — | 204 | отвечать нечем: батч из одних уведомлений |
| — | 401 | доступа нет у всех вызовов запроса |
| — | 405 | не POST |
| — | 413 | тело больше 1 МБ |

## Проверки

```bash
composer install            # phpunit и symfony/yaml
vendor/bin/phpunit          # 84 тестов
```

Тесты движка поднимают настоящее приложение Bolt во временном каталоге; тесты
PDO-хранилища пропускаются, если в PHP нет драйвера sqlite.

Живая проверка на проекте:

```bash
vendor/bin/bolt check
vendor/bin/bolt render /rpc-console --strict
curl -s -X POST http://127.0.0.1:8099/rpc.php \
     -H 'Content-Type: application/json' \
     -d '{"jsonrpc":"2.0","id":1,"method":"system.ping"}'
```

## Лицензия

MIT — см. `LICENSE`. Берите, форкайте, присылайте правки.
