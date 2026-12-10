<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks\Support;

use Yokai\Batch\Job\Item\ItemReaderInterface;

/**
 * Reads generated product rows, about 300 bytes each, as an import file would.
 * When $invalidEvery is not 0, one row in $invalidEvery has an invalid email.
 */
final readonly class ProductRows implements ItemReaderInterface
{
    public function __construct(
        private int $count,
        private int $invalidEvery = 0,
    ) {
    }

    public static function sku(int $index): string
    {
        return 'SKU-' . \str_pad((string)$index, 8, '0', \STR_PAD_LEFT);
    }

    public function read(): iterable
    {
        for ($index = 1; $index <= $this->count; $index++) {
            $invalid = $this->invalidEvery > 0 && $index % $this->invalidEvery === 0;

            yield [
                'sku' => self::sku($index),
                'name' => 'Product ' . $index,
                'email' => $invalid ? 'not-an-email' : 'contact' . $index . '@example.com',
                'description' => \str_repeat('lorem ipsum ', 20),
            ];
        }
    }
}
