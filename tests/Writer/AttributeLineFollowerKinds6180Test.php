<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6180, C2-W-088: bare, an attribute line attaches to the block below it, which then starts on the attribute
 * line; a block that starts on a later line reports its own line kind in the same round. Extends 0.1.18
 * tests/TestCase/Converter/ABlockOpenerInImportedTextIsEscapedTest.php to text that goes on below the attribute line.
 */
final class AttributeLineFollowerKinds6180Test extends TestCase
{
    /**
     * @return array<string, array{array<string>, string}>
     */
    public static function linesProvider(): array
    {
        return [
            'bullets' => [['{loose}', '- a', '- b'], "\\{loose}\n\\- a\n\\- b\n"],
            'one bullet' => [['{.x}', '* a'], "\\{.x}\n\\* a\n"],
            'ordered' => [['{loose}', '1. a'], "\\{loose}\n1\\. a\n"],
            'ordered letters' => [['{loose}', 'a) x', 'b) y'], "\\{loose}\na\\) x\nb\\) y\n"],
            'second heading' => [['{loose}', '# a', '# b'], "\\{loose}\n\\# a\n\\# b\n"],
            'one heading' => [['{loose}', '# a'], "\\{loose}\n# a\n"],
            'second definition' => [['{.x}', '[a]: /u', '[a]: /u'], "\\{.x}\n\\[a]: /u\n\\[a]: /u\n"],
            'quote' => [['{loose}', '> a', '> b'], "\\{loose}\n\\> a\n\\> b\n"],
        ];
    }

    /**
     * @param array<string> $lines
     * @param string $expected
     */
    #[DataProvider('linesProvider')]
    public function testFollowerLinesTakeTheirKinds(array $lines, string $expected): void
    {
        $children = [];
        foreach ($lines as $at => $line) {
            if ($at > 0) {
                $children[] = ['type' => 'soft_break'];
            }
            $children[] = ['type' => 'text', 'value' => $line];
        }
        $tree = ['type' => 'document', 'children' => [['type' => 'paragraph', 'children' => $children]]];

        self::assertSame($expected, Writer::write($tree));
    }

    public function testHtmlImportEscapesTheMarkerLines(): void
    {
        self::assertSame(
            "\\{loose}\n\\- a\n\\- b\n",
            Carve::importDocument("<p>{loose}\n- a\n- b</p>", ...Opts::import(['from' => 'html']))->source,
        );
    }
}
