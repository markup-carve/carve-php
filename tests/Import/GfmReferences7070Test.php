<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7070: GFM import keeps authored reference forms, every definition and the angle autolink form. Inputs from
// carve-js main import/test/gfm-7070.test.ts, gfm-reference-key-case-7150, gfm-empty-destination-7153 and
// gfm-multiline-definition-title-5899; expected bytes are carve-js main's output for each.
final class GfmReferences7070Test extends TestCase
{
    /**
     * @return array<array{string, string}>
     */
    public static function referenceProvider(): array
    {
        return [
            ["[l](/u \"t\nu\")\n", "[l](/u \"t u\")\n"],
            ["[l]: /u (t\nu)\n\n[l]\n", "[l](/u \"t u\")\n"],
            ["> [l]: /u \"t\n> u\"\n>\n> [l]\n", "> [l](/u \"t u\")\n"],
            ["- [l]: /u \"t\n  u\"\n\n  [l]\n", "- [l](/u \"t u\")\n"],
            ["[l]: /u \"t\nu\"\n[m]: /v\n\n[l] [m]\n", "[l](/u \"t u\") [m]\n\n[m]: /v\n"],
            ["[l]: /u \"t\nu\"\n\nx\n", "x\n"],
            ["a[^1]\n\n[^1]: [x][r]\n\n    [r]: <https://e>\n", "a[^1]\n\n[^1]: [x][r]\n\n[r]: https://e\n"],
            ["[!NOTE]: /u\n\n>\n> [!NOTE]\n> x\n", "> [!NOTE][]\n> x\n\n[!NOTE]: /u\n"],
            ["[a]: /u\n---\n", "***\n\n[a]: /u\n"],
            ["[^a]:\n    > \\[!NOTE]\n    > x\n", "[^a]: > [!NOTE]\n  > x\n"],
            ["[w][r]\n\n[r]: <>\n", "[w]()\n"],
            ["[x](/u) [x][r]\n\n[r]: /u\n", "[x](/u) [x][r]\n\n[r]: /u\n"],
            ["[https://e.com/ü](https://e.com/ü) <https://e.com/ü>\n", "[https://e.com/ü](https://e.com/ü) <https://e.com/ü>\n"],
            ["[^X]: note\n", "[^X]: note\n"],
            ["[a *b*][r]\n\n[r]: /u\n", "[a /b/][r]\n\n[r]: /u\n"],
            ["[a &amp; b][r]\n\n[r]: /u\n", "[a & b][r]\n\n[r]: /u\n"],
            ["[![a](/i)][r]\n\n[r]: /u\n", "[![a](/i)][r]\n\n[r]: /u\n"],
            ["[x][r]\n\n[r]: /a&amp;b\n", "[x][r]\n\n[r]: /a&b\n"],
            ["<a@b.com>\n", "<a@b.com>\n"],
            ["<mailto:a@b.com>\n", "<mailto:a@b.com>\n"],
            ["[^a]: [x][r]\n\n[r]: /u\n", "[^a]: [x][r]\n\n[r]: /u\n"],
            ["[x][r]\n\n[r]: /u \"a &amp; b\"\n", "[x][r]\n\n[r]: /u \"a & b\"\n"],
            ["[x](/a&amp;b) [x][r]\n\n[r]: /a&b\n", "[x](/a&b) [x][r]\n\n[r]: /a&b\n"],
            ["[x][a&amp;b]\n\n[a&amp;b]: /u\n", "[x][a&b]\n\n[a&b]: /u\n"],
            ["[a ~~b~~][r]\n\n[r]: /u\n", "[a {-b-}][r]\n\n[r]: /u\n"],
            ["[a \$x\$][r]\n\n[r]: /u\n", "[a \$x\$][r]\n\n[r]: /u\n"],
            ["[^a]: \$x\$\n", "[^a]: \$x\$\n"],
            ["a[^u]\n\n[^u]: Used\n\n[^n]: See [^u]\n", "a[^u]\n\n[^u]: Used\n\n[^n]: See [^u]\n"],
            ["[^a]: [x](/u)\n\n[x][r]\n\n[r]: /u\n", "[x][r]\n\n[^a]: [x](/u)\n\n[r]: /u\n"],
            ["[^a]: [x][r]\n\n[x](/u)\n\n[r]: /u\n", "[x](/u)\n\n[^a]: [x][r]\n\n[r]: /u\n"],
            ["[![a][i]][r]\n\n[i]: /img\n[r]: /u\n", "[![a][i]][r]\n\n[i]: /img\n\n[r]: /u\n"],
            ["[a<br>b][r]\n\n[r]: /u\n", "[a`<br>`{=html}b][r]\n\n[r]: /u\n"],
            ["[a <b>c][r]\n\n[r]: /u\n", "[a `<b>`{=html}c][r]\n\n[r]: /u\n"],
            ["[a<img src=\"/i\" alt=\"x\">b][r]\n\n[r]: /u\n", "[a`<img src=\"/i\" alt=\"x\">`{=html}b][r]\n\n[r]: /u\n"],
            ["[a\nb][r]\n\n[r]: /u\n", "[a\nb][r]\n\n[r]: /u\n"],
            ["[a  \nb][r]\n\n[r]: /u\n", "[a\\\nb][r]\n\n[r]: /u\n"],
            ["[a\n---][r]\n\n[r]: /u\n", "[a\n-\\--][r]\n\n[r]: /u\n"],
            ["[foo](not a link)\n\n[foo]: /url1\n", "[foo][](not a link)\n\n[foo]: /url1\n"],
            ["[x][ß]\n\n[SS]: /u\n", "[x][SS]\n\n[SS]: /u\n"],
            ["[ß]: /one\n[SS]: /two\n\n[x][SS]\n", "[x][ß]\n\n[ß]: /one\n"],
            ["[a *b* ][r]\n\n[r]: /u\n", "[a /b/ ][r]\n\n[r]: /u\n"],
            ["[ a *b*][r]\n\n[r]: /u\n", "[ a /b/][r]\n\n[r]: /u\n"],
            ["![a *b* ][r]\n\n[r]: /u\n", "![a b ][r]\n\n[r]: /u\n"],
            ["[a &amp; b ][r]\n\n[r]: /u\n", "[a & b ][r]\n\n[r]: /u\n"],
            ["[Foo]\n\n[foo]: /url \"title\"\n", "[Foo][foo]\n\n[foo]: /url \"title\"\n"],
            [
                "![foo *bar*]\n\n[foo *bar*]: train.jpg \"train & tracks\"\n",
                "![foo bar][foo *bar*]\n\n[foo *bar*]: train.jpg \"train & tracks\"\n",
            ],
            ["[Foo][]\n\n[foo]: /url\n", "[Foo][foo]\n\n[foo]: /url\n"],
            ["![Foo]\n\n[foo]: /i\n", "![Foo][foo]\n\n[foo]: /i\n"],
            ["[ß]\n\n[SS]: /u\n", "[ß][SS]\n\n[SS]: /u\n"],
            ["[t][r]\n\n[r]: <>\n", "[t]()\n"],
            ["[r]\n\n[r]: <>\n", "[r]()\n"],
            ["[t][r]\n\n[r]: <> \"ti\"\n", "[t]( \"ti\")\n"],
            ["![t][r]\n\n[r]: <>\n", "![t]()\n"],
            ["[t][r]\n\n[r]: <>\n[r]: /x\n", "[t]()\n"],
            // A definition-shaped line in code is text; an empty title may stand on the next line.
            ["```\n[r]: /ü\n```\n\n[x][r]\n\n[r]: /%C3%BC\n", "```\n[r]: /ü\n```\n\n[x][r]\n\n[r]: /%C3%BC\n"],
            ["    [r]: /ü\n\n[x][r]\n\n[r]: /%C3%BC\n", "```\n[r]: /ü\n```\n\n[x][r]\n\n[r]: /%C3%BC\n"],
            ["[x][r]\n\n[r]: /u\n  \"\"\n", "[x][r]\n\n[r]: /u \"\"\n"],
            // A definition that opens a quote or list item after a paragraph starts its own block.
            ["text\n> [r]: /ü\n>\n> [x][r]\n", "text\n\n> [x][r]\n\n[r]: /ü\n"],
            ["text\n> [r]: /u \"\"\n>\n> [x][r]\n", "text\n\n> [x][r]\n\n[r]: /u \"\"\n"],
            ["> text\n> [r]: /ü\n\n[x][r]\n\n[r]: /%C3%BC\n", "> text\n> [r]: /ü\n\n[x][r]\n\n[r]: /%C3%BC\n"],
            // Bare carriage returns end lines as line feeds do.
            ["[x][r]\r\r[r]: /ü\r", "[x][r]\n\n[r]: /ü\n"],
            ["[x][r]\r\r[r]: /u\r\"\"\r", "[x][r]\n\n[r]: /u \"\"\n"],
            // An angle autolink whose character references decode stays a link, as in carve-js.
            ["<https://e.test/?a&amp;b>\n", "[https://e.test/?a&b](https://e.test/?a&b)\n"],
        ];
    }

    #[DataProvider('referenceProvider')]
    public function testMatchesCarveJs(string $markdown, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testKeepsGeneratedReferenceAndAutolinkVariants(): void
    {
        for ($index = 0; $index < 300; $index++) {
            $label = 'r' . $index;
            $word = 'x' . $index;
            $href = 'https://e.test/' . $index;
            $prefix = ['', '> ', '- '][$index % 3];
            $link = match ($index % 4) {
                0 => "[{$word}][{$label}]",
                1 => "[{$word}][]",
                2 => "[{$word}]",
                default => "<{$href}>",
            };
            $definition = $index % 4 === 0 ? "[{$label}]: {$href}" : "[{$word}]: {$href}";
            $input = $index % 4 === 3 ? "{$prefix}{$link}\n" : "{$prefix}{$link}\n\n{$definition}\n";
            $this->assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source, $input);
        }
    }

    public function testKeepsEveryReferenceLinked(): void
    {
        $source = Carve::importDocument("a[^1]\n\n[^1]: [x][r]\n\n    [r]: <https://e>\n", ...Opts::import(['from' => 'gfm']))->source;

        $this->assertStringContainsString('<a href="https://e">x</a>', Carve::render($source));
    }
}
