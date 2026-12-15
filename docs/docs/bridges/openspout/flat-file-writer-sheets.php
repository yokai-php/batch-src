<?php

declare(strict_types=1);

use App\Entity\Product;
use Yokai\Batch\Bridge\OpenSpout\Writer\FlatFileWriter;
use Yokai\Batch\Bridge\OpenSpout\Writer\WriteToSheetItem;
use Yokai\Batch\Exception\UnexpectedValueException;
use Yokai\Batch\Job\Item\ItemProcessorInterface;
use Yokai\Batch\Job\Parameters\StaticValueParameterAccessor;

// Send each product to the sheet of its family
final class ProductToFamilySheetProcessor implements ItemProcessorInterface
{
    public function process(mixed $item): WriteToSheetItem
    {
        if (!$item instanceof Product) {
            throw UnexpectedValueException::type(Product::class, $item);
        }

        return WriteToSheetItem::array(
            $item->getFamily()->getName(),
            [$item->getSku(), $item->getName()],
        );
    }
}

// The first sheet is named "All", and receives the header line
// Items that are not WriteToSheetItem are written to that sheet
// One sheet is added for each family, the first time a product of that family is written
new FlatFileWriter(
    filePath: new StaticValueParameterAccessor('/path/to/products.xlsx'),
    defaultSheet: 'All',
    headers: ['sku', 'name'],
);
