<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-A-193: a node that the read-back cannot match hides no loss of another node, and dropped `data` is
 * reported at its path.
 */
final class HiddenLosses7689Test extends TestCase
{
    /**
     * @var string An extension without a source form, so its fallback is written.
     */
    private const LOST = '{"type":"inline_extension","name":"carve.wiki","version":"1","props":{"target":"a"},'
        . '"children":[],"fallback":[{"type":"text","value":"a"}]}';

    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function cases(): array
    {
        return [
            'data beside a lost extension' => [
                '{"type":"paragraph","children":[{"type":"text","value":"d"}],"data":{"carve.wiki":1}},'
                    . '{"type":"paragraph","children":[{"type":"text","value":"A"},' . self::LOST . ',{"type":"text","value":"B"}]}',
                "d\n\nAaB\n",
                ['field-unspellable /children/0/data', 'structure-unspellable /children/1/children/1'],
            ],
            'data alone' => [
                '{"type":"paragraph","children":[{"type":"text","value":"d"}],"data":{"carve.wiki":1}}',
                "d\n",
                ['field-unspellable /children/0/data'],
            ],
            'metadata beside a block without a source' => [
                '{"type":"paragraph","children":[{"type":"text","value":"d"}],"metadata":{"title":[{"type":"text","value":"q"}]}},'
                    . '{"type":"block_extension","name":"carve.foo","version":"1","children":[],"fallback":['
                    . '{"type":"paragraph","children":[{"type":"text","value":"q"}]}]}',
                "d\n\nq\n",
                ['field-unspellable /children/0/metadata', 'structure-unspellable /children/1'],
            ],
            'data in a written fallback' => [
                '{"type":"paragraph","children":[{"type":"text","value":"A"},'
                    . '{"type":"inline_extension","name":"carve.wiki","version":"1","children":[],"fallback":['
                    . '{"type":"text","value":"q","data":{"carve.wiki":1}}]}]}',
                "Aq\n",
                ['structure-unspellable /children/0/children/1', 'field-unspellable /children/0/children/1/fallback/0/data'],
            ],
            'metadata of an empty text' => [
                '{"type":"paragraph","children":[{"type":"text","value":"x"},'
                    . '{"type":"text","value":"","metadata":{"title":[{"type":"text","value":"q"}]}}]}',
                "x\n",
                ['structure-unspellable /children/0'],
            ],
            'children behind a written fallback' => [
                '{"type":"paragraph","children":[{"type":"text","value":"q "},'
                    . '{"type":"inline_extension","name":"carve.wiki","version":"1","attrs":{"classes":["c"]},'
                    . '"children":[{"type":"strong","children":[]}],"fallback":['
                    . '{"type":"text","value":"a"}]}]}',
                "q a{.c}\n",
                ['structure-unspellable /children/0/children/1'],
            ],
            'mention beside an extension without a source' => [
                '{"type":"paragraph","children":[{"type":"text","value":"A"},'
                    . '{"type":"mention","kind":"user","target":"ann"},' . self::LOST . ']}',
                "A@anna\n",
                ['structure-unspellable /children/0/children/1', 'structure-unspellable /children/0/children/2'],
            ],
        ];
    }

    /**
     * @param string $children The JSON of the blocks of the document.
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('cases')]
    public function testWrites(string $children, string $source, array $losses): void
    {
        preg_match_all('/"(carve\.\w+)"/', $children, $found);
        $declared = array_map(
            static fn (string $name): array => ['name' => $name, 'version' => '1', 'required' => false, 'slots' => []],
            array_values(array_unique($found[1])),
        );
        $tree = Carve::decodeTree(sprintf(
            '{"type":"document","astVersion":"3.0",%s"children":[%s]}',
            $declared === [] ? '' : '"extensions":' . json_encode($declared, JSON_THROW_ON_ERROR) . ',',
            $children,
        ));
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    /**
     * C2-W-070: the pair around a source that reads back stays bare with the matcher and without it.
     */
    public function testStrongAroundASpoiler(): void
    {
        $options = Opts::of(['extensions' => ['carve.spoiler']]);
        $source = "*:spoiler[*b*]*\n";
        $tree = Carve::parse($source, $options);

        $this->assertSame($source, Carve::write($tree, $options));
        $this->assertSame($source, Carve::write(Carve::decodeTree(Carve::encodeTree($tree))));
    }

    /**
     * C2-X-049: the attributes of a source that does not read back go with it.
     */
    public function testARejectedSourceLeavesNoAttributeBlock(): void
    {
        $options = Opts::of(['extensions' => ['carve.wiki']]);
        $json = Carve::encodeTree(Carve::parse(':wiki[a]{.x}', $options));
        $tree = Carve::decodeTree(str_replace('"name":"carve.wiki","pos"', '"data":{"carve.wiki":1},"name":"carve.wiki","pos"', $json));
        $written = Carve::writeWithDiagnostics($tree, $options);

        $this->assertSame("a\n", $written->source);
        $this->assertCount(1, $written->diagnostics);
    }
}
