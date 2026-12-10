<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\Kinds;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\TestCase;

final class WriterKindsTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "# Title

Some *strong* and /em/ text with [a link](u).

- one
- two

"
        . "| a | b |
|---|---|
|   | c |

> quote {^sup^}
";

    public function testWriterTreeHoldsKindsAsCases(): void
    {
        $tree = (new ReadonlyInput(kinds: true))->tree(Carve::parse(self::SOURCE, null, false));

        $this->assertSame(NodeType::Document, $tree['type']);
        $this->assertSame([], $this->stringKinds($tree));
    }

    public function testDecodedTreesKeepStringKinds(): void
    {
        $tree = (new ReadonlyInput())->tree(Carve::parse(self::SOURCE, null, false));

        $this->assertSame('document', $tree['type']);
        $this->assertNotSame([], $this->stringKinds($tree));
    }

    public function testBothFormsShareFingerprintAndEquality(): void
    {
        $cases = (new ReadonlyInput(kinds: true))->tree(Carve::parse(self::SOURCE, null, false));
        $strings = (new ReadonlyInput())->tree(Carve::parse(self::SOURCE, null, false));

        $this->assertSame(TreeEquality::fingerprint($strings), TreeEquality::fingerprint($cases));
        $this->assertTrue(TreeEquality::equal($strings, $cases));
        $this->assertTrue(TreeEquality::same($cases, (new ReadonlyInput(kinds: true))->tree(Carve::parse(self::SOURCE, null, false))));
        $this->assertTrue(TreeEquality::same($strings, $cases));
        $this->assertTrue(TreeEquality::same($cases, $strings));
    }

    public function testEntryConvertsNodesButNotPayloads(): void
    {
        $tree = [
            'type' => 'document',
            'children' => [
                ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]],
                ['type' => 'block_extension', 'name' => 'n', 'data' => ['type' => 'text', 'value' => 'payload']],
            ],
        ];

        $out = (new Kinds())->tree($tree);

        $this->assertSame(NodeType::Document, $out['type']);
        $this->assertSame(NodeType::Text, $out['children'][0]['children'][0]['type']);
        $this->assertSame('text', $out['children'][1]['data']['type']);
    }

    public function testDecodedJsonTreeWritesLikeTheParsedTree(): void
    {
        $parsed = Carve::parse(self::SOURCE);
        $json = json_decode(Carve::encodeTree($parsed), true);
        $this->assertIsArray($json);

        $this->assertSame(Carve::write($parsed), Carve::write(Opts::document($json)));
        $this->assertSame(Carve::format(self::SOURCE), Carve::write($parsed));
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<string>
     */
    private function stringKinds(array $node): array
    {
        $out = is_string($node['type'] ?? null) ? [$node['type']] : [];
        foreach ($node['children'] ?? [] as $child) {
            if (is_array($child)) {
                $out = [...$out, ...$this->stringKinds($child)];
            }
        }

        return $out;
    }
}
