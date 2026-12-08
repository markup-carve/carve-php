<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#5691, C2-W-088: a bracket pair at the end of a text is continued by the node behind it only where that
 * node is written starting with `(`, `[` or `{`; before a line comment it stays bare.
 */
final class BracketBeforeNodeTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function unchanged(): array
    {
        return [
            'line comment' => ["a [x] %% c\n"],
            'empty task box shape' => ["a - [ ] %% c\n"],
            'in a quote' => ["> a -[x] %% c\n"],
        ];
    }

    #[DataProvider('unchanged')]
    public function testWritesBackUnchanged(string $input): void
    {
        $sidecar = Engine::formatWithDiagnostics($input);
        $this->assertSame($input, $sidecar->source);
        $this->assertSame([], $sidecar->diagnostics);
        $this->assertSame($input, Engine::format($input, ['normalize' => true]));
        $this->assertSame($input, Engine::write(Engine::parse($input)));
    }

    public function testBracketBeforeASpanReadsBack(): void
    {
        $text = ['type' => 'text', 'value' => 'a [x]'];
        $span = ['type' => 'span', 'children' => [['type' => 'text', 'value' => 'b']], 'attrs' => ['classes' => ['c']]];
        $tree = ['type' => 'document', 'children' => [['type' => 'paragraph', 'children' => [$text, $span]]]];

        $result = Engine::writeWithDiagnostics($tree);
        $this->assertSame([], $result->diagnostics);
        $read = json_decode(Engine::toJson($result->source), true)['children'][0]['children'];
        $this->assertSame(['text', 'span'], array_column($read, 'type'));
        $this->assertSame('a [x]', $read[0]['value']);
    }
}
