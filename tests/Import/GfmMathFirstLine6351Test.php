<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmMathFirstLine6351Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'leading space' => ["$$\n a\n$$", "$$` a`\n"],
            'leading tab' => ["$$\n\ta\n$$", "$$`\ta`\n"],
            'paired padding' => ["$$\n a \n$$", "$$`a`\n"],
            'quote' => ["> $$\n>  a\n> $$", "> $$` a`\n"],
            'list' => ["- $$\n   a\n  $$", "- $$` a`\n"],
            'following paragraph' => ["p\n\n$$\n a\n$$\n\nq", "p\n\n$$` a`\n\nq\n"],
            'opener after text' => ["abc $$\n a\n$$", "abc $$` a`\n"],
            'opener padding' => ["$$  \n a\n$$", "$$` a`\n"],
            'opener padding in quote' => ["> $$  \n>  a\n> $$", "> $$` a`\n"],
            'closer on first content line' => ["$$\n a$$", "$$` a`\n"],
            'closer on first quoted content line' => ["> $$\n>  a$$", "> $$` a`\n"],
            'indented opener' => ["  $$\n a\n$$", "$$` a`\n"],
            'indented opener and content' => ["  $$\n  a\n$$", "$$`  a`\n"],
            'quoted opener padding' => [">   $$\n>  a\n> $$", "> $$` a`\n"],
            'list with closer on content line' => ["- $$\n   a$$", "- $$` a`\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testFirstContentLineKeepsItsSourceWhitespace(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm', 'math' => true]))->source);
    }
}
