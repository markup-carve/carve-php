<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use PHPUnit\Framework\TestCase;

final class PlainHeadingTargetsTest extends TestCase
{
    public function testDuplicateHeadingsKeepGeneratedIdsAndCaseRepair(): void
    {
        $input = "# Heading One\n\nSee [this](#heading-one).\n\n# Heading Two\n\nSee [that](#heading-two).\n\n# Heading One\n";
        $result = Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Gfm));
        self::assertSame(
            "= Heading One\n\nSee [this](#Heading-One).\n\n= Heading Two\n\nSee [that](#Heading-Two).\n\n= Heading One\n",
            $result->source,
        );
        $ids = [];
        foreach ($result->tree->children as $child) {
            if ($child instanceof Heading) {
                $ids[] = $child->generatedId;
            }
        }
        self::assertSame(['Heading-One', 'Heading-Two', 'Heading-One-2'], $ids);
    }
}
