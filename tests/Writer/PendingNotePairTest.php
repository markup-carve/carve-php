<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Json\TreeEquality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-125, case eight (carve#8535): a text `^[` stays bare only before a caret pair that its span lets form.
 */
final class PendingNotePairTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function imports(): array
    {
        $link = static fn (string $text): string => '<a href="u">' . $text . '</a>';

        return [
            'CC-8582' => ['^[a]' . $link('^b'), '^\[a][\^b](u)'],
            'CC-8583' => ['^[a]' . $link('^') . ']', '^[a\][^](u)\]'],
            'CC-8584' => ['^[a]' . $link('^b') . ' [', '^\[a][\^b](u) \['],
            'CC-8585' => ['^[a]' . $link('^b') . '[', '^\[a][\^b](u)\['],
            'CC-8586' => ['^[a]' . $link('^b') . '[a](u)', '^\[a][\^b](u)\[a](u)'],
            'CC-8587' => ['^[a]' . $link('^') . ']]', '^[a\][^](u)\]\]'],
            'emphasis behind the caret' => ['^[a]' . $link('^<em>b</em>'), '^\[a][\^/b/](u)'],
            'lone closer in the link text' => ['^[a]' . $link('^b]'), '^\[a][\^b\]](u)'],
            'bracket pair in the link text' => ['^[a]' . $link('^[b]'), '^[a\][^[b]](u)'],
            'link inside an emphasis' => ['^[a]<em>' . $link('^b') . '</em>', '^\[a]/[\^b](u)/'],
            'span' => ['^[a]<span class="c">^b</span>', '^\[a][\^b]{.c}'],
        ];
    }

    #[DataProvider('imports')]
    public function testImport(string $html, string $expected): void
    {
        $result = HtmlImporter::import('<p>' . $html . '</p>', []);

        self::assertSame($expected . "\n", $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame($result->source, Carve::format($result->source));
        self::assertTrue(TreeEquality::equal(
            json_decode(Carve::encodeTree($result->tree), true),
            json_decode(Carve::encodeTree(Carve::parse($result->source)), true),
        ));
    }
}
