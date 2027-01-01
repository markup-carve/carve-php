<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
                ['field-unspellable /extensions', 'field-unspellable /children/0/data'],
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
                ['field-unspellable /children/0/children/1/metadata'],
            ],
            'field of a text in a paragraph that lacks its role' => [
                '{"type":"paragraph","children":[{"type":"text","value":" ","lang":"de"},{"type":"strong","children":[]},'
                    . '{"type":"image","src":"/a","alt":"desc"}]}',
                " ![desc](/a)\n",
                [
                    'field-unspellable /children/0',
                    'field-unspellable /children/0/children/0/lang',
                    'field-unspellable /children/0/children/0/value',
                    'structure-unspellable /children/0/children/1',
                ],
            ],
            'children behind a written fallback' => [
                '{"type":"paragraph","children":[{"type":"text","value":"q "},'
                    . '{"type":"inline_extension","name":"carve.wiki","version":"1","attrs":{"classes":["c"]},'
                    . '"children":[{"type":"strong","children":[]}],"fallback":['
                    . '{"type":"text","value":"a"}]}]}',
                "q a\n",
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
     * C2-W-070: a strong with a strong in the children of an extension is braced, with the matcher and without it. The
     * content of a source whose node has no children is no descendant.
     */
    public function testStrongAroundAnExtension(): void
    {
        $options = Opts::of(['extensions' => ['carve.spoiler', 'carve.wiki']]);
        $lines = [
            '{*:spoiler[*b*]*}',
            '{*:spoiler[/*b*/]*}',
            '{/:spoiler[/b/]/}',
            '*:spoiler[b]*',
            '*:wiki[*b*]*',
            '*:spoiler[:wiki[*b*]]*',
            '*:spoiler[/:wiki[*b*]/ x]*',
            '{*:spoiler[:spoiler[*b*]]*}',
            '{*:spoiler[:wiki[*b*] *c*]*}',
            '*:spoiler[:other[:wiki[*b*]]]*',
        ];
        foreach ($lines as $line) {
            $source = $line . "\n";
            $tree = Carve::parse($source, $options);

            $this->assertSame($source, Carve::write($tree, $options));
            $this->assertSame($source, Carve::write(Carve::decodeTree(Carve::encodeTree($tree))));
        }
    }

    /**
     * C2-W-070: the children of the supplied node count, also where a transform made them unlike the source body.
     */
    #[TestWith(['{"type":"text","value":"b"}', '*b*', '*:box[*b*]*'])]
    #[TestWith(['{"type":"strong","children":[{"type":"text","value":"b"}]}', 'b', '{*:box[b]*}'])]
    public function testStrongAroundChildrenUnlikeTheSource(string $child, string $body, string $line): void
    {
        $tree = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.box","version":"1","required":false,"slots":[]}],'
            . '"children":[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"inline_extension","name":"x.box",'
            . '"version":"1","children":[' . $child . '],"fallback":[' . $child . '],'
            . '"source":{"form":"inline","name":"box","body":"' . $body . '"}}]}]}]}',
        );

        $this->assertSame($line . "\n", Carve::write($tree));
    }

    /**
     * C2-W-070: a group that differs from an earlier one only in the children of a supplied node, or in the place of that
     * node beside a core extension, is written anew.
     *
     * @param array<string> $groups The children of the extensions of each paragraph; `core` is one without a source.
     * @param array<string> $lines
     */
    #[TestWith([['text', 'strong'], ['*:box[b]*', '{*:box[b]*}']])]
    #[TestWith([['strong', 'text'], ['{*:box[b]*}', '*:box[b]*']])]
    #[TestWith([
        ['text strong', 'strong core', 'core strong'],
        ['*:box[b]* {*:box[b]*}', '{*:box[b]*} *:box[b]*', '*:box[b]* {*:box[b]*}'],
    ])]
    public function testLikeGroupsWithUnlikeChildren(array $groups, array $lines): void
    {
        $text = '{"type":"text","value":"b"}';
        $source = ',"source":{"form":"inline","name":"box","body":"b"}}';
        $extension = '{"type":"inline_extension","name":"x.box","version":"1","children":[%1$s],"fallback":[%1$s]' . $source;
        $extensions = [
            'text' => sprintf($extension, $text),
            'strong' => sprintf($extension, '{"type":"strong","children":[' . $text . ']}'),
            'core' => '{"type":"inline_extension","name":"box","children":[' . $text . ']}',
        ];
        $blocks = ['{"type":"paragraph","attrs":{"id":"a"},"children":[{"type":"text","value":"lead"}]}'];
        foreach ($groups as $group) {
            $strongs = array_map(
                static fn (string $kind): string => '{"type":"strong","children":[' . $extensions[$kind] . ']}',
                explode(' ', $group),
            );
            $blocks[] = '{"type":"paragraph","children":[' . implode(',{"type":"text","value":" "},', $strongs)
                . ',{"type":"text","value":" [a](b)"}]}';
        }
        $tree = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.box","version":"1","required":false,"slots":[]}],'
            . '"children":[' . implode(',', $blocks) . ']}',
        );

        $this->assertSame("{#a}\nlead\n\n" . implode(" \\[a](b)\n\n", $lines) . " \\[a](b)\n", Carve::write($tree));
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

    /**
     * C2-A-173: an entry keeps its range beside a node that is left out.
     */
    public function testAnEntryKeepsItsRange(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("[t][x]\n\n[x]: /a\n")), true, 512, JSON_THROW_ON_ERROR);
        $tree['children'][0]['children'][0]['href'] = '/b';
        $tree['children'][] = [

            'type' => 'paragraph',
            'children' => [
                ['type' => 'text', 'value' => 'q'], ['type' => 'strong', 'children' => []],
            ],
        ];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        $this->assertSame('/children/0/children/0/href', $written->diagnostics[0]->path);
        $this->assertSame(0, $written->diagnostics[0]->range?->startOffset);
        $this->assertSame(6, $written->diagnostics[0]->range->endOffset);
    }
}
