<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: beside a split text, a text that spells a comment takes its backslash, also where the comment holds nothing.
 */
final class EmptyComment8970Test extends TestCase
{
    /**
     * @param string $source
     * @param array<array<string, mixed>> $inlines
     */
    #[DataProvider('texts')]
    public function testASpelledCommentStaysText(string $source, array $inlines): void
    {
        $this->assertSame([$source . "\n", ['/children/0/children/0/value']], $this->write($inlines));
    }

    /**
     * @return iterable<string, array{string, array<array<string, mixed>>}>
     */
    public static function texts(): iterable
    {
        $strong = ['type' => 'strong', 'children' => [self::text('k')]];
        $split = self::text("a\n\nb");

        foreach (['empty' => '{%%}', 'one percent sign' => '{%%%}', 'blank' => '{% %}', 'value' => '{% bob %}'] as $name => $comment) {
            yield "$name, in the split text" => ["a\n\nb \\$comment x", [self::text("a\n\nb $comment x")]];
            yield "$name, in the next text" => ["a\n\nb \\$comment x", [$split, self::text(" $comment x")]];
            yield "$name, on its own" => ["a\n\n\\$comment", [self::text("a\n\n$comment")]];
            yield "$name, twice" => ["a\n\nb \\$comment \\$comment", [$split, self::text(" $comment $comment")]];
            yield "$name, behind a node" => ["a\n\nb{*k*}\\$comment x", [$split, $strong, self::text("$comment x")]];
            yield "$name, in a mark" => [
                "a\n\nb{*\\$comment x*}",
                [$split, ['type' => 'strong', 'children' => [self::text("$comment x")]]],
            ];

            yield "$name, in a link" => [
                "a\n\nb[q \\$comment](u)",
                [$split, ['type' => 'link', 'href' => 'u', 'children' => [self::text("q $comment")]]],
            ];

            yield "$name, behind a comment" => ["a\n\nb{% z %} \\$comment x", [$split, self::comment('z'), self::text(" $comment x")]];
        }

        yield 'over two texts' => ["a\n\nb \\{%%} x", [self::text("a\n\nb {%"), self::text('%} x')]];
        yield 'opener in front of an empty comment' => ["a\n\nb \\{% a \\{%%} x", [self::text("a\n\nb {% a {%%} x")]];
        yield 'beside an empty comment' => ["a\n\nb{%%} \\{%%} x", [$split, self::comment(''), self::text(' {%%} x')]];
    }

