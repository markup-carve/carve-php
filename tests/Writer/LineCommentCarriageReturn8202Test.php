<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LineCommentCarriageReturn8202Test extends TestCase
{
    /**
     * Comment values ending in a lone carriage return in several containers.
     *
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'pipe-shaped paragraph' => ["| %%\r", '/children/0/children/1/value'],
            'ordinary paragraph' => ["text %%\r", '/children/0/children/1/value'],
            'quoted paragraph' => ["> text %%\r", '/children/0/children/0/children/1/value'],
            'list paragraph' => ["- text %%\r", '/children/0/children/0/children/0/children/1/value'],
        ];
    }

    #[DataProvider('cases')]
    public function testLoneCarriageReturnBelongsToCommentValue(string $source, string $path): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($path, $result->diagnostics[0]->path);
        self::assertSame('field-unspellable', $result->diagnostics[0]->code->value);
        self::assertCount(1, $result->diagnostics);
    }

    public function testCarriageReturnBeforeClosingCellPipeRemainsSpellable(): void
    {
        $source = "| %% x\r |\n";
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
