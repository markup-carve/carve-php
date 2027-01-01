<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8736, C2-W-117: a pair that holds only a ruby without pairs is left out, and both are reported.
 */
final class EmptyRubyInPair8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $strong = '{"type":"strong","children":[{"type":"ruby","pairs":[]}]}';
        $text = '{"type":"text","value":"a"}';

        yield 'alone' => [
            '{"type":"paragraph","children":[' . $strong . ']}',
            "\n",
            ['/children/0/children/0', '/children/0/children/0/children/0'],
        ];

        yield 'behind a text' => [
            '{"type":"paragraph","children":[' . $text . ',' . $strong . ']}',
            "a\n",
            ['/children/0/children/1', '/children/0/children/1/children/0'],
        ];

        yield 'with attributes' => [
            '{"type":"paragraph","children":[' . $text . ',{"type":"strong","attrs":{"classes":["c"]},"children":'
                . '[{"type":"ruby","pairs":[]}]},{"type":"text","value":"b"}]}',
            "ab\n",
            ['/children/0/children/1', '/children/0/children/1/children/0'],
        ];

        yield 'in an item' => [
            '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":['
                . '{"type":"list_item","children":[{"type":"paragraph","children":[' . $strong . ']}]},'
                . '{"type":"list_item","children":[{"type":"paragraph","children":[' . $text . ']}]}]}',
            "- %%\n- a\n",
            ['/children/0/children/0', '/children/0/children/0/children/0/children/0'],
        ];

        yield 'in a term' => [
            '{"type":"definition_list","children":[{"type":"definition_term","children":[' . $strong . ']},'
                . '{"type":"definition_description","children":[{"type":"paragraph","children":[' . $text . ']}]}]}',
            ":: %%\n: a\n",
            ['/children/0/children/0'],
        ];
    }

    /**
     * @param string $block
     * @param string $source
     * @param array<string> $paths
     */
    #[DataProvider('trees')]
    public function testSourceAndLosses(string $block, string $source, array $paths): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[' . $block . ']}');
        $written = Carve::writeWithDiagnostics($tree);

        self::assertSame($source, $written->source);
        self::assertSame(
            array_map(static fn (string $path): string => 'structure-unspellable ' . $path, $paths),
            array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }
}
