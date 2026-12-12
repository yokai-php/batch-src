<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Job\Item;

use ArrayIterator;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\Job\Item\ItemBatch;

final class ItemBatchTest extends TestCase
{
    public function testEmpty(): void
    {
        $batch = new ItemBatch();

        self::assertCount(0, $batch);
        self::assertSame([], $batch->items());
        self::assertSame([], $batch->indexes());
        self::assertSame([], self::pairs($batch));
    }

    public function testKeepsEveryItemWithItsIndex(): void
    {
        $batch = new ItemBatch();
        $batch->add(250, 'two hundred fifty');
        $batch->add('12', 'twelve as string');
        $batch->add(12, 'twelve as int');
        $batch->add('john', 'john 1');
        $batch->add('john', 'john 2');

        self::assertCount(5, $batch);
        self::assertSame(
            ['two hundred fifty', 'twelve as string', 'twelve as int', 'john 1', 'john 2'],
            $batch->items(),
        );
        // repeated indexes are kept, "12" is not converted to an int as an array key would be
        self::assertSame([250, '12', 12, 'john', 'john'], $batch->indexes());
        $expected = [
            [250, 'two hundred fifty'],
            ['12', 'twelve as string'],
            [12, 'twelve as int'],
            ['john', 'john 1'],
            ['john', 'john 2'],
        ];
        self::assertSame($expected, self::pairs($batch));
        // it can be iterated again
        self::assertSame($expected, self::pairs($batch));
        self::assertSame($batch->items(), \iterator_to_array($batch, false));
    }

    public function testFromList(): void
    {
        $batch = ItemBatch::fromList(new ArrayIterator(['a' => 'one', 'b' => 'two', 'c' => 'three']));

        self::assertSame(['one', 'two', 'three'], $batch->items());
        self::assertSame([0, 1, 2], $batch->indexes());
        self::assertSame([[0, 'one'], [1, 'two'], [2, 'three']], self::pairs($batch));
    }

    /**
     * @return list<array{int|string, mixed}>
     */
    private static function pairs(ItemBatch $batch): array
    {
        $pairs = [];
        foreach ($batch as $index => $item) {
            $pairs[] = [$index, $item];
        }

        return $pairs;
    }
}
