<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ports carve-js import/test/gfm-table-labels-5826.test.ts (carve-js#6031, carve#7255).
final class GfmTableEscapedPipeNote7255Test extends TestCase
{
    public function testResolvesAnEscapedPipeFootnoteDefinitionInATableCell(): void
    {
        $result = Carve::importDocument("| [^a\\|b] |\n|---|\n\n[^a\\|b]: Note.\n", ...Opts::import(['from' => 'gfm']));
        $html = Carve::toHtml($result->source);

        self::assertSame("|= [^a\\|b] |\n\n[^a\\|b]: Note.\n", $result->source);
        self::assertSame(1, substr_count($html, 'role="doc-noteref"'));
        self::assertStringContainsString('<p>Note.<a', $html);
    }

    public function testResolvesAThousandDistinctEscapedPipeLabels(): void
    {
        for ($at = 0; $at < 1000; $at++) {
            $key = "a{$at}\\|b";
            $result = Carve::importDocument("| T[^{$key}] |\n|---|\n\n[^{$key}]: Note.\n", ...Opts::import(['from' => 'gfm']));
            self::assertSame("|= T[^{$key}] |\n\n[^{$key}]: Note.\n", $result->source);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function containers(): array
    {
        return [
            'body cell' => ["| H |\n|---|\n| [^a\\|b] |\n\n[^a\\|b]: Note.\n"],
            'quote' => ["> | [^a\\|b] |\n> |---|\n>\n> [^a\\|b]: Note.\n"],
            'list' => ["- | [^a\\|b] |\n  |---|\n\n[^a\\|b]: Note.\n"],
            'repeated calls' => ["| [^a\\|b] | [^a\\|b] |\n|---|---|\n\n[^a\\|b]: Note.\n"],
        ];
    }

    #[DataProvider('containers')]
    public function testResolvesTheEscapedDefinitionInEveryContainer(string $source): void
    {
        $result = Carve::importDocument($source, ...Opts::import(['from' => 'gfm']));

        self::assertStringContainsString('[^a\\|b]', $result->source);
        self::assertStringNotContainsString('\\[^a', $result->source);
        self::assertStringContainsString('role="doc-noteref"', Carve::toHtml($result->source));
        self::assertStringEndsWith("[^a\\|b]: Note.\n", $result->source);
    }

    public function testAParagraphCallKeepsItsUnescapedPipeLiteral(): void
    {
        $result = Carve::importDocument("[^a|b]\n\n[^a\\|b]: Note.\n", ...Opts::import(['from' => 'gfm']));

        self::assertStringNotContainsString('role="doc-noteref"', Carve::toHtml($result->source));
    }
}
