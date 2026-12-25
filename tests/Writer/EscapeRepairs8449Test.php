<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-125: the escapes of the bulk candidate behind a construct that moves a line or an opener.
 */
final class EscapeRepairs8449Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function formats(): array
    {
        return [
            // carve#8444
            'literal attribute behind a dash' => ['*--{k="v"\}\*', "\\*--\\{k=\"v\"}*\n"],
            'literal attribute behind an ellipsis' => ['*...{k="v"\}\*', "\\*...\\{k=\"v\"}*\n"],
            // carve#8449
            'opener behind a marker below a code span' => ["> - `\n`\n- >", "> - `\n>   `\n>   \\- \\>\n"],
            'heading behind a marker below math' => ["> - $`\n`\n- # h", "> - $`\n>   `\n>   \\- \\# h\n"],
            'marker behind a marker below a braced comment' => ["> - {% a\nb %}\n- - b", "> - {% a\n>   b %}\n>   \\- \\- b\n"],
            'code span inside strong' => ["> - *`\n`*\n- - b", "> - *`\n>   `*\n>   \\- \\- b\n"],
            'letters behind the marker' => ["> - `\n`\n- a", "> - `\n>   `\n>   \\- a\n"],
            'lazy hash below the marker of a note' => ["[^x]: n`\n`\n- >\n#", "[^x]: n`\n  `\n  \\- \\>\n  #\n"],
            'rows behind a wrapped comment' => [
                "> \\# x\n>\n> {% a\n> b %}\n> \\|x|\n> |\n",
                "> \\# x\n>\n> {% a\n> b %}\n> \\|x|\n> \\|\n",
            ],
            // carve#8456
            'marker behind a quote below an attribute line' => ["{a}\n [x]: u\n>\n> - a", "{a}\n\\[x]: u\n\\>\n\\> \\- a\n"],
            'heading behind a quote below two attribute lines' => [
                "{a}\n{b}\n [x]: u\n>\n> # a",
                "{a b}\n\\[x]: u\n\\>\n\\> \\# a\n",
            ],
            'paragraph below an attribute line' => ["{a}\n- x\n\n{b}\ny\n- >", "{a}\n- x\n\n{b}\ny\n- >\n"],
            // carve#8457
            'tag in a continued cell' => ["|#x|\n+\\{#a}|", "| #x |\n+ \\{#a} |\n"],
            'smart quotes in a continued cell' => ["|#x|\n+\\{k=\"v\"}|", "| #x |\n+ \\{k=\"v\"} |\n"],
            // carve#8458
            'link that opens at its label' => ['^[[\[]()', "^\\[[\\[]()\n"],
            'link that opens at its label behind a backtick' => ['^[`[\[x]()', "^\\[`[\\[x]()\n"],
            'every bracket of the block' => ['a [ b [\[x](/u) [r]', "a \\[ b [\\[x](/u) \\[r]\n"],
            'no text before the link' => ['[\[][l][m]', "[\\[][l][m]\n"],
            // carve#8459
            'closer behind a lazy reference' => [":::\n> - [\n- ][]", ":::\n> - [\n- ][]\n:::\n"],
            'closer behind a lazy reference and a line feed' => [":::\n> - [\n- ][]\n", ":::\n> - [\n- ][]\n:::\n"],
            'closer behind a lazy image' => [":::\n> - ![\n- ][]", ":::\n> - ![\n- ][]\n:::\n"],
            'closer behind a lazy label' => [":::\n> - x [a\n- ][]", ":::\n> - x [a\n- ][]\n:::\n"],
            'closer inside a quote' => ["> :::\n> > - [\nb\n- ][]", "> :::\n> > - [\nb\n- ][]\n> :::\n"],
            'two closers' => [":::: a\n::: b\n> - [\n- ][]", ":::: a\n::: b\n> - [\n- ][]\n:::\n::::\n"],
        ];
    }

    #[DataProvider('formats')]
    public function testFormatPlacesTheRepairsAndKeepsTheTree(string $source, string $expected): void
    {
        $this->assertSame($expected, Carve::format($source));
        $this->assertSame($expected, Carve::format($expected));
        $this->assertSame(Carve::render($source), Carve::render($expected));
    }
}
