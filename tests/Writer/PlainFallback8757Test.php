<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (markup-carve/carve#8757): the plain fallback repairs every leaf block, title and caption that did not read
 * back.
 */
final class PlainFallback8757Test extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function repairs(): iterable
    {
        yield 'two items, each with its own repair' => ["- {*a \\</\\#x\\*}> b*}\n- {k=\\\"{\"}\n"];
        yield 'a table and its caption' => ["| {k=\\\"{\"} |\n^ {k=\\\"{\"}\n"];
        yield 'a quote and its caption' => ["> x\\<a:b\\>=}\n^ <\\----\n"];
        yield 'an image caption beside another item' => ["- ![x](i)\n  ^ {k=\\\"{\"}\n- <\\----\n"];
        yield 'a backtick in a link between code spans' => ["\\`\\` [http://a\\`b](http://a`b) `a` `b`\n"];
        yield 'two lines of a line block' => ["::: |\n\\{=x {*\\*}*}\n<\\----\n:::\n"];
    }

    #[DataProvider('repairs')]
    public function testWritesWithoutALossAndASecondFormatKeepsIt(string $source): void
    {
        $tree = Carve::parse($source);
        $written = Carve::writeWithDiagnostics($tree);

        self::assertSame([], $written->diagnostics);
        self::assertTrue(TreeEquality::equal(self::encoded($tree), self::encoded(Carve::parse($written->source))));
        self::assertSame($written->source, Carve::format($written->source));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function authored(): iterable
    {
        yield 'a heading whose span goes on' => ["== [a\n   \\| x |\n   b]{.k}\n"];
        yield 'a heading with two such lines' => ["== [a\n   # h\n   \\| x |\n   1. r\n   \\| x |]{.k}\n"];
        yield 'a term' => [":: [a\n   \\| x |\n   b]{.k}\n: d\n"];
        yield 'a paragraph' => ["[a\n\\| x |\nb]{.k}\n"];
    }

    #[DataProvider('authored')]
    public function testKeepsTheAuthoredSource(string $source): void
    {
        self::assertSame($source, Carve::format($source));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lineEnds(): iterable
    {
        yield 'a caption' => ["> <\\----\n^ hello!\r"];
        yield 'a caption behind a CRLF' => ["> <\\----\r\n^ hello!\r"];
        yield 'an item' => ["- <\\----\n- hello!\r"];
        yield 'a heading in an item' => ["- <\\----\n- == hello!\r"];
        yield 'a second paragraph of an item' => ["- <\\----\n- a\n\n  hello!\r"];
    }

    /**
     * C2-W-117: a lost CR does not make the text of a leaf block, title or caption a failed one.
     */
    #[DataProvider('lineEnds')]
    public function testKeepsATextThatLostOnlyItsCr(string $source): void
    {
        $tree = Carve::parse($source);
        self::assertStringContainsString('hello!\r', Carve::encodeTree($tree));
        $written = Carve::writeWithDiagnostics($tree)->source;

        self::assertStringContainsString('hello!', $written);
        // The CR is part of the line ending now (C2-B-010).
        self::assertSame(str_replace("\r\n", "\n", $written), Carve::format($written));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function repeatedItems(): iterable
    {
        yield 'items that each need a repair' => ["- {*a \\</\\#x\\*}> b*}\n"];
        yield 'captions that each need a repair' => ["- > x\\<a:b\\>=}\n  ^ <\\----\n"];
        yield 'image captions' => ["- ![x](i)\n  ^ {k=\\\"{\"}\n"];
    }

    /**
     * C2-W-133: the fallback reads the group a fixed number of times.
     */
    #[DataProvider('repeatedItems')]
    public function testParsesDoNotGrowWithTheTexts(string $item): void
    {
        self::assertLessThanOrEqual(self::reads($item, 10) + 2, self::reads($item, 80));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function besideOtherGroups(): iterable
    {
        $word = "\\</\\#a> \\</\\#b> {_u \\_} v_}\n";

        yield 'between two equal groups' => ["{$word}\n{k=\\\"{\"}\n\n{$word}", "{$word}\n\\{k\\=\\\"\\{\"\\}\n\n{$word}"];
        yield 'behind a group with a pair' => [
            "\\{=x {*\\*}*} [x \\{][a]\n\n[<\\----][a] hi\n\n[a]: /u\n",
            "{=x {*\\*}*} [x {][a]\n\n[\\<\\----][a] hi\n\n[a]: /u\n",
        ];
    }

    /**
     * A group takes the plain fallback beside other groups as it does alone.
     */
    #[DataProvider('besideOtherGroups')]
    public function testTheOtherGroupsDoNotChangeTheRepair(string $source, string $written): void
    {
        self::assertSame($written, Carve::write(Carve::parse($source)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function besideFailing(): iterable
    {
        $bad = '> x\<a:b\>=}' . "\n";
        $split = "> [a\n> \\| x |\n> b]{.k}\n";
        $escaped = "> [a\n> \\| x \\|\n> b]{.k}\n";

        yield 'a quote whose other paragraph splits' => ["> hi!\n>\n{$bad}>\n{$split}", "> hi!\n>\n{$bad}>\n{$escaped}"];
        yield 'two equal paragraphs before one that splits' => [
            "> hi!\n>\n> hi!\n>\n{$bad}>\n{$split}",
            "> hi!\n>\n> hi!\n>\n{$bad}>\n{$escaped}",
        ];

        yield 'a reference beside another paragraph that fails' => [
            "> [<\\----][a] hi!\n>\n> <\\----\n",
            "> [\\<\\----][a] hi!\n>\n> \\<\\----\n",
        ];

        yield 'a reference that fails alone' => ["[<\\----][a] hi!\n", "[\\<\\----][a] hi!\n"];
        yield 'a reference with its definition' => [
            "q? [<\\----][a] hi!\n\n[a]: /u\n",
            "q? [\\<\\----][a] hi!\n\n[a]: /u\n",
        ];
    }

    /**
     * C2-W-166: only what does not read back is escaped, so a second format finds nothing to take back.
     */
    #[DataProvider('besideFailing')]
    public function testKeepsTheTextBeside(string $source, string $written): void
    {
        self::assertSame($written, Carve::write(Carve::parse($source)));
        self::assertSame($written, Carve::format($written));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keptContent(): iterable
    {
        $quote = "> x\\<a:b\\>=}\n>\n> [a\n> \\| `x |\n> x\\<a:b\\>=}`]{.k}\n>\n> | z |\n>\n> x\\<a:b\\>=}`]{.k}\n";

        yield 'a piece of a split block that equals a later one' => [$quote];
        yield 'such a quote with a caption' => ["{$quote}^ cap!\n"];
        yield 'an equal paragraph behind the one that fails' => [
            "> {k=\\\"{\"}\n>\n> <\\----\n>\n> \\%%%\n>\n> <\\----\n>\n> [a\n> \\| x |\n> b]{.k}\n",
        ];

        yield 'an item that would be a definition outside' => ["- [a]: /u!\n- <\\----\n"];
    }

    #[DataProvider('keptContent')]
    public function testLosesNothing(string $source): void
    {
        $this->testWritesWithoutALossAndASecondFormatKeepsIt($source);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function splitLines(): iterable
    {
        yield 'in a quote' => [0, 'block_quote'];
        yield 'in a quote behind another paragraph' => [1, 'block_quote'];
        yield 'in a list item' => [0, 'list'];
    }

    /**
     * A paragraph that takes several forms as it splits, beside blocks that do not.
     */
    #[DataProvider('splitLines')]
    public function testKeepsTheParagraphsBesideOneThatSplits(int $before, string $container): void
    {
        $lines = [];
        foreach (['intro', '```', '%%%', $container === 'list' ? '- x' : '***'] as $value) {
            array_push($lines, ['type' => 'soft_break'], ['type' => 'text', 'value' => $value]);
        }
        $paragraph = static fn (string $value): array => ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => $value]]];
        $split = ['type' => 'paragraph', 'children' => array_slice($lines, 1)];
        $children = [...array_fill(0, $before, $paragraph('hi!')), $split, $paragraph('hi!'), $paragraph('hi!')];
        $host = $container === 'list'
            ? [

                'type' => 'list',
                'marker' => ['kind' => 'bullet', 'char' => '-'],
                'spacing' => 'tight', 'children' => [
                    ['type' => 'list_item', 'children' => [$split]],
                    ['type' => 'list_item', 'children' => [$paragraph('<----')]],
                ],
            ]
            : ['type' => 'block_quote', 'children' => $children];
        $tree = Carve::decodeTree(json_encode(
            ['type' => 'document', 'astVersion' => '3.0', 'srcByteLength' => 0, 'children' => [$host]],
            JSON_THROW_ON_ERROR,
        ));
        $written = Carve::writeWithDiagnostics($tree);

        self::assertSame([], $written->diagnostics);
        self::assertSame(Carve::render($tree), Carve::render($written->source));
        self::assertSame($written->source, Carve::format($written->source));
    }

    /**
     * The offsets of a long text are collected without a record for each of them.
     */
    public function testALongTextStaysSmall(): void
    {
        $tree = Carve::parse('<\\---- ' . str_repeat('!', 100_000));
        $before = memory_get_usage();
        memory_reset_peak_usage();
        Carve::write($tree);

        self::assertLessThan(24 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    private static function reads(string $item, int $count): int
    {
        $session = new WriteSession(new TextWriteContext());
        $written = $session->writeWithDiagnostics(Carve::parse(str_repeat($item, $count)), readsSupplied: false);
        self::assertSame([], $written->diagnostics);

        return $session->compare->positionedReads;
    }

    /**
     * @return array<string, mixed>
     */
    private static function encoded(Document $tree): array
    {
        return json_decode(Carve::encodeTree($tree), true, 4096, JSON_THROW_ON_ERROR);
    }
}
