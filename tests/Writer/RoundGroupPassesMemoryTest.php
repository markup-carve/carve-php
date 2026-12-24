<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\TestCase;

/**
 * The passes kept for the lint round of C2-W-146 stay small beside the document, also where no round follows.
 */
final class RoundGroupPassesMemoryTest extends TestCase
{
    public function testLongGroupsAreNotKept(): void
    {
        $this->write(2, 10);
        $few = $this->peak(2, 8_200);
        $many = $this->peak(8, 8_200);

        // A further group takes 0.7 MB; its kept lines would add 0.37 MB.
        self::assertLessThan(6 * 870_000, $many - $few);
    }

    private function peak(int $quotes, int $lines): int
    {
        gc_collect_cycles();
        $used = memory_get_usage();
        memory_reset_peak_usage();
        $this->write($quotes, $lines);

        return memory_get_peak_usage() - $used;
    }

    private function write(int $quotes, int $lines): void
    {
        $blocks = [];
        for ($at = 0; $at < $quotes; $at++) {
            $blocks[] = new BlockQuote([new CodeBlock(str_repeat("line $at\n", $lines)), new Paragraph([new Text('> a')])]);
        }
        $written = (new WriteSession(new TextWriteContext()))->writeWithDiagnostics(new Document($blocks));
        self::assertSame([], $written->diagnostics);
    }
}
