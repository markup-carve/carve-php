<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class SnippetInitialMarkTest extends TestCase
{
    public function testInitialMarkDoesNotOccupyAColumn(): void
    {
        foreach (['{$a #x}: a' => [3, 11], "{#x}\n" . '{$a}: a' => [8, 13]] as $line => $range) {
            $finding = Carve::lint("\u{FEFF}" . $line)[0];
            self::assertSame('snippet-definition-id', $finding->code->value);
            self::assertSame($range, [$finding->range?->startOffset, $finding->range?->endOffset]);
        }
        self::assertSame([], Carve::lint("x\u{FEFF}" . '{$a #x}: a'));
    }
}
