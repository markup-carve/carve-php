<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * The 0.1 PHP assertion tests/MarkdownImportFixedPointTest.php::testImportUsesWriterSpellings.
 */
final class GfmAbbreviationPortTest extends TestCase
{
    public function testGfmAbbreviationDefinitionsAndTagsKeepTheirSemantics(): void
    {
        $input = "*[HTML]: Hyper Text Markup Language\n\n<abbr title=\"Custom\">HTML</abbr>\n";
        $result = Carve::importDocument($input, ['from' => 'gfm']);
        self::assertSame("*[HTML]: Hyper Text Markup Language\n\n[HTML]{abbr=Custom}\n", $result->source);
        self::assertSame([], $result->codes());
        self::assertSame('abbreviation_def', $result->document['children'][0]['type']);
        self::assertSame('span', $result->document['children'][1]['children'][0]['type']);

        $duplicate = Carve::importDocument("*[A]: a\n\n*[A]: b\n\n<abbr title=\"b\">A</abbr> here.\n", ['from' => 'gfm']);
        self::assertSame("*[A]: a\n\n*[A]: b\n\n[A]{abbr=b} here.\n", $duplicate->source);
        self::assertSame([], $duplicate->codes());
    }
}
