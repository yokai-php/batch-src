<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests;

use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Warning;

final class WarningTest extends TestCase
{
    public function testToString(): void
    {
        $warning = new Warning('Invalid %field%.', ['%field%' => 'email'], ['itemIndex' => 3]);

        self::assertSame('Invalid email.', (string)$warning);
        self::assertSame('Invalid %field%.', $warning->getMessage());
        self::assertSame(['%field%' => 'email'], $warning->getParameters());
        self::assertSame(['itemIndex' => 3], $warning->getContext());
    }

    #[DataProvider('itemIndexes')]
    public function testGetItemIndex(array $context, int|string|null $expected): void
    {
        self::assertSame($expected, (new Warning('Warning', [], $context))->getItemIndex());
    }

    public static function itemIndexes(): \Generator
    {
        yield 'int' => [['itemIndex' => 12], 12];
        yield 'zero' => [['itemIndex' => 0], 0];
        yield 'string' => [['itemIndex' => 'SKU-001'], 'SKU-001'];
        yield 'none' => [['row' => 3], null];
        yield 'not an index' => [['itemIndex' => [3]], null];
    }

    public function testSanitized(): void
    {
        $warning = new Warning(
            'Invalid %field%.',
            ['%field%' => 'email'],
            [
                'itemIndex' => 3,
                'item' => new ArrayObject(),
                'row' => ['SKU-001', 'invalid', null, 1.5, true],
                'nested' => ['object' => new ArrayObject(), 'resource' => \STDOUT],
                'empty' => null,
            ],
        );

        $sanitized = $warning->sanitized();
        self::assertSame('Invalid %field%.', $sanitized->getMessage());
        self::assertSame(['%field%' => 'email'], $sanitized->getParameters());
        self::assertSame(
            [
                'itemIndex' => 3,
                'item' => 'ArrayObject',
                'row' => ['SKU-001', 'invalid', null, 1.5, true],
                'nested' => ['object' => 'ArrayObject', 'resource' => 'resource (stream)'],
                'empty' => null,
            ],
            $sanitized->getContext(),
        );
    }

    public function testReduced(): void
    {
        $warning = new Warning(
            'Invalid %field%.',
            ['%field%' => 'email'],
            [
                'itemIndex' => 3,
                'item' => new ArrayObject(),
                'row' => ['SKU-001', 'invalid'],
                'message' => \str_repeat('x', 2000),
                'invalid' => "caf\xE9",
                'trace' => \str_repeat('#0 frame' . "\n", 1000),
                'empty' => null,
            ],
        );

        $reduced = $warning->reduced();
        self::assertSame('Invalid %field%.', $reduced->getMessage());
        self::assertSame(['%field%' => 'email'], $reduced->getParameters());
        self::assertSame(
            [
                'itemIndex' => 3,
                'item' => 'ArrayObject',
                'row' => '["SKU-001","invalid"]',
                'message' => \str_repeat('x', 1021) . '…',
                'invalid' => "caf\u{FFFD}",
                // The trace is kept: it is shortened by the reporting policy, before the warning is added
                'trace' => \str_repeat('#0 frame' . "\n", 1000),
                'empty' => null,
            ],
            $reduced->getContext(),
        );
    }

    public function testArrayThatReferencesItself(): void
    {
        $row = ['SKU-001'];
        $row['self'] = &$row;
        $warning = new Warning('Invalid row.', [], ['row' => $row]);

        $context = $warning->sanitized()->getContext();
        self::assertSame('SKU-001', $context['row']['self']['self'][0]);
        self::assertIsString($warning->reduced()->getContext()['row']);
        // The array is not changed
        self::assertSame('SKU-001', $row['self']['self'][0]);
    }
}
