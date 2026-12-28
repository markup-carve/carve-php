<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Neighbors of the shared import fixtures: the fixtures pin one input per cause, these rows the shapes beside it.
 */
final class SharedImportCauses7831Test extends TestCase
{
    /**
     * @param string $from
     * @param string $input
     * @param string $expected
     * @param array<string, bool> $options
     */
    #[DataProvider('sources')]
    public function testSource(string $from, string $input, string $expected, array $options = []): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => $from] + $options))->source);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3?: array<string, bool>}>
     */
    public static function sources(): array
    {
        return [
            'an address inside emphasis markers' => ['gfm', "_a\\+b@x.com_\n", "/[a+b@x.com](mailto:a+b@x.com)/\n"],
            'a scheme behind a word character' => ['gfm', "x.mailto:a@b.c\n", "x.mailto:[a@b.c](mailto:a@b.c)\n"],
            'an address in a link text' => ['gfm', "[x a\\+@b.cd](/u)\n", "[x a+\\@b.cd](/u)\n"],
            'a control character in a destination' => ['markdown', "[a](b\x01c)\n", "\\[a](b\x01c)\n"],
            'a control character behind a destination' => ['markdown', "[a](b) \x01\n", "[a](b) \x01\n"],
            'a display with content deeper than its opener' => ['gfm', "  $$\n   a\n$$", "$$` a`\n", ['math' => true]],
            'a display with content level with its opener' => ['gfm', "  $$\n  a\n$$", "$$`a`\n", ['math' => true]],
            'a code span behind an unclosed run' => ['gfm', "``a `b`\n", "``a `b`\n"],
            'an expansion with trailing no-break space' => ['gfm', "*[AB]: x\u{A0}\n\nAB\n", "*[AB]: x\n\nAB\n"],
            'an expansion with a trailing form feed' => ['gfm', "*[AB]: x\f\n\nAB\n", "*[AB]: x\f\n\nAB\n"],
            'a frontmatter key with an escaped quote' => ['markdown', "---\n\"a\\\"b\": x\n---\n\nc\n", "---\n\"a\\\"b\": x\n---\n\nc\n"],
            'a quoted word that is no key' => ['markdown', "---\n'a'b: x\n---\n", "***\n\n== \\'a\\'b: x\n"],
            'an attribute list at the end without notes' => ['gfm', "a\n\n{.x}\n", "a\n\n{.x}\n", ['attributes' => true]],
            'an abbreviation line in raw HTML' => [
                'gfm', "<pre>\n*[A]: *foo\nbar*\n</pre>\n", "```=html\n<pre>\n*[A]: *foo\nbar*\n</pre>\n```\n",
            ],
            'a shortcut before a control character' => ['gfm', "[a](b\x01c\n\n[a]: /url\n", "[a][](b\x01c\n\n[a]: /url\n"],
            'an address beside the highlight dialect' => [
                'gfm', "a\\+b@example.com\n", "[a+b@example.com](mailto:a+b@example.com)\n", ['highlight' => true],
            ],
            'a folded label in an inline footnote' => [
                'gfm', "^[see [I]]\n\n[ı]: /one\n[I]: /two\n", "^[see [I][ı]]\n\n[ı]: /one\n", ['inlineFootnotes' => true],
            ],
            'an attribute list in a quote behind notes' => [
                'gfm', "a[^1]\n\n[^1]: one\n\n> {.x}\n", "a[^1]\n\n> {.x}\n\n[^1]: one\n", ['attributes' => true],
            ],
        ];
    }

    #[DataProvider('notes')]
    public function testANoteCallInsideAnInlineFootnoteIsReported(string $input, string $path): void
    {
        $result = Carve::importDocument($input . "\n\n[^a]: note\n", ...Opts::import(['from' => 'gfm', 'inlineFootnotes' => true]));
        self::assertContains(['structure-unspellable', $path], array_map(
            static fn (Diagnostic $entry): array => [$entry->code->value, $entry->path],
            $result->diagnostics,
        ));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function notes(): array
    {
        return [
            'an inline footnote' => ['^[see ^[b]]', '/children/0/children/0/children/1'],
            'a call inside emphasis' => ['x ^[see *[^a]* y]', '/children/0/children/1/children/1/children/0'],
        ];
    }

    /**
     * @param string $input
     * @param array{int, int} $range
     */
    #[DataProvider('ranges')]
    public function testWhitespaceIsReportedAtItsSource(string $input, array $range): void
    {
        $ranges = [];
        foreach (Carve::importDocument($input)->diagnostics as $entry) {
            if ($entry->code->value === 'import-whitespace-normalized') {
                $ranges[] = [$entry->range?->startOffset, $entry->range?->endOffset];
            }
        }
        self::assertSame([$range], $ranges);
    }

    public function testABodyEndsBehindItsCloser(): void
    {
        $range = Carve::importDocument('<body id=x>hi</body><p>foo</p>')->diagnostics[0]->range ?? null;
        self::assertSame([0, 20], [$range?->startOffset, $range?->endOffset]);
    }

    /**
     * @return array<string, array{string, array{int, int}}>
     */
    public static function ranges(): array
    {
        return [
            'text of a math element' => ['<math><mi> a</mi></math>', [10, 12]],
            'text behind a comment in a math element' => ['<math><mi>a</mi><!-- c --> </math>', [26, 27]],
            'text behind a math element' => ['<p>x <math><mi> a</mi></math> </p>', [29, 30]],
            'text of a paragraph' => ['<p>é x </p>', [3, 8]],
        ];
    }
}
