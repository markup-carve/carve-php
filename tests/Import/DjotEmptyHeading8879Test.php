<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8879: an empty Djot heading that a container drops is reported once, as in Markdown and GFM.
 */
final class DjotEmptyHeading8879Test extends TestCase
{
    /**
     * @var string
     */
    private const DROPPED = 'warning render-loss import-structure-repaired: Empty heading dropped';

    /**
     * @var string
     */
    private const ATTRIBUTED = 'warning render-loss import-structure-repaired: Empty HTML h1 with attributes dropped';

    /**
     * @var string
     */
    private const ROOT = 'warning render-loss structure-unspellable: Carve source cannot spell a heading node here';

    /**
     * @var string
     */
    private const SECTION_CLASS = 'warning render-loss import-attribute-dropped: Attribute class of a section dropped';

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function imports(): iterable
    {
        yield 'item and quote' => ["a\n\n- #\n- b\n\n> #\n", "a\n\n- %%\n- b\n\n>\n", [self::DROPPED, self::DROPPED]];
        yield 'bullet item' => ["- #\n", "- %%\n", [self::DROPPED]];
        yield 'ordered item' => ["1. ##\n", ". %%\n", [self::DROPPED]];
        yield 'task item' => ["- [ ] #\n", "- [ ] %%\n", [self::DROPPED]];
        yield 'item with a second block' => ["- #\n\n  t\n", "- t\n", [self::DROPPED]];
        yield 'quote' => ["> ##\n", ">\n", [self::DROPPED]];
        yield 'item in a quote' => ["> - #\n", "> - %%\n", [self::DROPPED]];
        yield 'two in a quote' => ["> #\n>\n> ##\n", ">\n", [self::DROPPED, self::DROPPED]];
        yield 'div' => ["::: note\n###\n:::\n", "{.note}\n:::\n\n:::\n", [self::DROPPED]];
        yield 'description' => [": t\n\n  #\n", ":: t\n: %%\n", [self::DROPPED]];
        yield 'only a comment' => ["- # {% c %}\n", "- %%\n", [self::DROPPED]];

        yield 'attributes' => ["> {#x}\n> #\n", ">\n", [self::ATTRIBUTED]];
        yield 'note' => ["a[^1]\n\n[^1]: #\n", "a[^1]\n\n[^1]: %%\n", [self::ATTRIBUTED]];
        yield 'root' => ["#\n", "\n", [self::ROOT]];
        yield 'root with an empty span' => ["# []{}\n", "\n", [self::ROOT]];
        yield 'root with two empty spans' => ["# []{} []{}\n", "\n", [self::ROOT]];
        yield 'root with nested empty spans' => ["# [[]{}]{}\n", "\n", [self::ROOT]];
        yield 'root with an attributed empty span' => ["{#x .k}\n# []{}\n", "\n", [self::SECTION_CLASS, self::ROOT]];
        yield 'root with empty math' => ["# $``\n", "\n", [self::ROOT]];
        yield 'root with empty display math' => ["# $$``\n", "\n", [self::ROOT]];
        yield 'root with an image' => ["# ![](x)\n", "= ![](x)\n", []];
        yield 'root with an attributed image' => [
            "{#x .k}\n# ![](x)\n",
            "{#x}\n= ![](x)\n",
            [self::SECTION_CLASS],
        ];

        yield 'heading with text' => ["- # a\n", "- = a\n", []];
        yield 'escaped number sign' => ["- \\#\n", "- #\n", []];
    }

    /**
     * @param string $input
     * @param string $source
     * @param list<string> $expected
     */
    #[DataProvider('imports')]
    public function testReportsEachDroppedHeadingOnce(string $input, string $source, array $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($source, $result->source);
        self::assertSame($expected, self::losses($input, 'djot'));
    }

    public function testEmptyHtmlTagsStaySilent(): void
    {
        self::assertSame([], self::losses('<ul><li><h2></h2></li></ul><blockquote><h2></h2></blockquote>', 'html'));
    }

    /**
     * @return list<string>
     */
    private static function losses(string $input, string $format): array
    {
        $losses = [];
        foreach (Carve::importDocument($input, ...Opts::import(['from' => $format]))->diagnostics as $entry) {
            $losses[] = "{$entry->severity->value} {$entry->channel->value} {$entry->code->value}: {$entry->message}";
        }

        return $losses;
    }
}
