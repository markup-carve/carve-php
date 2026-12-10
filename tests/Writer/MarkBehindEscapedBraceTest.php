<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-055, C2-W-088: behind an escaped brace a mark is no braced opener's, so it stays bare where carve-js leaves it
 * bare (carve-php#6331), and keeps the backslash where carve-js's repair pairs it. A brace before a braced node stays
 * bare where carve-js leaves it bare (carve-php#6332), and so does a mark whose only partner would be the opener of a
 * node behind a text brace (carve-php#6333).
 */
final class MarkBehindEscapedBraceTest extends TestCase
{
    /**
     * The `write()` form of a supplied tree, which keeps the local layers until carve-php#7210, where it differs
     * from the carve-js form that `format()` writes.
     *
     * @var array<string, string>
     */
    private const SUPPLIED_TREE_WRITE = [
        'slash run behind a spaced mark' => '{/ \\/a\\{/\\//}',
        'slash run before a later slash' => '{/ \\/a\\{/\\/x//}',
    ];

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideCanonical(): array
    {
        return [
            'slash run before the closer' => ['{//a\\{///}', '{//a\\{///}'],
            'star run before the closer' => ['{**a\\{***}', '{**a\\{***}'],
            'slash run before a word' => ['{//a\\{//a}/}', '{//a\\{//a}/}'],
            'slash run inside an underline' => ['{_{//a\\{///}_}', '{_{//a\\{///}_}'],
            'star run in link text' => ['[{**a\\{***}](u)', '[{**a\\{***}](u)'],
            'slash run behind a spaced mark before a word' => ['{/ /a\\{//b/}', '{/ /a\\{//b/}'],
            // carve-js's probe of the content alone pairs these marks, so they keep the backslash.
            'slash run behind a spaced mark' => ['{/ /a\\{///}', '{/ /a\\{///}'],
            'slash run before a later slash' => ['{/ /a\\{//x//}', '{/ /a\\{//x//}'],
            // carve-php#6332: the replay of the text before a braced node keeps the bare spelling of a traced write.
            'brace before a nested emphasis of slashes' => ['{//\\{/b{{///}/}', '{//\\{/b{{///}/}'],
            'brace before a nested strong of a space' => ['{**\\{*b{{* *}*}', '{**\\{*b{{* *}*}'],
            'brace run before a nested strong' => ['{**\\{*b{{{*x*}*}', '{**\\{*b{{{*x*}*}'],
            // carve-php#6333: a node's own opener behind a text brace is a braced one and closes no mark before it.
            'slash before a node behind a brace' => ['{/{/\\{/b{{/}/}/}', '\\{/{/\\{/b{{/}/}/}'],
            'star before a node behind a brace' => ['{*{*\\{*b{{*}*}*}', '\\{*{*\\{*b{{*}*}*}'],
            'slash before a node behind a brace and a word' => ['{/{/\\{/b{{/}/}x/}', '\\{/{/\\{/b{{/}/}x/}'],
        ];
    }

    #[DataProvider('provideCanonical')]
    public function testWritesTheMarksCarveJsWrites(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($expected . "\n", $result->source);
        self::assertSame([], $result->diagnostics);
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame((self::SUPPLIED_TREE_WRITE[$this->dataName()] ?? $expected) . "\n", Carve::write(Opts::doc($tree)));
        self::assertSame(Carve::render($source), Carve::render($expected));
    }
}
