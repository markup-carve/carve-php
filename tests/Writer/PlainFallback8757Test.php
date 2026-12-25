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
            "\\{=x {*\\*}*} [x \\{][a]\n\n[<\\----][a] hi!\n\n[a]: /u\n",
            "{=x {*\\*}*} [x {][a]\n\n[\\<\\----][a] hi!\n\n[a]: /u\n",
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
