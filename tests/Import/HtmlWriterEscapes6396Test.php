<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlWriterEscapes6396Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function containers(): iterable
    {
        $body = "<p>*[HTML]: Hyper Text</p><p>x\nThe HTML spec.</p>";
        $div = ":::\n*[HTML]: Hyper Text\n\nx\nThe HTML spec.\n:::\n";

        yield 'div' => ["<div>{$body}</div>", $div];
        yield 'section mapped to div' => ["<section>{$body}</section>", $div];
        yield 'block quote' => ["<blockquote>{$body}</blockquote>", "> *[HTML]: Hyper Text\n>\n> x\n> The HTML spec.\n"];
    }

    #[DataProvider('containers')]
    public function testBarePunctuationAfterContainerRepair(string $html, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source);
    }
}
