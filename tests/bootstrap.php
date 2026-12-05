<?php

declare(strict_types=1);

/**
 * Загрузка для тестов бандла.
 *
 * Пакет не требует composer-установки в проекте: его классы подключаются
 * автозагрузкой (`composer install` в этом каталоге) — она же приносит
 * PHPUnit и symfony/yaml.
 *
 * Фреймворк нужен части тестов: `Config::current()` берёт настройки из
 * `Runtime`, то есть из поднятого приложения. В рабочем дереве он лежит
 * рядом (`../bolt/vendor/autoload.php`); если его нет, эти тесты пропускаются
 * (см. `ServerTest::setUp`), а проверки схемы и хранилищ идут всегда.
 */
$autoload = dirname(__DIR__) . '/vendor/autoload.php';

if (!is_file($autoload)) {
    fwrite(STDERR, "Нет vendor/autoload.php — выполните composer install в bundles/bolt-rpc\n");
    exit(1);
}

require $autoload;

$framework = dirname(__DIR__, 3) . '/bolt/vendor/autoload.php';

if (is_file($framework)) {
    require $framework;
}
