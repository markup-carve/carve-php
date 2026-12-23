<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-088: the text beside a node that no source holds is escaped as in the tree without that node.
 */
final class TextBesideLostNode8556Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function cases(): array
    {
        return [
            'tick behind a code span and a lost node' => [
                '{"type":"code","value":"c"},{"type":"strong","children":[]},{"type":"text","value":"`"}',
                "`c`\\`\n",
                ['structure-unspellable /children/0/children/1'],
            ],
            'lost nodes around a code span' => [
                '{"type":"strong","children":[]},{"type":"code","value":"c"},{"type":"strong","children":[]},'
                    . '{"type":"text","value":"`"}',
                "`c`\\`\n",
                ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/0/children/2'],
            ],
            'lost nodes around colons' => [
                '{"type":"strong","children":[]},{"type":"text","value":"::"},{"type":"strong","children":[]},'
                    . '{"type":"text","value":"wiki[x]"}',
                "\\:\\:wiki[x]\n",
                ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/0/children/2'],
            ],
            'lost node before colons' => [
                '{"type":"strong","children":[]},{"type":"text","value":"::wiki[x]"}',
                "\\:\\:wiki[x]\n",
                ['structure-unspellable /children/0/children/0'],
            ],
        ];
    }

    /**
     * @param string $children The JSON of the inline content of the paragraph.
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('cases')]
    public function testWrites(string $children, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[' . $children . ']}]}',
        ));

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }
}
