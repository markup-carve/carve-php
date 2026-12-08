<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7454: an HTML span keeps its edge whitespace at a block edge.
 */
final class HtmlSpanEdges7454Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function shapes(): array
    {
        return [
            'start' => ['<p><span class="c"> a</span></p>', "[ a]{.c}\n"],
            'end' => ['<p>x <span class="c">a </span></p>', "x [a ]{.c}\n"],
            'nested emphasis' => ['<p><span class="c">a <em>b </em></span></p>', "[a {/b /}]{.c}\n"],
            'heading' => ['<h1><span class="c"> a</span></h1>', "= [ a]{.c}\n"],
            'table cell' => ['<table><tr><td><span class="c"> a </span></td></tr></table>', "| [ a ]{.c} |\n"],
        ];
    }

    #[DataProvider('shapes')]
    public function testSpanKeepsItsEdges(string $html, string $source): void
    {
        $result = Carve::importDocument($html);

        $this->assertSame($source, $result->source);
        $this->assertSame([], $result->codes());
    }

    public function testBlockEdgeAndDeniedImageAreStillTrimmed(): void
    {
        $this->assertSame("[ a]{.c}\n", Carve::importDocument('<p> <span class="c"> a</span> </p>')->source);
        $image = "<p><span class=\"c\"><img src=\"javascript:x\" alt=\"\na\" title=\"t\"></span></p>";
        $this->assertSame("[[a]{title=t}]{.c}\n", Carve::importDocument($image)->source);
        $djot = Carve::importDocument("![\na](javascript:x){title=t}\n", ...Opts::import(['from' => 'djot']));
        $this->assertSame("[a]{title=t}\n", $djot->source);
    }

    public function testBreakAtASpanEdgeStaysAsInEmphasis(): void
    {
        foreach (['a<br>', "\na", "a\n"] as $text) {
            $span = Carve::importDocument("<p><span class=\"c\">$text</span></p>");
            $em = Carve::importDocument("<p><em>$text</em></p>");
            $this->assertSame(strtr($em->source, ['{/' => '[', '/}' => ']{.c}']), $span->source);
            $this->assertSame($em->codes(), $span->codes());
        }
    }

    public function testRenderedSpanSourcesReadBack(): void
    {
        $inner = [' a', 'a ', ' a ', '  a  ', ' a b ', ' 1 ', ' `c` ', ' [ d ]{.e} ', ' /e/ ', '[a ](/u)'];
        $attrs = ['{.c}', '{#i}', '{k=v}', '{.c .d}'];
        $wraps = ['', '- ', '> ', '. ', '| '];
        for ($index = 0; $index < 1000; $index++) {
            $span = '[' . $inner[$index % 10] . ']' . $attrs[intdiv($index, 10) % 4];
            $placed = [$span, "x $span", "$span y", $span . str_replace('#i', '#j', $span), "x $span y"][intdiv($index, 200) % 5];
            $wrap = $wraps[intdiv($index, 40) % 5];
            $source = $wrap . $placed . ($wrap === '| ' ? ' |' : '') . "\n";
            $result = Carve::importDocument(Carve::render($source));
            $this->assertSame($source, $result->source);
            $this->assertSame([], $result->codes(), $source);
        }
    }
}
