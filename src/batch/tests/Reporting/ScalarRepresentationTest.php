<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Reporting;

use ArrayObject;
use JsonSerializable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stringable;
use Yokai\Batch\Reporting\ScalarRepresentation;

final class ScalarRepresentationTest extends TestCase
{
    #[DataProvider('values')]
    public function testOf(mixed $value, string|int|float|bool|null $expected): void
    {
        self::assertSame($expected, ScalarRepresentation::of($value));
    }

    public static function values(): \Generator
    {
        yield 'null' => [null, null];
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'int' => [42, 42];
        yield 'float' => [4.2, 4.2];
        yield 'string' => ['SKU-001', 'SKU-001'];
        yield 'string with an invalid character' => ["caf\xE9", "caf\u{FFFD}"];
        yield 'string of exactly the maximum length' => [\str_repeat('a', 256), \str_repeat('a', 256)];
        yield 'long string' => [\str_repeat('a', 300), \str_repeat('a', 253) . '…'];
        yield 'long string, cut between two characters' => [
            'a' . \str_repeat('é', 200),
            'a' . \str_repeat('é', 126) . '…',
        ];
        yield 'long string, not cut in the middle of a character' => [
            \str_repeat('é', 200),
            \str_repeat('é', 126) . '…',
        ];
        yield 'array' => [
            ['sku' => 'SKU-001', 'name' => 'Café / Thé', 'price' => 1.5, 'tags' => ['a', 'b']],
            '{"sku":"SKU-001","name":"Café / Thé","price":1.5,"tags":["a","b"]}',
        ];
        yield 'array with an invalid character' => [["caf\xE9"], "[\"caf\u{FFFD}\"]"];
        yield 'array with objects and resources' => [
            ['object' => new ArrayObject(), 'nested' => [\STDOUT], 'stringable' => new StringableItem('SKU')],
            '{"object":"ArrayObject","nested":["resource (stream)"],"stringable":"SKU"}',
        ];
        yield 'long array' => [
            \array_fill(0, 500, 'abc'),
            \substr('["' . \implode('","', \array_fill(0, 500, 'abc')), 0, 1021) . '…',
        ];
        yield 'float that cannot be encoded' => [[\NAN], '[0]'];
        yield 'json serializable' => [new JsonSerializableItem(['sku' => 'SKU-001']), '{"sku":"SKU-001"}'];
        yield 'stringable' => [new StringableItem('SKU-001'), 'SKU-001'];
        yield 'long stringable' => [new StringableItem(\str_repeat('a', 300)), \str_repeat('a', 253) . '…'];
        yield 'object' => [new ArrayObject(['secret']), 'ArrayObject'];
        yield 'anonymous object' => [new class {
        }, 'class@anonymous'];
        yield 'resource' => [\STDOUT, 'resource (stream)'];
    }

    public function testPropertiesOfObjectsAreNeverRead(): void
    {
        $entity = new EntityLike();

        self::assertSame(EntityLike::class, ScalarRepresentation::of($entity));
        self::assertSame(
            '{"entity":"' . \addslashes(EntityLike::class) . '"}',
            ScalarRepresentation::of(['entity' => $entity])
        );
        self::assertSame(0, $entity->reads);
    }

    public function testTooDeepArray(): void
    {
        $representation = ScalarRepresentation::of(self::nested(600));

        self::assertIsString($representation);
        self::assertStringStartsWith('[[[', $representation);
        self::assertSame(ScalarRepresentation::JSON_LENGTH, \strlen($representation));
    }

    private static function nested(int $depth): array
    {
        $array = [];
        for ($i = 0; $i < $depth; $i++) {
            $array = [$array];
        }

        return $array;
    }
}

/**
 * Reading a property of this object, like a lazy loaded Doctrine entity, is counted.
 */
final class EntityLike
{
    public int $reads = 0;

    public function __get(string $name): mixed
    {
        $this->reads++;

        return null;
    }
}

final class JsonSerializableItem implements JsonSerializable
{
    public function __construct(
        private readonly array $data,
    ) {
    }

    public function jsonSerialize(): array
    {
        return $this->data;
    }
}

final class StringableItem implements Stringable
{
    public function __construct(
        private readonly string $value,
    ) {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
