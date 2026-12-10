<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Inline\Scanner;
use PHPUnit\Framework\TestCase;

final class ScannerBareKindsTest extends TestCase
{
    public function testBareKindsFollowTheDelimiterTable(): void
    {
        $kinds = [];
        foreach (Tables::BARE_DELIMITERS as $mark => $type) {
            $kinds[$mark] = NodeType::from($type);
        }

        $this->assertSame($kinds, Scanner::BARE_KINDS);
    }
}
