<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-040: a quote of markup in a container title takes a backslash, and the read-back measures title nodes with it
 * (carve-js test/title-quote-escapes-6035.test.ts and test/title-code-quote-6041.test.ts).
 */
final class TitleQuoteEscapesTest extends TestCase
{
    public function testImportsALinkTitleInAnAdmonitionTitle(): void
    {
        $html = '<aside class="admonition note"><p class="admonition-title"><a href="/x" title="t">l</a></p><p>b</p></aside>';
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));
        self::assertSame("::: note \"[l](/x \\\"t\\\")\"\nb\n:::\n", $result->source);
        self::assertSame(['structure-unspellable'], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
        self::assertSame($result->source, Carve::format((string)$result->source));
    }

    public function testImportsAQuotedCodeSpanWithOneLoss(): void
    {
        $html = '<aside class="admonition note"><p class="admonition-title"><code>x"y</code> <strong>s</strong> tail</p><p>b</p></aside>';
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));
        self::assertSame("::: note \"`x\\\"y` *s* tail\"\nb\n:::\n", $result->source);
        self::assertSame([['field-unspellable', '/children/0/title/0/value']], self::entries($result->diagnostics));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function markupTitles(): array
    {
        return [
            'link title' => [
                "::: note \"T\"\nb\n:::\n",
                '[l](/x "t")',
                "::: note \"[l](/x \\\"t\\\")\"\nb\n:::\n",
                'structure-unspellable',
            ],
            'attribute value' => [
                "::: box \"T\"\nb\n:::\n",
                '[s]{k="v w"}',
                "::: box \"[s]{k=\\\"v w\\\"}\"\nb\n:::\n",
                'structure-unspellable',
            ],
            'in a list item' => [
                "- x\n\n  ::: tip \"T\"\n  b\n  :::\n",
                '[l](/x "t")',
                "- x\n\n  ::: tip \"[l](/x \\\"t\\\")\"\n  b\n  :::\n",
                'structure-unspellable',
            ],
            'in a quote' => [
                "> ::: note \"T\"\n> b\n> :::\n",
                '[s]{k="v w"}',
                "> ::: note \"[s]{k=\\\"v w\\\"}\"\n> b\n> :::\n",
                'structure-unspellable',
            ],
        ];
    }

    #[DataProvider('markupTitles')]
    public function testMarkupQuotesTakeABackslash(string $source, string $title, string $expected, string $code): void
    {
        $result = Carve::writeWithDiagnostics(Opts::doc(self::titled($source, $title)));
        self::assertSame($expected, $result->source);
        self::assertSame([$code], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function quotedCodeTitles(): array
    {
        return [
            'code then text' => [
                "::: note \"T\"\nb\n:::\n",
                '`x"y` tail',
                "::: note \"`x\\\"y` tail\"\nb\n:::\n",
                '/children/0/title/0/value',
            ],
            'code then strong' => [
                "::: note \"T\"\nb\n:::\n",
                '`x"y` *s* tail',
                "::: note \"`x\\\"y` *s* tail\"\nb\n:::\n",
                '/children/0/title/0/value',
            ],
            'text, code, emphasis' => [
                "::: note \"T\"\nb\n:::\n",
                'a `x"y` _e_ b',
                "::: note \"a `x\\\"y` _e_ b\"\nb\n:::\n",
                '/children/0/title/1/value',
            ],
            'div' => ["::: box \"T\"\nb\n:::\n", '`x"y` tail', "::: box \"`x\\\"y` tail\"\nb\n:::\n", '/children/0/title/0/value'],
            'in a list item' => [
                "- x\n\n  ::: tip \"T\"\n  b\n  :::\n",
                '`a"b"c` tail',
                "- x\n\n  ::: tip \"`a\\\"b\\\"c` tail\"\n  b\n  :::\n",
                '/children/0/children/0/children/1/title/0/value',
            ],
            'in a quote' => [
                "> ::: note \"T\"\n> b\n> :::\n",
                '`x"y` [l](/u) z',
                "> ::: note \"`x\\\"y` [l](/u) z\"\n> b\n> :::\n",
                '/children/0/children/0/title/0/value',
            ],
        ];
    }

    #[DataProvider('quotedCodeTitles')]
    public function testSiblingsOfAQuotedCodeSpanReadBack(string $source, string $title, string $expected, string $path): void
    {
        $result = Carve::writeWithDiagnostics(Opts::doc(self::titled($source, $title)));
        self::assertSame($expected, $result->source);
        self::assertSame([['field-unspellable', $path]], self::entries($result->diagnostics));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function escapedTitles(): array
    {
        return [
            'escaped quotes' => ["::: note \"a \\\"q\\\" b\"\nb\n:::\n"],
            'escaped backslash and quote' => ["::: note \"a\\\\\\\"b\"\nb\n:::\n"],
            'code with an escaped quote' => ["::: note \"`x\\\"y`\"\nb\n:::\n"],
        ];
    }

    #[DataProvider('escapedTitles')]
    public function testKeepsAnAlreadyEscapedTitle(string $source): void
    {
        $result = Carve::writeWithDiagnostics(Carve::parse($source));
        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
    }

    /**
     * @return array<string, mixed>
     */
    private static function titled(string $source, string $title): array
    {
        /** @var array{children: array<mixed>} $tree */
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);
        /** @var array{children: array<array{children: array<mixed>}>} $parsed */
        $parsed = json_decode(Carve::encodeTree(Carve::parse($title . "\n")), true);
        $paragraph = $parsed['children'][0];
        $set = static function (array &$nodes) use (&$set, $paragraph): bool {
            foreach ($nodes as &$node) {
                if (isset($node['title'])) {
                    $node['title'] = $paragraph['children'];

                    return true;
                }
                if (isset($node['children']) && $set($node['children'])) {
                    return true;
                }
            }

            return false;
        };
        $set($tree['children']);

        return $tree;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<array{string, string|null}>
     */
    private static function entries(array $diagnostics): array
    {
        return array_map(static fn ($d): array => [$d->code->value, $d->path], $diagnostics);
    }
}
