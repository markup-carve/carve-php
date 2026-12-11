<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriterTicket6729Test extends TestCase
{
    /**
     * @return array<string, array{int, bool}>
     */
    public static function depths(): array
    {
        return [
            'well below cap' => [1, true],
            'one below cap' => [196, true],
            'at cap' => [197, false],
            'one past cap' => [198, false],
        ];
    }

    #[DataProvider('depths')]
    public function testWouldBeListLineRespectsBlockCap(int $quotes, bool $refused): void
    {
        $source = str_repeat('> ', $quotes) . "- *[x](u)\na `b\n- c` d\n";
        $result = Writer::formatWithDiagnostics($source);
        $codes = array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics);

        self::assertSame($refused ? ['structure-unspellable', 'field-unspellable'] : [], $codes);
        self::assertStringContainsString('- c` d', $result->source);
    }
}
