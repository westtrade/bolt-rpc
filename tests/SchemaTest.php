<?php

declare(strict_types=1);

namespace BoltRpc\Tests;

use BoltRpc\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Проверка параметров по схеме.
 *
 * Проверяется то, чем пользуется контракт: обязательные поля, типы, границы,
 * `enum`, `pattern`, вложенные списки и запрет лишних полей. Сообщения об
 * ошибках читает человек в песочнице, поэтому проверяется и текст.
 */
final class SchemaTest extends TestCase
{
    public function testValidValueGivesNoError(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['title'],
            'properties' => ['title' => ['type' => 'string', 'minLength' => 2]],
        ];

        self::assertNull(Schema::check($schema, ['title' => 'Ок']));
    }

    public function testMissingRequiredFieldNamesTheField(): void
    {
        $schema = [
            'type' => 'object',
            'required' => ['grams'],
            'properties' => ['grams' => ['type' => 'integer', 'title' => 'Граммы']],
        ];

        $error = Schema::check($schema, []);

        self::assertNotNull($error);
        self::assertSame('params.grams', $error['path']);
        self::assertStringContainsString('Граммы', $error['message']);
        self::assertStringContainsString('обязательно', $error['message']);
    }

    public function testWrongTypeIsReportedInRussian(): void
    {
        $error = Schema::check(['type' => 'integer', 'title' => 'Граммы'], '12');

        self::assertNotNull($error);
        self::assertSame('Поле «Граммы»: ожидалось целое число', $error['message']);
    }

    public function testEnumListsAllowedValues(): void
    {
        $error = Schema::check(['type' => 'string', 'enum' => ['a', 'b']], 'c', 'params.kind');

        self::assertNotNull($error);
        self::assertSame('params.kind', $error['path']);
        self::assertStringContainsString('a, b', $error['message']);
    }

    public function testStringLengthAndPattern(): void
    {
        self::assertNotNull(Schema::check(['type' => 'string', 'minLength' => 3], 'ab'));
        self::assertNotNull(Schema::check(['type' => 'string', 'maxLength' => 3], 'abcd'));
        self::assertNotNull(Schema::check(['type' => 'string', 'pattern' => '^\d{4}$'], '12a4'));
        self::assertNull(Schema::check(['type' => 'string', 'pattern' => '^\d{4}$'], '1234'));
    }

    public function testNumberBounds(): void
    {
        self::assertNotNull(Schema::check(['type' => 'number', 'minimum' => 1], 0.5));
        self::assertNotNull(Schema::check(['type' => 'number', 'maximum' => 10], 11));
        self::assertNotNull(Schema::check(['type' => 'number', 'exclusiveMinimum' => 0], 0));
        self::assertNull(Schema::check(['type' => 'number', 'exclusiveMinimum' => 0], 0.1));
    }

    public function testListItemsAreCheckedByIndex(): void
    {
        $schema = [
            'type' => 'array',
            'items' => ['type' => 'integer', 'title' => 'Граммы'],
        ];

        $error = Schema::check($schema, [1, 'два'], 'params.products');

        self::assertNotNull($error);
        self::assertSame('params.products.1', $error['path']);
    }

    public function testUnknownFieldIsRejectedWhenAdditionalPropertiesIsFalse(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['title' => ['type' => 'string']],
            'additionalProperties' => false,
        ];

        $error = Schema::check($schema, ['title' => 'ок', 'лишнее' => 1]);

        self::assertNotNull($error);
        self::assertSame('params.лишнее', $error['path']);
        self::assertStringContainsString('не описано в контракте', $error['message']);
    }

    public function testEmptyArrayCountsAsEmptyObject(): void
    {
        // `params: []` присылают почти все клиенты, когда параметров нет.
        self::assertNull(Schema::check(['type' => 'object'], []));
    }

    public function testEmptyListStaysAList(): void
    {
        // А вот пустой список там, где ждут массив, — это массив.
        self::assertNull(Schema::check(['type' => 'array'], []));
    }
}
