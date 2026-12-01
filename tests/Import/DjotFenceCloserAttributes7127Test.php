<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7127: block attributes that end a container, a div before its closing fence included, apply to the next
// block as in djot.js 0.3.2 and carve-js main; a blank line before the closer still drops them.
final class DjotFenceCloserAttributes7127Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provider(): array
    {
        return [
            'div in a list item' => ["- ::: w\n\n  {.c}\n  :::\ne.g. text\n", "- ::: w\n\n  :::\n\n{.c}\ne.g. text\n"],
            'top-level div' => ["::: w\n{.c}\n:::\nA\n", "::: w\n\n:::\n\n{.c}\nA\n"],
            // CC-2695, carve-js#6045: the div closer releases the group, so a blank line after it no longer drops it.
            'blank line after the closer' => ["::: w\n{.c}\n:::\n\nA\n", "::: w\n\n:::\n\n{.c}\nA\n"],
            'blank line before the next item' => ["- ::: w\n  {#i}\n  :::\n\n- l\n", "- ::: w\n\n  :::\n\n-{#i} l\n"],
            'next item of the list' => [
                "- x\n\n  ::: w\n  {.c #i}\n  :::\n- l\n",
                "- x\n\n  ::: w\n\n  :::\n\n-{#i .c} l\n",
            ],
            'merged with the next attributes' => [
                "- x\n\n  ::: w\n  {.a}\n  {.b}\n  :::\n{.d}\nA\n",
                "- x\n\n  ::: w\n\n  :::\n\n{.a .b .d}\nA\n",
            ],
            'end of a list item' => ["- a\n\n  {.c}\nB\n", "- a\n\n{.c}\nB\n"],
            'end of a quote' => ["> {.c}\nB\n", ">\n\n{.c}\nB\n"],
            'paragraph text, not attributes' => ["- ::: w\n  w\n  {.c #i}\n  :::\nA\n", "- ::: w\n  w\n  :::\n\nA\n"],
            'attributes after the div opener' => ["1. ::: w\n   {.c}\n   :::\nA\n", ". ::: w\n\n  :::\n\n{.c}\nA\n"],
        ];
    }

    #[DataProvider('provider')]
    public function testImport(string $djot, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($djot, ['from' => 'djot'])->source);
    }

    public function testRender(): void
    {
        $source = Carve::importDocument("- ::: w\n\n  {.c}\n  :::\ne.g. text\n", ['from' => 'djot'])->source;

        $this->assertSame(
            "<ul>\n  <li>\n    <div class=\"w\">\n\n    </div>\n  </li>\n</ul>\n<p class=\"c\">e.g. text</p>",
            Carve::render($source),
        );
    }
}
