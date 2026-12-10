<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The rows of one table body that its body keys spell (C2-W-136).
 *
 * @internal
 */
final readonly class TableBodyRows
{
    public function __construct(public int $dataRows, public int $headerRows, public ?int $rowHeadColumns)
    {
    }
}
