<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The writer reads a readonly tree into the same arrays, key order included, as the engine encoder gives for its
 * engine form.
 */
class ReadonlyInputTest extends TestCase
{
    public function testEveryClauseInputReadsAsTheEncoderGives(): void
    {
        $cases = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/clause-cases.json'), true, 4096);
        $compared = 0;
        foreach ($cases['cases'] as $case) {
            $source = $case['input'] ?? null;
            if (!is_string($source)) {
                continue;
            }
            try {
                $document = Carve::parse($source);
            } catch (Throwable) {
                continue;
            }
            // A changed document has no remembered source, so its positions come from the nodes.
            foreach ([$document, $document->withSrcByteLength($document->srcByteLength)] as $tree) {
                $this->assertSame(self::encoded($tree), (new ReadonlyInput())->tree($tree), (string)$case['id']);
                $compared++;
            }
        }
        $this->assertGreaterThan(2000, $compared);
    }

    /**
     * Alone in its process: `nodes.json` decodes to most of the default 128M memory limit.
     */
    #[RunInSeparateProcess]
    public function testDecodedTreesReadAsTheEncoderGives(): void
    {
        $compared = 0;
        foreach (glob(dirname(__DIR__, 2) . '/spec/trees/*.json') ?: [] as $file) {
            if (basename($file) === 'refused.json') {
                continue;
            }
            $data = json_decode((string)file_get_contents($file), true);
            foreach ($data['trees'] ?? [] as $entry) {
                if (!isset($entry['tree'])) {
                    continue;
                }
                try {
                    $document = Carve::decodeTree((string)json_encode($entry['tree']));
                } catch (Throwable) {
                    continue;
                }
                $this->assertSame(self::encoded($document), (new ReadonlyInput())->tree($document), (string)$entry['id']);
                $compared++;
            }
        }
        $this->assertGreaterThan(50, $compared);
    }

    public function testBuiltTreesAndIntegralNumbersReadAsTheEncoderGives(): void
    {
        $document = new Document(
            children: [new Paragraph(children: [new Text(value: 'a')], attrs: new Attributes(id: 'x'))],
            astVersion: '3.0',
        );
        $metadata = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","metadata":{"fields":{"a":{"kind":"number","value":1}}},'
            . '"children":[{"type":"paragraph","children":[{"type":"text","value":"b"}]}]}',
        );

        $this->assertSame(self::encoded($document), (new ReadonlyInput())->tree($document));
        $this->assertSame(self::encoded($metadata), (new ReadonlyInput())->tree($metadata));
        $this->assertSame(Carve::write(Carve::parse("{#x}\na\n")), Carve::write($document));
    }

    /**
     * @return array<string, mixed>
     */
    private static function encoded(Document $document): array
    {
        return (new TreeEncoder())->encode(TypedTree::toInternal($document), TypedSources::origin($document)?->source);
    }
}
