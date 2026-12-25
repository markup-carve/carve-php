<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8524 (C2-W-069): a pair whose content closes it early is braced, as the content of a lost node, a raw citation or
 * a ruby takes no backslash.
 */
final class EarlyClosedPair8524Test extends TestCase
{
    /**
     * @return array<int, array{string, string, list<string>}>
     */
    public static function trees(): array
    {
        return [
            [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"citation_group","raw":"x'
                . '*","children":[]},{"type":"strike","children":[{"type":"text","value":"} z"}]}]}]}]',
                "{*x*{~} z~}*}\n",
                [
                    'structure /children/0/children/0/children/0',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"ruby","pairs":[{"type":"'
                . 'ruby_pair","base":[{"type":"text","value":"x"}],"annotation":[{"type":"text","value":"y*"}]}]},'
                . '{"type":"text","value":"} z"}]}]}]',
                "{*x(y*)} z*}\n",
                [
                    'structure /children/0/children/0/children/0',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"citation_group","raw":"x'
                . '* y \\\\","children":[]},{"type":"emphasis","children":[]},{"type":"citation_group","raw":"*","ch'
                . 'ildren":[]},{"type":"citation_group","raw":"} z","children":[]}]}]}]',
                "{*x* y \\*} z*}\n",
                [
                    'structure /children/0/children/0/children/0',
                    'structure /children/0/children/0/children/1',
                    'structure /children/0/children/0/children/2',
                    'structure /children/0/children/0/children/3',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"citation_group","raw":"x'
                . '* y \\\\","children":[]},{"type":"citation_group","raw":"*","children":[]},{"type":"emphasis","ch'
                . 'ildren":[]},{"type":"citation_group","raw":"} z","children":[]}]}]}]',
                "{*x* y \\*} z*}\n",
                [
                    'structure /children/0/children/0/children/0',
                    'structure /children/0/children/0/children/1',
                    'structure /children/0/children/0/children/2',
                    'structure /children/0/children/0/children/3',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"citation_group","raw":"x'
                . '* y `a*","children":[]},{"type":"emphasis","children":[]},{"type":"citation_group","raw":"}b` z'
                . '","children":[]}]}]}]',
                "{*x* y `a*}b` z*}\n",
                [
                    'structure /children/0/children/0/children/0',
                    'structure /children/0/children/0/children/1',
                    'structure /children/0/children/0/children/2',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"inline_extension","name"'
                . ':"ex.e","version":"1","children":[],"fallback":[{"type":"text","value":"x*(y)"}]}]}]}]',
                "{*x*(y)*}\n",
                [
                    'structure /children/0/children/0/children/0',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"ruby","pairs":[{"type":"'
                . 'ruby_pair","base":[{"type":"text","value":"x/"}],"annotation":[{"type":"text","value":"y"}]}]}]'
                . '}]}]',
                "*x/(y)*\n",
                [
                    'structure /children/0/children/0/children/0',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"citation_group","raw":"x'
                . '*","children":[]},{"type":"citation_group","raw":"} z","children":[]}]}]}]',
                "*x*} z*\n",
                [
                    'structure /children/0/children/0/children/0',
                    'structure /children/0/children/0/children/1',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"citation_group","raw":"x'
                . '\\\\* y**} z","children":[]}]}]}]',
                "*x\\* y**} z*\n",
                [
                    'structure /children/0/children/0/children/0',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"emphasis","children":[{"type":"ruby","pairs":[{"type"'
                . ':"ruby_pair","base":[{"type":"text","value":"x/"}],"annotation":[{"type":"text","value":"y"}]}]'
                . '},{"type":"text","value":"z"}]}]}]',
                "{/x/(y)z/}\n",
                [
                    'structure /children/0/children/0/children/0',
                ],
            ],
            [
                '[{"type":"paragraph","children":[{"type":"text","value":"a "},{"type":"strong","children":[{"ty'
                . 'pe":"small_caps","children":[{"type":"text","value":"x*"}]},{"type":"text","value":" y"}]}]}]',
                "a {*x* y*}\n",
                [
                    'structure /children/0/children/1/children/0',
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
    public function testAPairThatItsContentClosesIsBraced(string $blocks, string $source, array $losses): void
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
