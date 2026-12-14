<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class TypedAlignmentClasses022Test extends TestCase
{
    public function testTaggedAlignmentOptionReachesHtmlImport(): void
    {
        $options = new Options(alignmentClasses: ['right' => 'align-right']);
        $result = Carve::importDocument('<p style="text-align:right">x</p>', $options);

        self::assertSame("{.align-right}\nx\n", $result->source);
    }

    public function testAlignmentOptionRefusesOtherImportFormat(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('alignmentClasses: HTML only');

        Carve::importDocument('x', new Options(alignmentClasses: []), new PhpImport(from: ImportFormat::Gfm));
    }
}
