<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-074 with C2-I-024: each `%%` behind an image opener is settled from left to right, against the reading that the
 * comments settled before it leave (carve#8616).
 */
final class PercentLeftToRightTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        yield 'CC-8805' => ["![ %% ^[\n![ %% ^[\n]\n]\n](u)", "<p><img src=\"u\" alt=\" %% ^[\n![ %% ^[\n]\n]\n\"></p>"];
        yield 'CC-8806' => ["![a %% ]\n![b %% ]\n](u)", "<p><img src=\"u\" alt=\"a %% ]\n![b %% ]\n\"></p>"];
        yield 'CC-8807' => ['[x][![ %%](v)', '<p>[x][![</p>'];
        yield 'CC-8808' => ["x^[[![[^![ %%](u)\n[! %](u)", "<p>x^[[![[^![\n<a href=\"u\">! %</a></p>"];
        yield 'CC-8809' => ["![ %%][\n![ %%]](u)", "<p>![\n![</p>"];
        yield 'carve-php#7739' => [
            "x^[a![[^][[ %%]\n![[^][^][^] %%](u)\n![[^b](u)] %%]",
            "<p>x^[a<img src=\"u\" alt=\"[^][[ %%]\n![[^][^][^] %%\">\n![[^b](u)]</p>",
        ];

        yield 'carve-php#7768' => ['^[![[[^] %%](u) %%]]', '<p>^[![[[^]</p>'];
        yield 'carve-php#7768 with an empty destination' => ['^[![[[^] %%]() %%]]', '<p>^[![[[^]</p>'];
        yield 'a comment that takes the closer of an opener above a comment' => [
            "x ![a %% ]\ny %% ]\n](u)",
            "<p>x <img src=\"u\" alt=\"a %% ]\ny %% ]\n\"></p>",
        ];

        yield 'a comment that reopens a note above a label' => [
            "![^[ %% ]\n![[^k}[[ %% ]](u)^[ %% ]\n]",
            "<p>![^[\n![[^k}[[\n]</p>",
        ];

        yield 'a comment that hides the opener of a label' => [
            "![a %% ]\nx %% [^\n![b %% [[]](u)",
            "<p><img src=\"u\" alt=\"a %% ]\nx %% [^\n![b %% [[]\"></p>",
        ];

        yield 'a label that ends on the next line' => [
            "![a %% ]\nx [k][ %% \n[]![b %% ]](u)",
            "<p><img src=\"u\" alt=\"a %% ]\nx [k][ %%\n[]![b %% ]\"></p>",
        ];

        yield 'an image behind more comments than reads' => [
            str_repeat("x ![ %% {%\n", 50) . 'y %} ![a %%](u)',
            '<p>' . str_repeat("x ![\n", 50) . 'y %} <img src="u" alt="a %%"></p>',
        ];

        yield 'a comment that hides the start of a braced comment' => [
            "x ![ %% ]\ny ![a %% {%\nb](u) %}",
            "<p>x ![\ny <img src=\"u\" alt=\"a %% {%\nb\"> %}</p>",
        ];
    }

    #[DataProvider('cases')]
    public function testRenders(string $source, string $html): void
    {
        $this->assertSame($html, Carve::render($source));
    }

    public function testAnImageInANoteThatACommentReopens(): void
    {
        $this->assertStringContainsString('<img src="u" alt="[^x][[ %% ]">', Carve::render("![^[ %% ]\n![[^x][[ %% ]](u)]"));
    }

    /**
     * carve#8652: the lines in front change nothing while the reads last.
     */
    public function testAnImageBelowCommentLinesIsKept(): void
    {
        foreach ([1, 6, 30] as $count) {
            $lines = str_repeat("x ![ %% ]\ny ]\n", $count);
            $read = '<p>' . str_repeat("x ![\ny ]\n", $count);
            $this->assertSame(
                "{$read}x <img src=\"u\" alt=\"a %% [\ny %% \"></p>",
                Carve::render("{$lines}x ![a %% [\ny %% ](u)"),
            );
        }
    }

    public function testManyCommentsBehindTheLastImageRead(): void
    {
        $this->assertSame(
            '<p><img src="u" alt="a %% b">' . str_repeat("\nx ![", 2000) . '</p>',
            Carve::render('![a %% b](u)' . str_repeat("\nx ![ %% ]", 2000)),
        );
        // A closed note with a caret pair in front of them.
        $html = Carve::render("![i](u) x ^[a ^[b]]\n" . str_repeat("y %% [x](u)\n", 2000) . 'z');
        $this->assertStringContainsString('a ^[b]', $html);
        $this->assertStringContainsString("</a>\n" . str_repeat("y\n", 2000) . 'z</p>', $html);
    }
}
