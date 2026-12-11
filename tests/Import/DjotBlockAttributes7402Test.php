<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7402: a Djot block attribute group applies only to the next block in its own container; a close, a blank
// line or the end of the input drops it with one loss, ranged from its `{` to the end of its line.
final class DjotBlockAttributes7402Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<array{int, int, int}>}>
     */
    public static function provider(): array
    {
        return [
            'CC-2800 quote' => [
                "> {.a}\n\nnext\n",
                ">\n\nnext\n",
                [[1, 2, 6]],
            ],
            'CC-2801 list item' => [
                "- {.a}\n\nnext\n",
                "- %%\n\nnext\n",
                [[1, 2, 6]],
            ],
            'CC-2802 div in a list item' => [
                "- ::: w\n  {.a}\n  :::\n- next\n",
                "- ::: w\n\n  :::\n\n- next\n",
                [[2, 10, 14]],
            ],
            'CC-2803 definition' => [
                ": term\n\n  {.a}\n\nnext\n",
                ":: term\n: %%\n\nnext\n",
                [[3, 10, 14]],
            ],
            'two groups end a definition' => [
                ": term\n\n  {.a}\n  {.b}\n\nnext\n",
                ":: term\n: %%\n\nnext\n",
                [[3, 10, 14], [4, 17, 21]],
            ],
            'footnote body' => [
                "x[^n]\n\n[^n]: y\n\n    {.a}\n\nnext\n",
                "x[^n]\n\n[^n]: y\n\nnext\n",
                [[5, 20, 24]],
            ],
            'CC-2805 quote in a div' => [
                "::: o\n> {.a}\n:::\n\nnext\n",
                "::: o\n>\n:::\n\nnext\n",
                [[2, 8, 12]],
            ],
            'CC-2806 two groups before one closer' => [
                "::: box\n{.a}\n{.b}\n:::\n\nnext\n",
                "::: box\n\n:::\n\nnext\n",
                [[2, 8, 12], [3, 13, 17]],
            ],
            'CC-2807 a group after the closer attaches' => [
                "::: box\n{.a}\n:::\n{.b}\nnext\n",
                "::: box\n\n:::\n\n{.b}\nnext\n",
                [[2, 8, 12]],
            ],
            'CC-2808 end of the document' => [
                "p\n\n{.a}\n",
                "p\n",
                [[3, 3, 7]],
            ],
            'frontmatter' => [
                "---\ntitle: t\n---\n::: box\n{.a}\n:::\n\nnext\n",
                "---\ntitle: t\n---\n\n::: box\n\n:::\n\nnext\n",
                [[5, 25, 29]],
            ],
            'CRLF' => [
                "::: box\r\n{.a}\r\n:::\r\n\r\nnext\r\n",
                "::: box\n\n:::\n\nnext\n",
                [[2, 9, 13]],
            ],
            'multibyte line above' => [
                "ü\n\n> {.a}\n\nnext\n",
                "ü\n\n>\n\nnext\n",
                [[3, 6, 10]],
            ],
            'blank line at the top level' => [
                "{.a}\n\npara\n",
                "para\n",
                [[1, 0, 4]],
            ],
            'comment only' => [
                "::: box\n{% c %}\n:::\n\nnext\n",
                "::: box\n\n:::\n\nnext\n",
                [],
            ],
            'comment in a spaced group' => [
                "::: box\n{ % c % }\n:::\n\nnext\n",
                "::: box\n\n:::\n\nnext\n",
                [],
            ],
        ];
    }

    /**
     * @param string $djot
     * @param string $expected
     * @param array<array{int, int, int}> $losses
     */
    #[DataProvider('provider')]
    public function testImport(string $djot, string $expected, array $losses): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));
        $this->assertSame($expected, $result->source);
        $actual = [];
        foreach ($result->diagnostics as $entry) {
            if ($entry->code->value !== 'import-attribute-dropped') {
                continue;
            }
            $this->assertSame('block_attributes', $entry->foreignType);
            $this->assertSame('Block attributes have no following block in their container; dropped.', $entry->message);
            $this->assertSame(
                ['warning', 'render-loss', 'dropped', 'exact'],
                [$entry->severity->value, $entry->channel->value, $entry->fidelity?->value, $entry->confidence?->value],
            );
            $actual[] = [$entry->sourceLine, $entry->range?->startOffset, $entry->range?->endOffset];
        }
        $this->assertSame($losses, $actual);
    }

    public function testAFootnoteDefinitionLossIsNotReportedTwice(): void
    {
        $result = Carve::importDocument("{.a}\n[^n]: x\n\ny[^n]\n", ...Opts::import(['from' => 'djot']));
        $types = array_map(static fn ($entry): ?string => $entry->foreignType, $result->diagnostics);
        $this->assertSame(['footnote'], array_values(array_filter($types, static fn (?string $type): bool => $type !== null)));
    }
}
