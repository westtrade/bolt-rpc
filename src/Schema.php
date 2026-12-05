<?php

declare(strict_types=1);

namespace BoltRpc;

/**
 * Проверка параметров по JSON Schema.
 *
 * Поддерживается подмножество, которого хватает контракту: типы, объекты с
 * `properties`/`required`/`additionalProperties`, массивы с `items`,
 * числа с границами, строки с длиной и `pattern`, `enum`. Всё остальное в
 * схеме (`title`, `description`, `examples`, `default`) — для человека и
 * песочницы, проверка их не замечает.
 *
 * Своя реализация, а не библиотека: нужна одна функция без зависимостей и
 * без сюрпризов в сообщениях об ошибках — их читают и человек, и скрипт.
 *
 * Возвращается первая ошибка, а не список: клиенту всё равно нужно
 * исправить одно поле, а порядок проверки предсказуем — сверху вниз по
 * схеме.
 */
final class Schema
{
	/**
	 * Проверить значение.
	 *
	 * @param array<string,mixed> $schema
	 * @return array{path: string, message: string}|null ошибка или null
	 */
	public static function check(array $schema, mixed $value, string $path = 'params'): ?array
	{
		$type = (string) ($schema['type'] ?? '');
		$title = (string) ($schema['title'] ?? $path);

		if ($type !== '' && !self::isType($type, $value)) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '»: ожидалось ' . self::typeName($type)];
		}

		if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '»: допустимо ' . implode(', ', array_map(
				static fn (mixed $item): string => is_scalar($item) ? (string) $item : gettype($item),
				$schema['enum'],
			))];
		}

		if (is_string($value)) {
			$error = self::checkString($schema, $value, $path, $title);

			if ($error !== null) {
				return $error;
			}
		}

		if (is_int($value) || is_float($value)) {
			$error = self::checkNumber($schema, (float) $value, $path, $title);

			if ($error !== null) {
				return $error;
			}
		}

		if (is_array($value)) {
			return array_is_list($value) && $value !== []
				? self::checkList($schema, $value, $path)
				: self::checkObject($schema, $value, $path);
		}

		return null;
	}

	/**
	 * Тип значения.
	 *
	 * `[]` из JSON — это и объект, и массив; пустой массив принимаем за
	 * объект без полей, иначе `params: []` от почти любого клиента падал бы.
	 *
	 * @param mixed $value
	 */
	private static function isType(string $type, mixed $value): bool
	{
		return match ($type) {
			'object' => is_array($value) && ($value === [] || !array_is_list($value)),
			'array' => is_array($value) && array_is_list($value),
			'string' => is_string($value),
			'number' => is_int($value) || is_float($value),
			'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
			'boolean' => is_bool($value),
			'null' => $value === null,
			default => true,
		};
	}

	private static function typeName(string $type): string
	{
		return match ($type) {
			'object' => 'объект',
			'array' => 'массив',
			'string' => 'строка',
			'number' => 'число',
			'integer' => 'целое число',
			'boolean' => 'да/нет',
			'null' => 'пусто',
			default => $type,
		};
	}

	/**
	 * @param array<string,mixed> $schema
	 * @return array{path: string, message: string}|null
	 */
	private static function checkString(array $schema, string $value, string $path, string $title): ?array
	{
		if (isset($schema['minLength']) && mb_strlen($value) < (int) $schema['minLength']) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '» короче ' . (int) $schema['minLength'] . ' символов'];
		}

		if (isset($schema['maxLength']) && mb_strlen($value) > (int) $schema['maxLength']) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '» длиннее ' . (int) $schema['maxLength'] . ' символов'];
		}

		if (isset($schema['pattern'])) {
			$pattern = '#' . str_replace('#', '\#', (string) $schema['pattern']) . '#u';

			if (@preg_match($pattern, $value) !== 1) {
				return ['path' => $path, 'message' => 'Поле «' . $title . '» не подходит по формату'];
			}
		}

		return null;
	}

	/**
	 * @param array<string,mixed> $schema
	 * @return array{path: string, message: string}|null
	 */
	private static function checkNumber(array $schema, float $value, string $path, string $title): ?array
	{
		if (isset($schema['minimum']) && $value < (float) $schema['minimum']) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '» меньше ' . self::num((float) $schema['minimum'])];
		}

		if (isset($schema['maximum']) && $value > (float) $schema['maximum']) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '» больше ' . self::num((float) $schema['maximum'])];
		}

		if (isset($schema['exclusiveMinimum']) && $value <= (float) $schema['exclusiveMinimum']) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '» должно быть больше ' . self::num((float) $schema['exclusiveMinimum'])];
		}

		if (isset($schema['exclusiveMaximum']) && $value >= (float) $schema['exclusiveMaximum']) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '» должно быть меньше ' . self::num((float) $schema['exclusiveMaximum'])];
		}

		return null;
	}

	/**
	 * @param array<string,mixed> $schema
	 * @param array<int,mixed> $value
	 * @return array{path: string, message: string}|null
	 */
	private static function checkList(array $schema, array $value, string $path): ?array
	{
		$title = (string) ($schema['title'] ?? $path);

		if (isset($schema['minItems']) && count($value) < (int) $schema['minItems']) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '»: нужно хотя бы ' . (int) $schema['minItems']];
		}

		if (isset($schema['maxItems']) && count($value) > (int) $schema['maxItems']) {
			return ['path' => $path, 'message' => 'Поле «' . $title . '»: не больше ' . (int) $schema['maxItems']];
		}

		$items = $schema['items'] ?? null;

		if (is_array($items)) {
			foreach ($value as $index => $item) {
				$error = self::check($items, $item, $path . '.' . $index);

				if ($error !== null) {
					return $error;
				}
			}
		}

		return null;
	}

	/**
	 * @param array<string,mixed> $schema
	 * @param array<string,mixed> $value
	 * @return array{path: string, message: string}|null
	 */
	private static function checkObject(array $schema, array $value, string $path): ?array
	{
		$properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
		$required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

		foreach ($required as $key) {
			$key = (string) $key;

			if (!array_key_exists($key, $value)) {
				$label = (string) ($properties[$key]['title'] ?? $key);

				return ['path' => $path . '.' . $key, 'message' => 'Поле «' . $label . '» обязательно'];
			}
		}

		foreach ($value as $key => $item) {
			$key = (string) $key;

			if (!isset($properties[$key])) {
				if (($schema['additionalProperties'] ?? true) === false) {
					return ['path' => $path . '.' . $key, 'message' => 'Поле «' . $key . '» не описано в контракте'];
				}

				continue;
			}

			$error = self::check($properties[$key], $item, $path . '.' . $key);

			if ($error !== null) {
				return $error;
			}
		}

		return null;
	}

	/** Число без хвоста «.0». */
	private static function num(float $value): string
	{
		return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
	}
}
