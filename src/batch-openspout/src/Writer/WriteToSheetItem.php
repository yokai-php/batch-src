<?php

declare(strict_types=1);

namespace Yokai\Batch\Bridge\OpenSpout\Writer;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;

/**
 * This model object is used by {@see FlatFileWriter}.
 * It holds sheet and row to write to file.
 */
final readonly class WriteToSheetItem
{
    private function __construct(
        private string $sheet,
        private Row $item,
    ) {
    }

    /**
     * Static constructor from array data.
     *
     * @param list<bool|\DateInterval|\DateTimeInterface|float|int|string> $item
     */
    public static function array(string $sheet, array $item, Style|null $style = null): self
    {
        // The style is set on each cell: OpenSpout 5 removed row styles,
        // and Row::fromValues() second argument is the row style with OpenSpout 4 but the row height with OpenSpout 5
        $cells = \array_map(
            static fn(bool|\DateInterval|\DateTimeInterface|float|int|string $value) => Cell::fromValue($value, $style),
            $item,
        );

        return new self($sheet, new Row($cells));
    }

    /**
     * Static constructor from {@see Row} object.
     */
    public static function row(string $sheet, Row $item): self
    {
        return new self($sheet, $item);
    }

    public function getSheet(): string
    {
        return $this->sheet;
    }

    public function getItem(): Row
    {
        return $this->item;
    }
}
