<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-092 (markup-carve/carve#8698): the line inside a missing node that takes the backslash is one that
 * interrupts a paragraph, not one that opens a block only where it stands alone.
 */
final class ContentLineContext8698Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function inputs(): iterable
    {
        $span = "<span class=k>a\n%s\n| x |\nb</span>";
        foreach (['# h', '- r', '1. r'] as $line) {
            $html = sprintf($span, $line);

            yield "heading, $line" => ["<h2>$html</h2>", "== [a\n   $line\n   \\| x |\n   b]{.k}\n"];
            yield "term, $line" => ["<dl><dt>$html</dt></dl>", ":: [a\n   $line\n   \\| x |\n   b]{.k}\n"];
            yield "quote, $line" => ["<blockquote>$html</blockquote>", "> [a\n> $line\n> \\| x |\n> b]{.k}\n"];
        }

        yield 'item, heading marker' => ['<ul><li>' . sprintf($span, '# h') . '</li></ul>', "- [a\n  # h\n  \\| x |\n  b]{.k}\n"];
        yield 'item, list marker' => ['<ul><li>' . sprintf($span, '- r') . '</li></ul>', "- [a\n  \\- r\n  \\| x |\n  b]{.k}\n"];
    }

    #[DataProvider('inputs')]
    public function testTheInterruptingLineTakesTheBackslash(string $html, string $source): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        WrittenAs::assert($source, $result->source);
        $codes = array_map(static fn ($diagnostic): string => $diagnostic->code->value, $result->diagnostics);
        self::assertSame([], array_values(array_filter($codes, static fn (string $code): bool => str_ends_with($code, '-unspellable'))));
    }
}
