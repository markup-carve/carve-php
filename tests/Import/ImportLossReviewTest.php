<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HtmlParser;
use PHPUnit\Framework\TestCase;

final class ImportLossReviewTest extends TestCase
{
    public function testDuplicateAnchorAttributesKeepTheOuterSourceRange(): void
    {
        if (!HtmlParser::html5()) {
            self::markTestSkipped('The legacy parser does not produce the cloned anchor (#7683).');
        }
        $html = '<p><a href=/u onclick=x>before<table><tr><td><a href=/u onclick=x>inside</a>'
            . '</td></tr></table>after</a></p>';
        $result = HtmlImporter::import($html);
        $ranges = [];
        foreach ($result->diagnostics as $diagnostic) {
            if ($diagnostic->code->value === 'import-attribute-dropped') {
                $ranges[] = [$diagnostic->range?->startOffset, $diagnostic->range?->endOffset];
            }
        }

        self::assertSame([[3, 30], [45, 76], [3, 103]], $ranges);
    }

    public function testImplicitlyClosedAnchorDoesNotOwnTheNextClonedAnchor(): void
    {
        if (!HtmlParser::html5()) {
            self::markTestSkipped('The legacy parser does not produce the cloned anchor (#7683).');
        }
        $html = '<p><a href=/u onclick=x>first<a href=/u onclick=x>second'
            . '<table><tr><td>cell</td></tr></table>after</a></p>';
        $ranges = [];
        foreach (HtmlImporter::import($html)->diagnostics as $diagnostic) {
            if ($diagnostic->code->value === 'import-attribute-dropped') {
                $ranges[] = [$diagnostic->range?->startOffset, $diagnostic->range?->endOffset];
            }
        }

        self::assertSame([[3, 29], [29, 56], [29, 102]], $ranges);
    }

    public function testAutolinkTextLossDoesNotBecomeASecondStructureLoss(): void
    {
        $result = HtmlImporter::import('<p><a href="https://a.test" data-carve-autolink>x</a></p>');
        self::assertSame('<https://a.test>' . "\n", $result->source);
        self::assertSame(
            [['field-unspellable', '/children/0/children/0/text']],
            array_map(static fn ($entry): array => [$entry->code->value, $entry->path], $result->diagnostics),
        );
    }

    public function testAutolinkSpellabilityUsesTheInlineGrammar(): void
    {
        foreach (['https://a.test' => 'https://a.test', 'mailto:a@b.org' => 'a@b.org', '#id' => '#id'] as $href => $text) {
            $html = '<p><a href="' . $href . '" data-carve-autolink>' . $text . '</a></p>';
            $codes = array_map(static fn ($diagnostic): string => $diagnostic->code->value, HtmlImporter::import($html)->diagnostics);
            self::assertSame($href === '#id', in_array('structure-unspellable', $codes, true), $href);
        }
    }

    public function testWriterAndSupplementalLossesAreReportedOnce(): void
    {
        $html = '<figure><img src=x alt=x><figcaption><p><span class="math display" role="math">\\[x\\]</span>'
            . '</p></figcaption></figure><ul><li><img src="/z" alt="a&#10;- b"></li></ul>'
            . '<p><a href="#id" data-carve-autolink>#id</a></p>';
        $actual = array_map(
            static fn ($diagnostic): array => [$diagnostic->code->value, $diagnostic->path],
            HtmlImporter::import($html)->diagnostics,
        );

        self::assertSame([
            ['field-unspellable', '/children/0/caption/children/0/role'],
            ['structure-unspellable', '/children/2/children/0'],
        ], $actual);
    }
}
