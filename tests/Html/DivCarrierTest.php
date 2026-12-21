<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class DivCarrierTest extends TestCase
{
    public function testSourceLineTakesThePlaceOfTheCarrier(): void
    {
        $source = ":::\nx\n:::\n";
        $options = new Options(roundtrip: true, sourceLines: true);
        $expected = "<div data-source-line=\"1\">\n  <p data-source-line=\"2\">x</p>\n</div>";
        self::assertSame($expected, Carve::render($source, $options));
        self::assertSame($expected, Carve::render(Carve::parse($source), $options));
        self::assertSame(
            "<div data-carve-div>\n  <p>x</p>\n</div>",
            Carve::render(Carve::parse($source, positions: false), $options),
        );
    }

    public function testOnlyAttributesThatAreWrittenCount(): void
    {
        $options = new Options(roundtrip: true);
        $body = ":::\nx\n:::\n";
        $filtered = "{data-carve-div}\n" . $body;
        $expected = "<div data-carve-div>\n  <p>x</p>\n</div>";
        self::assertSame($expected, Carve::render($filtered, $options));
        self::assertSame($expected, Carve::render(Carve::parse($filtered), $options));
        self::assertSame("<div class=\"note\">\n  <p>x</p>\n</div>", Carve::render("{.note}\n" . $body, $options));
        self::assertSame("<div>\n  <p>x</p>\n</div>", Carve::render($body));
    }

    public function testXhtmlGivesTheCarrierAnEmptyValue(): void
    {
        $source = ":::\nx\n:::\n";
        $options = new Options(roundtrip: true);
        $host = new PhpRender(xhtml: true);
        $expected = "<div data-carve-div=\"\">\n  <p>x</p>\n</div>";
        self::assertSame($expected, Carve::render($source, $options, $host));
        self::assertSame($expected, Carve::render(Carve::parse($source), $options, $host));
    }
}
