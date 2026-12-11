<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\SimpleParagraph;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SimpleParagraphTest extends TestCase
{
    /**
     * Literal paragraphs that bypass the scanner.
     *
     * @return array<string, array{string}>
     */
    public static function literalSource(): array
    {
        return [
            'trailing space' => ["x x \n"],
            'underscore and Unicode' => ["_a 中e\u{0301}\n"],
            'literal delimiter runs' => ["abc//def ////\n"],
            'escaped slash and backslash' => ["path \\\\ \\/\n"],
            'open brackets' => ["[[[[ x\n"],
            'unbound reference brackets' => ["[x][y] [x][y]\n"],
            'unclosed angle text' => ["<a:<a:<a:\n"],
            'unclosed braces' => ["{{{{{{ x\n"],
            'unclosed caret braces' => ["^{^{^{ x\n"],
            'attribute groups without a host' => ["{.a}{#x}{.b}\n"],
            'simple inline math spans' => ['$`x`$`é`$`$`' . "\n"],
            'open quote runs' => ["\"'\"'\"'\n"],
            'ordinary quoted words' => ["\"a\" 'b'\n"],
            'plain caption markers without a table' => ["^ c\n^ d\n"],
            'description markers inside a paragraph' => ["term\n: d\nterm\n: e\n"],
            'code with other backtick runs' => ["`a``b` `` x ` y ``\n"],
        ];
    }

    #[DataProvider('literalSource')]
    public function testAcceptedSourceMatchesFullRender(string $source): void
    {
        $html = (new SimpleParagraph())->render($source);
        self::assertNotNull($html);
        self::assertSame(Carve::render($source, ...Opts::render(['strictLosses' => false])), $html);
    }

    /**
     * Sources that require block or inline parsing.
     *
     * @return array<string, array{string}>
     */
    public static function otherSource(): array
    {
        return [
            'paragraph break' => ["a\n\nb\n"],
            'include' => ["{{ part.crv }}\n"],
            'inline pair' => ["/word/\n"],
            'link' => ["[x](url)\n"],
            'image' => ["![x]\n"],
            'footnote' => ["^[f]\n"],
            'angle link' => ["<https://example.test>\n"],
            'line block' => ["::: |\nx\n:::"],
            'unclosed code fence' => ["```\n"],
            'empty math span' => ['$``' . "\n"],
            'display math span' => ['$$`x`' . "\n"],
            'nested closing quotes' => ["\"'a'\"\n"],
            'definition marker' => [":: term\n: description\n"],
            'leading blank line' => ["\ntail\n"],
            'trailing blank line' => ["p\n\n"],
            'indented lazy line' => ["a\n b\n"],
            'apostrophe before a digit' => ["'1\n"],
            'adjacent bracket groups with leading space' => ["[][ a]\n"],
            'inline extension after angle text' => ["<:a[x]\n"],
            'numeric tag' => ["#1\n"],
            'mixed numeric tag' => ["#a #1\n"],
            'escaped bracket group' => ["[a][\\[]\n"],
            'braced double slash pair' => ["{//{//\n"],
        ];
    }

    #[DataProvider('otherSource')]
    public function testOtherSourceUsesTheParser(string $source): void
    {
        self::assertNull((new SimpleParagraph())->render($source));
    }

    public function testBacktickIndexBelongsToOneSource(): void
    {
        $reader = new SimpleParagraph();
        $full = Opts::render(['strictLosses' => false]);
        foreach (["`a`\n", "x`\n", "``b``\n"] as $source) {
            self::assertSame(Carve::render($source, ...$full), $reader->render($source));
        }
    }
}
