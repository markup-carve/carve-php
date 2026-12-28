<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (carve#8031): the closer chain of a repeated round runs on through the later text children of the node that
 * closed early, so the rounds do not grow with the number of such texts.
 */
final class CloserChain8031Test extends TestCase
{
    public function testWritesTheIssueReproduction(): void
    {
        WrittenAs::assert("{^{^\\^}^}\\^}{^x^}\\^}{^x^}\\^}^}\n", $this->written(2)['source']);
    }

    public function testEscapesTheClosersOfEveryLaterTextChild(): void
    {
        $written = $this->written(256);

        WrittenAs::assert('{^{^\\^}^}\\^}' . str_repeat('{^x^}\\^}', 256) . "^}\n", $written['source']);
        $this->assertSame(0, $written['losses']);
    }

    /**
     * @return array{source: string, losses: int}
     */
    private function written(int $n): array
    {
        $children = [['type' => 'superscript', 'children' => [['type' => 'text', 'value' => '^}']]]];
        for ($i = 0; $i < $n; $i++) {
            $children[] = ['type' => 'text', 'value' => '^}'];
            $children[] = ['type' => 'superscript', 'children' => [['type' => 'text', 'value' => 'x']]];
        }
        $children[] = ['type' => 'text', 'value' => '^}'];
        $outer = ['type' => 'superscript', 'children' => $children];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => [$outer]]]];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)));

        return ['source' => $written->source, 'losses' => count($written->diagnostics)];
    }
}
