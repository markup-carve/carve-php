<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\TestCase;

final class LineBlockPlusCommentMessageTest extends TestCase
{
    /**
     * CC-8663, C2-B-256: both parse paths name the plus that ended the comment block.
     */
    public function testBothParsesNameThePlus(): void
    {
        $source = "- ::: |\n %%%\n+\nx\n  :::\n";
        $message = static fn (Diagnostic $entry): string => $entry->message;
        $expected = [
            'The %%% comment fence opened here has no closing fence; a continuation marker on line 3 ends it. '
                . 'Add a closing %%% where the comment should stop.',
        ];

        self::assertSame($expected, array_map($message, Carve::parseWithDiagnostics($source)->diagnostics));
        self::assertSame($expected, array_map($message, Engine::parseWithDiagnostics($source)->diagnostics));
    }
}