    /**
     * What the parse reads as text takes no backslash.
     *
     * @param string $text
     */
    #[DataProvider('plain')]
    public function testWhatOpensNoCommentStaysBare(string $text): void
    {
        $this->assertSame(["a\n\nb $text\n", ['/children/0/children/0/value']], $this->write([self::text("a\n\nb $text")]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function plain(): iterable
    {
        yield 'one sign' => ['{%} x'];
        yield 'empty editorial comment' => ['{##} x'];
        yield 'empty pair' => ['{==} x'];
        yield 'closer in front' => ['%} {% x'];
    }

    /**
     * C2-I-043: a comment that a text in a mark spells in front of a node keeps its backslash, whatever is lost beside it.
     *
     * @param string $source
     * @param string $path
     * @param array<array<string, mixed>> $inlines
     */
    #[DataProvider('marks')]
    public function testACommentInFrontOfANodeInAMarkStaysText(string $source, string $path, array $inlines): void
    {
        $this->assertSame([$source . "\n", [$path]], $this->write($inlines));
    }

    /**
     * @return iterable<string, array{string, string, array<array<string, mixed>>}>
     */
    public static function marks(): iterable
    {
        $code = ['type' => 'code', 'value' => 'z'];
        $strong = ['type' => 'strong', 'children' => [self::text('z')]];

        foreach (['empty' => '{%%}', 'value' => '{% b %}'] as $name => $comment) {
            foreach (['delete' => '-', 'insert' => '+', 'highlight' => '='] as $type => $mark) {
                yield "$name, $type, code" => [
                    "{{$mark}q \\$comment`z`$mark}a\n\n\\$comment",
                    '/children/0/children/1/value',
                    [['type' => $type, 'children' => [self::text("q $comment"), $code]], self::text("a\n\n$comment")],
                ];
            }

            yield "$name, strong behind" => [
                "{-q \\$comment*z*-}a\n\nb \\$comment",
                '/children/0/children/1/value',
                [['type' => 'delete', 'children' => [self::text("q $comment"), $strong]], self::text("a\n\nb $comment")],
            ];

            yield "$name, beside a spelled link" => [
                "{-q \\$comment`z`-}a\n\n\\[z](u)",
                '/children/0/children/1/value',
                [['type' => 'delete', 'children' => [self::text("q $comment"), $code]], self::text("a\n\n[z](u)")],
            ];
        }
    }

    /**
     * C2-I-043: the body of a comment is raw, so any closer behind the opener ends it.
     *
     * @param string $source
     * @param array<array<string, mixed>> $children
     */
    #[DataProvider('closers')]
    public function testACloserInAnyLaterNodeCounts(string $source, array $children): void
    {
        $this->assertSame(
            ["{-$source-}a\n\n\\{%%}\n", ['/children/0/children/1/value']],
            $this->write([['type' => 'delete', 'children' => $children], self::text("a\n\n{%%}")]),
        );
    }

    /**
     * @return iterable<string, array{string, array<array<string, mixed>>}>
     */
    public static function closers(): iterable
    {
        $code = ['type' => 'code', 'value' => 'z'];
        $marked = ['type' => 'strong', 'children' => [self::text('y %} y')]];
        $comment = ['type' => 'strong', 'children' => [self::comment('n')]];
        $link = ['type' => 'link', 'href' => 'a%}b', 'children' => [self::text('y')]];

        yield 'in a later text' => ['q \\{%`z`%}', [self::text('q {%'), $code, self::text('%}')]];
        yield 'in a code span' => ['q \\{% k`%}`', [self::text('q {% k'), ['type' => 'code', 'value' => '%}']]];
        yield 'in a mark' => ['q \\{% k{*y %} y*}', [self::text('q {% k'), $marked]];
        yield 'of a comment in a mark' => ['q \\{% k{*{% n %}*}', [self::text('q {% k'), $comment]];
        yield 'in a target' => ['q \\{% k[y](a%}b)', [self::text('q {% k'), $link]];
        yield 'behind a brace' => ['q \\{%x{%}`z`', [self::text('q {%x{%}'), $code]];
        yield 'none' => ['q {% k`z`', [self::text('q {% k'), $code]];
    }

    /**
     * C2-I-050
     */
    public function testAnOpenerInFrontOfACombiningMarkStaysBare(): void
    {
        $text = "q {%\u{0301} x%}";
        $children = [self::text($text), ['type' => 'code', 'value' => 'z']];

        $this->assertSame(
            ["{-$text`z`-}a\n\nb\n", ['/children/0/children/1/value']],
            $this->write([['type' => 'delete', 'children' => $children], self::text("a\n\nb")]),
        );
    }

    /**
     * The source holds the key of a node, not the value that its definition gives.
     *
     * @param string $spelled
     * @param array<string, mixed> $node
     */
    #[DataProvider('resolved')]
    public function testACloserInADefinitionDoesNotCount(string $spelled, array $node): void
    {
        $written = $this->write([['type' => 'delete', 'children' => [self::text('q {% k '), $node]], self::text("a\n\nb")]);

        $this->assertStringStartsWith("{-q {% k $spelled-}a\n\nb\n", $written[0]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function resolved(): iterable
    {
        $reference = ['key' => 'r', 'namespace' => 'link', 'refForm' => 'full'];

        yield 'link' => ['[l][r]', ['type' => 'link', 'href' => 'u%}', 'children' => [self::text('l')]] + $reference];
        yield 'image' => ['![l][r]', ['type' => 'image', 'src' => 'u%}', 'alt' => 'l'] + $reference];
    }

    public function testWithoutALossTheTextTakesOneBackslash(): void
    {
        $this->assertSame(["b \\{%%} x\n", []], $this->write([self::text('b {%%} x')]));
    }

    /**
     * @param array<array<string, mixed>> $inlines
     *
     * @return array{string, array<string|null>}
     */
    private function write(array $inlines): array
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $inlines]]];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)));

        return [$written->source, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics)];
    }

    /**
     * @return array{type: string, form: string, value: string}
     */
    private static function comment(string $value): array
    {
        return ['type' => 'comment', 'form' => 'braced', 'value' => $value];
    }

    /**
     * @return array{type: string, value: string}
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
