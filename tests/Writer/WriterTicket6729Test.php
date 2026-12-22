<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriterTicket6729Test extends TestCase
{
    /**
     * @return array<string, array{int}>
     */
    public static function depths(): array
    {
        return [
            'well below cap' => [1],
            'one below cap' => [196],
            'at cap' => [197],
            'one past cap' => [198],
        ];
    }

    #[DataProvider('depths')]
    public function testWouldBeListLineRespectsBlockCap(int $quotes): void
    {
        $source = str_repeat('> ', $quotes) . "- *[x](u)\na `b\n- c` d\n";
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame([], $result->diagnostics);
        self::assertStringContainsString('- c` d', $result->source);
    }
}
