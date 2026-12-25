<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7678, carve#8517 (C2-A-040, C2-I-023, C2-W-117): every text that a line comment took or that lost its blanks
 * has a loss of its own.
 */
final class TextsBesideLosses7678Test extends TestCase
{
    /**
     * @return array<int, array{string, string, list<string>}>
     */
    public static function trees(): array
    {
        return [
            [
                '[{"type":"paragraph","children":[{"type":"text","value":"a"},{"type":"comment","form":"line","v'
                . 'alue":"hi"},{"type":"strong","children":[{"type":"text","value":"x"}]},{"type":"text","value":"'
                . 'y"}]}]',
                "a %% hi{*x*}y\n",
                [
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'field /children/0/children/2/children/0/value',
                    'field /children/0/children/3/value',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"text","value":"a"},{"type":"comment","form":"line","v'
                . 'alue":"note"},{"type":"text","value":"\\\\"},{"type":"text","value":"\\\\"}]}]',
                "a %% note\\\\\\\\\n",
                [
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/value',
                    'field /children/0/children/3/value',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"text","value":"a"},{"type":"comment","form":"line","v'
                . 'alue":"note"},{"type":"comment","form":"braced","value":"n"},{"type":"text","value":"x"},{"type'
                . '":"text","value":"y"}]}]',
                "a %% note{% n %}xy\n",
                [
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'field /children/0/children/3/value',
                    'field /children/0/children/4/value',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"text","value":"a"},{"type":"comment","form":"line","v'
                . 'alue":"hi\\n\\n"},{"type":"text","value":"x"},{"type":"text","value":"y"}]}]',
                "a %% hi  xy\n",
                [
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/value',
                    'field /children/0/children/3/value',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"text","value":"a"},{"type":"comment","form":"line","v'
                . 'alue":"hi"},{"type":"non_breaking_space"},{"type":"text","value":"x"},{"type":"text","value":" '
                . 'y"}]}]',
                "a %% hi\\ x y\n",
                [
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'field /children/0/children/3/value',
                    'field /children/0/children/4/value',
                ],
            ],
            [
                '[{"type":"table","columns":[{"type":"table_column"}],"children":[{"type":"table_body","children'
                . '":[{"type":"table_row","children":[{"type":"table_cell","header":false,"children":[{"type":"cel'
                . 'l_paragraph","children":[{"type":"text","value":"a\\nb"},{"type":"text","value":"c\\nd"}]}]}]}]}]'
                . '}]',
                "| a bc d |\n",
                [
                    'field /children/0/children/0/children/0/children/0/children/0/children/0/value',
                    'field /children/0/children/0/children/0/children/0/children/0/children/1/value',
                ],
            ],
            [
                '[{"type":"table","columns":[{"type":"table_column"}],"children":[{"type":"table_body","children'
                . '":[{"type":"table_row","children":[{"type":"table_cell","header":false,"children":[{"type":"cel'
                . 'l_paragraph","children":[{"type":"comment","form":"line","value":"n"},{"type":"text","value":"x'
                . '"},{"type":"soft_break"},{"type":"text","value":"y"}]}]}]}]}]}]',
                "| %% nx y |\n",
                [
                    'field /children/0/children/0/children/0/children/0/children/0/children/0/value',
                    'field /children/0/children/0/children/0/children/0/children/0/children/1/value',
                    'structure /children/0/children/0/children/0/children/0/children/0/children/2',
                    'field /children/0/children/0/children/0/children/0/children/0/children/3/value',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"citation_group","raw":"","children":[]},{"type":"text'
                . '","value":" "},{"type":"text","value":" "},{"type":"code","value":"k"}]}]',
                "  `k`\n",
                [
                    'structure /children/0/children/0',
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/value',
                ],
            ],
            [
                '[{"type":"paragraph","children":[]},{"type":"paragraph","children":[{"type":"text","value":" "}'
                . ',{"type":"text","value":" "},{"type":"code","value":"k"}]}]',
                "  `k`\n",
                [
                    'structure /children/0',
                    'field /children/1/children/0/value',
                    'field /children/1/children/1/value',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"text","value":" "},{"type":"text","value":" "},{"type'
                . '":"code","value":"k"}]}]',
                "  `k`\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                ],
            ],
            [
                '[{"type":"admonition","kind":"note","title":[{"type":"text","value":"a"},{"type":"comment","for'
                . 'm":"line","value":"note"},{"type":"text","value":"x"},{"type":"text","value":"y"}],"children":['
                . '{"type":"paragraph","children":[{"type":"text","value":"b"}]}]}]',
                "::: note \"a %% notexy\"\nb\n:::\n",
                [
                    'structure /children/0',
                    'field /children/0/title/1/value',
                    'field /children/0/title/2/value',
                    'field /children/0/title/3/value',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"}]},{"type":"paragraph","children":'
                . '[{"type":"text","value":"a"},{"type":"comment","form":"line","value":"note"},{"type":"text","va'
                . 'lue":"x"},{"type":"text","value":"y"}]}]',
                " a\n\na %% notexy\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/1/children/1/value',
                    'field /children/1/children/2/value',
                    'field /children/1/children/3/value',
                ],
            ],
        ];
    }

    /**
     * @param string $blocks
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('trees')]
    public function testEachChangedTextIsReported(string $blocks, string $source, array $losses): void
    {
        $children = json_decode($blocks, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($children);
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => $children];
        if (str_contains($blocks, 'ex.e')) {
            $tree['extensions'] = [['name' => 'ex.e', 'version' => '1', 'required' => false, 'slots' => []]];
        }
        $result = Writer::writeWithDiagnostics($tree);

        self::assertSame($source, $result->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $d): string => str_replace('-unspellable', '', $d->code->value) . ' ' . $d->path,
            $result->diagnostics,
        ));
    }
}
