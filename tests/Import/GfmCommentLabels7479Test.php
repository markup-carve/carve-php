<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7479: `%%` after whitespace starts a comment inside a label too (C2-I-077), so its references stay inline.
final class GfmCommentLabels7479Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function labelProvider(): array
    {
        return [
            'a shortcut and a full reference' => ["[a %% b] and [t][a %% b]\n\n[a %% b]: /o\n", "[a \\%% b](/o) and [t](/o)\n"],
            'a collapsed reference with a title' => ["[a %% b][]\n\n[a %% b]: /o \"T\"\n", "[a \\%% b](/o \"T\")\n"],
            'images' => ["![a %% b] and ![t][a %% b]\n\n[a %% b]: /o\n", "![a %% b](/o) and ![t](/o)\n"],
            'a label that ends with the marker' => ["[t][a %%]\n\n[a %%]: /o\n", "[t](/o)\n"],
            'a label wrapped before the marker' => ["[t][a\n%% b]\n\n[a %% b]: /o\n", "[t](/o)\n"],
            'an escaped marker' => ["[t][a \\%% b]\n\n[a \\%% b]: /o\n", "[t](/o)\n"],
            'a no-break space before the marker' => ["[t][a&nbsp;%% b]\n\n[a&nbsp;%% b]: /o\n", "[t](/o)\n"],
            'a marker in code' => ["[t][a ` %% ` b]\n\n[a ` %% ` b]: /o\n", "[t](/o)\n"],
            'an unused definition' => ["x\n\n[a %% b]: /o\n", "x\n"],
            'a marker glued to text' => [
                "[a%% b] and [t][a%% b]\n\n[a%% b]: /o\n",
                "[a%% b] and [t][a%% b]\n\n[a%% b]: /o\n",
            ],
            'a marker at the start' => [
                "[%% b] and [t][%% b]\n\n[%% b]: /o\n",
                "[%% b] and [t][%% b]\n\n[%% b]: /o\n",
            ],
        ];
    }

    #[DataProvider('labelProvider')]
    public function testWritesAReferenceToACommentLabelInline(string $input, string $expected): void
    {
        foreach (['gfm', 'markdown'] as $from) {
            $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => $from]))->source, $from);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function gfmProvider(): array
    {
        return [
            'a reference in a note' => ["a[^n]\n\n[^n]: see [t][a %% b]\n\n[a %% b]: /o\n", "a[^n]\n\n[^n]: see [t](/o)\n"],
            'references in a table' => [
                "| [a %% b] | [t][a %% b] |\n|---|---|\n\n[a %% b]: /o\n",
                "|= [a \\%% b](/o) |= [t](/o) |\n",
            ],
        ];
    }

    #[DataProvider('gfmProvider')]
    public function testWritesAReferenceInGfmContainersInline(string $input, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}
