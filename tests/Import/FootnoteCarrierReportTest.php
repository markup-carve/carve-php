<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-009: a footnote carrier on an element that is no footnote is reported, not dropped without a word.
 */
final class FootnoteCarrierReportTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function ordinary(): array
    {
        return [
            'label on a link' => ['<a href="/x" data-carve-footnote-label="a">b</a>', "[b](/x)\n", 'data-carve-footnote-label'],
            'inline mark on an item' => ['<ul><li data-carve-inline-footnote>x</li></ul>', "- x\n", 'data-carve-inline-footnote'],
            'inline mark on a paragraph' => ['<p data-carve-inline-footnote>x</p>', "x\n", 'data-carve-inline-footnote'],
            'snippet mark on a link' => ['<a href="/x" data-carve-snippet-mark>b</a>', "[b](/x)\n", 'data-carve-snippet-mark'],
        ];
    }

    #[DataProvider('ordinary')]
    public function testIgnoredCarrierIsReported(string $html, string $source, string $carrier): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        $this->assertSame($source, $result->source);
        $this->assertSame(['import-carrier-ignored'], $result->codes());
        $this->assertStringStartsWith("Carrier $carrier ignored: ", $result->diagnostics[0]->message);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notes(): array
    {
        return [
            'named note' => ["a[^n]\n\n[^n]: b\n"],
            'inline note' => ["a^[b]\n"],
            'note with a dash label' => ["a[^n-1] c[^n-1]\n\n[^n-1]: b\n"],
        ];
    }

    #[DataProvider('notes')]
    public function testCarriersOfARealNoteStaySilent(string $source): void
    {
        $html = Carve::render($source, ...Opts::render(['roundtrip' => true]));
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html', 'rawHtml' => true]));

        $this->assertSame($source, $result->source);
        $this->assertNotContains('import-carrier-ignored', $result->codes());
    }
}
