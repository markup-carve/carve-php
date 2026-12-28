<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-047, C2-W-088: a `/` or `*` directly behind a name cannot open, so it is no potential opener and stays bare.
 */
final class DelimiterBehindNameTest extends TestCase
{
    #[DataProvider('sources')]
    public function testOnlyADelimiterThatCanOpenIsEscaped(string $source, string $expected): void
    {
        $this->assertSame($expected, Carve::format($source));
        $this->assertSame($expected, Carve::format($expected));
        $this->assertSame($expected, Carve::write(Carve::parse($source)));
        $this->assertTrue(TreeEquality::equal(self::tree($source), self::tree($expected)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        yield 'star behind a mention' => ["\\*x @u\\*{,u,}\n", "\\*x @u*{,u,}\n"];
        yield 'star behind a tag' => ["\\*x #u\\*!\n", "\\*x #u*!\n"];
        yield 'slash behind a mention' => ["\\/x @u\\/!\n", "\\/x @u/!\n"];
        yield 'star before an image' => ["\\*x @u\\*![i](u)\n", "\\*x @u*![i](u)\n"];
        yield 'star behind an abbreviation' => ["*[HT]: Hyper\n\n\\*x HT\\*!\n", "*[HT]: Hyper\n\n\\*x HT*!\n"];
        yield 'before another block' => ["\\*x @u\\*{,u,}\n\nb\n", "\\*x @u*{,u,}\n\nb\n"];
        yield 'name that ends in an underscore' => ["\\*x @u_\\*!\n", "\\*x @u_\\*!\n"];
        yield 'mention with attributes' => ["\\*x @u{.a}\\*!\n", "\\*x @u{.a}\\*!\n"];
        yield 'star behind a code span' => ["\\*x `u`\\*!\n", "\\*x `u`\\*!\n"];
        yield 'star behind a note' => ["\\*x[^1]\\*!\n\n[^1]: n\n", "\\*x[^1]\\*!\n\n[^1]: n\n"];
    }

    #[DataProvider('imports')]
    public function testAnImportIsStableUnderFormat(string $html, string $expected): void
    {
        $source = Carve::importDocument($html)->source;

        $this->assertSame($expected, $source);
        $this->assertSame($expected, Carve::format($source));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function imports(): iterable
    {
        $mention = '<span class="mention"><strong>@u</strong></span>';
        $math = '<span class="math inline" role="math">\(m\)</span>';

        yield 'in a section beside a heading with no spelling' => [
            "<section id=\"s\"><h6></h6><p>*{$mention}*<sub>s</sub></p></section>",
            "\\*@u*{,s,}\n",
        ];

        yield 'beside a heading with no spelling' => [
            "<h6></h6><p>term\n: *{$math}_e_{$mention}*<img src=\"u\" alt=\"i\">_e_</p>",
            "term\n: \\*\$`m`\\_e_@u*![i](u)\\_e_\n",
        ];

        // C2-W-003: a star behind a note can open, so it keeps the backslash that `fmt` gives it.
        yield 'star behind a note, beside a caption with no spelling' => [
            '<figure><blockquote><p>*x u*<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a>*<a href="u">l</a>'
            . '</p></blockquote><figcaption> </figcaption></figure><section role="doc-endnotes"><ol><li id="fn1">'
            . '<p>n</p></li></ol></section>',
            "> \\*x u*[^1]\\*[l](u)\n\n[^1]: n\n",
        ];

        yield 'beside a caption with no spelling' => [
            "<p>*x {$mention}*<sub>u</sub></p><figure><blockquote><p>a</p></blockquote><figcaption> </figcaption></figure>",
            "\\*x @u*{,u,}\n\n> a\n",
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source): array
    {
        return json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
    }
}
