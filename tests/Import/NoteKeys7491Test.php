<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\HubImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// C2-M-091: a foreign note whose label no Carve footnote label can hold takes its number as the key (carve#7491).
final class NoteKeys7491Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function djotProvider(): array
    {
        return [
            'a called note' => ["n[^a %% b]\n\n[^a %% b]: x\n", "n[^1]\n\n[^1]: x\n"],
            'a note without a call' => ["n\n\n[^a %% b]: x\n", "n\n\n[^1]: x\n"],
            'a call without a note' => ["n[^a %% b]\n", "n[^1]\n\n[^1]: %%\n"],
            'a note called from a note' => [
                "n[^a]\n\n[^a]: y[^b %% c]\n\n[^b %% c]: x\n", "n[^a]\n\n[^a]: y[^2]\n\n[^2]: x\n",
            ],
            'a call in a table caption' => ["| a |\n\n^ c[^b %% c]\n\n[^b %% c]: x\n", "| a |\n^ c[^1]\n\n[^1]: x\n"],
            'a number another note uses' => [
                "n[^a %% b] m[^b %% c] o[^1] p[^3]\n\n[^a %% b]: w\n\n[^b %% c]: x\n\n[^1]: y\n\n[^3]: z\n",
                "n[^2] m[^4] o[^1] p[^3]\n\n[^2]: w\n\n[^4]: x\n\n[^1]: y\n\n[^3]: z\n",
            ],
            'a marker in code' => ["n[^a ` %% ` b]\n\n[^a ` %% ` b]: x\n", "n[^1]\n\n[^1]: x\n"],
            'a no-break space before the marker' => ["n[^a\u{A0}%% b]\n\n[^a\u{A0}%% b]: x\n", "n[^1]\n\n[^1]: x\n"],
            'a label that ends with a backslash' => ["n[^a\\]\n\n[^a\\]: x\n", "n[^1]\n\n[^1]: x\n"],
            'a label with an opening bracket' => ["n\n\n[^a [b]: x\n", "n\n\n[^1]: x\n"],
            'a blank label beside note 1' => ["n[^ ] m[^1]\n\n[^1]: y\n\n[^ ]: x\n", "n[^2] m[^1]\n\n[^1]: y\n\n[^2]: x\n"],
            'a marker glued to text' => ["n[^a%% b]\n\n[^a%% b]: x\n", "n[^a%% b]\n\n[^a%% b]: x\n"],
            'an escaped marker' => ["n[^a \\%% b]\n\n[^a \\%% b]: x\n", "n[^a \\%% b]\n\n[^a \\%% b]: x\n"],
            'a label named like an object member' => ["n[^constructor]\n\n[^constructor]: x\n", "n[^constructor]\n\n[^constructor]: x\n"],
        ];
    }

    #[DataProvider('djotProvider')]
    public function testDjot(string $input, string $source): void
    {
        $result = HubImporter::import($input, ImportFormat::Djot);

        $this->assertSame($source, $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: bool}>
     */
    public static function gfmProvider(): array
    {
        return [
            'a no-break space before the marker' => ["n[^a\u{A0}%%]\n\n[^a\u{A0}%%]: x\n", "n[^1]\n\n[^1]: x\n"],
            'the number as text' => ["n[^a\u{A0}%%] and [^1]\n\n[^a\u{A0}%%]: x\n", "n[^1] and \\[^1]\n\n[^1]: x\n"],
            'a label in an admonition title' => [
                ":::note[Head[^Note]]\nBody[^a\u{A0}%%]\n:::\n\n[^Note]: x\n\n[^a\u{A0}%%]: y\n",
                "::: note \"Head[^Note]\"\nBody[^2]\n:::\n\n[^Note]: x\n\n[^2]: y\n",
            ],
            'an inline note before it' => ["^[inline] n[^a\u{A0}%%]\n\n[^a\u{A0}%%]: x\n", "^[inline] n[^2]\n\n[^2]: x\n", true],
        ];
    }

    #[DataProvider('gfmProvider')]
    public function testGfm(string $input, string $source, bool $inlineFootnotes = false): void
    {
        $this->assertSame($source, HubImporter::import($input, ImportFormat::Gfm, inlineFootnotes: $inlineFootnotes)->source);
    }
}
