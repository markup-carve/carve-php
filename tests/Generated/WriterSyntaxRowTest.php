<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;
use WriterSyntaxRow;

final class WriterSyntaxRowTest extends TestCase
{
    public function testBareClassesFollowNodeOrder(): void
    {
        self::assertSame(9, Marks::BARE_CLASS[Marks::MARK_INDEX[ord('/')]]);
        self::assertSame(10, Marks::BARE_CLASS[Marks::MARK_INDEX[ord('*')]]);
    }

    public function testMissingNodeIsRejected(): void
    {
        require_once dirname(__DIR__, 2) . '/scripts/WriterSyntaxRow.php';
        $row = new WriterSyntaxRow((object)['mark' => '/'], 'delimiters.0');
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('delimiters.0.node');
        $row->text('node');
    }
}
