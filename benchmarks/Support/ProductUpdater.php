<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Benchmarks\Support;

use Yokai\Batch\Bridge\Doctrine\Persistence\ObjectRegistry;
use Yokai\Batch\Job\Item\ItemProcessorInterface;
use Yokai\Batch\Sources\Benchmarks\Support\Entity\Product;

/**
 * Finds the product of each row with the registry, as the documentation example does, and updates it.
 */
final readonly class ProductUpdater implements ItemProcessorInterface
{
    public function __construct(
        private ObjectRegistry $registry,
    ) {
    }

    public function process(mixed $item): mixed
    {
        \assert(\is_array($item) && \is_string($item['sku']) && \is_string($item['name']));

        $product = $this->registry->findOneBy(Product::class, ['sku' => $item['sku']]);
        \assert($product instanceof Product);
        $product->name = $item['name'] . ' (updated)';

        return $product;
    }
}
