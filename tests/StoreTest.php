<?php

declare(strict_types=1);

namespace BoltRpc\Tests;

use BoltRpc\IdempotencyStore;
use BoltRpc\MemoryIdempotencyStore;
use BoltRpc\PdoIdempotencyStore;
use PHPUnit\Framework\TestCase;

/**
 * Хранилища ключей идемпотентности.
 *
 * `MemoryIdempotencyStore` живёт один запрос — это его смысл, а не дефект:
 * так повтор внутри батча не создаёт вторую запись, а между запросами нужен
 * `PdoIdempotencyStore`.
 */
final class StoreTest extends TestCase
{
    public function testMemoryStoreRemembersTheFirstAnswer(): void
    {
        $store = new MemoryIdempotencyStore();

        self::assertNull($store->find('u-1', 'k-1'));

        $store->remember('u-1', 'k-1', 'orders.add', ['id' => 7]);
        $store->remember('u-1', 'k-1', 'orders.add', ['id' => 8]);

        $row = $store->find('u-1', 'k-1');

        self::assertSame('orders.add', $row['method']);
        self::assertSame(['id' => 7], $row['result']);
    }

    public function testMemoryStoreSeparatesUsersAndKeys(): void
    {
        $store = new MemoryIdempotencyStore();
        $store->remember('u-1', 'k-1', 'orders.add', ['id' => 1]);

        self::assertNull($store->find('u-2', 'k-1'));
        self::assertNull($store->find('u-1', 'k-2'));
    }

    public function testPdoStoreSurvivesTheObject(): void
    {
        $pdo = $this->sqlite();

        if ($pdo === null) {
            self::markTestSkipped('Нужен драйвер PDO sqlite: php -m | grep pdo_sqlite');
        }

        $first = new PdoIdempotencyStore($pdo);
        $first->remember('u-1', 'k-1', 'orders.add', ['id' => 7]);

        // Новый объект поверх того же соединения — как новый запрос.
        $second = new PdoIdempotencyStore($pdo);
        $row = $second->find('u-1', 'k-1');

        self::assertSame('orders.add', $row['method']);
        self::assertSame(['id' => 7], $row['result']);
    }

    public function testPdoStoreKeepsTheFirstAnswerOnDuplicate(): void
    {
        $pdo = $this->sqlite();

        if ($pdo === null) {
            self::markTestSkipped('Нужен драйвер PDO sqlite: php -m | grep pdo_sqlite');
        }

        $store = new PdoIdempotencyStore($pdo);
        $store->remember('u-1', 'k-1', 'orders.add', ['id' => 7]);
        $store->remember('u-1', 'k-1', 'orders.add', ['id' => 8]);

        $row = $store->find('u-1', 'k-1');

        self::assertSame(['id' => 7], $row['result']);
    }

    public function testPdoStoreRejectsAnUnsafeTableName(): void
    {
        $pdo = $this->sqlite();

        if ($pdo === null) {
            self::markTestSkipped('Нужен драйвер PDO sqlite: php -m | grep pdo_sqlite');
        }

        $this->expectException(\InvalidArgumentException::class);

        new PdoIdempotencyStore($pdo, 'rpc; drop table users');
    }

    public function testStoreInterfaceIsSatisfied(): void
    {
        self::assertInstanceOf(IdempotencyStore::class, new MemoryIdempotencyStore());
    }

    private function sqlite(): ?\PDO
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            return null;
        }

        return new \PDO('sqlite::memory:');
    }
}
