<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TableSectionLanguage6587Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function sections(): iterable
    {
        yield 'body' => ['tbody', 'lang', 'de', "| y |\n"];
        yield 'head' => ['thead', 'lang', 'de', "{header-rows=1}\n| y |\n"];
        yield 'foot' => ['tfoot', 'lang', 'de', "{footer-rows=1}\n| y |\n"];
        yield 'direction' => ['tbody', 'dir', 'rtl', "| y |\n"];
    }

    #[DataProvider('sections')]
    public function testUnspellableSectionFieldIsReported(string $tag, string $field, string $value, string $source): void
    {
        $html = '<table><' . $tag . ' ' . $field . '="' . $value . '"><tr><td>y</td></tr></' . $tag . '></table>';
        $result = Carve::importDocument($html);

        self::assertSame($source, $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
        self::assertSame('/children/0/children/0/' . $field, $result->diagnostics[0]->path);
    }
}
