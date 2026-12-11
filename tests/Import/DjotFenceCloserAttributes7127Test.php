<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7402 replaces the carve#7127 reading: block attributes that end a container, a div before its closing fence
// included, never reach the next block outside it; each dropped group is one loss.
final class DjotFenceCloserAttributes7127Test extends TestCase
{
    /**
     * @return array<string, array{string, string, int}>
     */
    public static function provider(): array
    {
        return [
            'div in a list item' => ["- ::: w\n\n  {.c}\n  :::\ne.g. text\n", "- ::: w\n\n  :::\n\ne.g. text\n", 1],
            'top-level div' => ["::: w\n{.c}\n:::\nA\n", "::: w\n\n:::\n\nA\n", 1],
            'blank line after the closer' => ["::: w\n{.c}\n:::\n\nA\n", "::: w\n\n:::\n\nA\n", 1],
            'blank line before the next item' => ["- ::: w\n  {#i}\n  :::\n\n- l\n", "- ::: w\n\n  :::\n\n- l\n", 1],
            'next item of the list' => ["- x\n\n  ::: w\n  {.c #i}\n  :::\n- l\n", "- x\n\n  ::: w\n\n  :::\n\n- l\n", 1],
            'two groups, then one outside' => [
                "- x\n\n  ::: w\n  {.a}\n  {.b}\n  :::\n{.d}\nA\n",
                "- x\n\n  ::: w\n\n  :::\n\n{.d}\nA\n",
                2,
            ],
            'end of a list item' => ["- a\n\n  {.c}\nB\n", "- a\n\nB\n", 1],
            'end of a quote' => ["> {.c}\nB\n", ">\n\nB\n", 1],
            'paragraph text, not attributes' => ["- ::: w\n  w\n  {.c #i}\n  :::\nA\n", "- ::: w\n  w\n  :::\n\nA\n", 0],
            'attributes after the div opener' => ["1. ::: w\n   {.c}\n   :::\nA\n", ". ::: w\n\n  :::\n\nA\n", 1],
        ];
    }

    #[DataProvider('provider')]
    public function testImport(string $djot, string $expected, int $losses): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));
        $this->assertSame($expected, $result->source);
        $codes = array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics);
        $this->assertSame($losses, count(array_keys($codes, 'import-attribute-dropped', true)));
    }

    public function testRender(): void
    {
        $source = Carve::importDocument("- ::: w\n\n  {.c}\n  :::\ne.g. text\n", ...Opts::import(['from' => 'djot']))->source;

        $this->assertSame(
            "<ul>\n  <li>\n    <div class=\"w\">\n\n    </div>\n  </li>\n</ul>\n<p>e.g. text</p>",
            Carve::render($source),
        );
    }
}
