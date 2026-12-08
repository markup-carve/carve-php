<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriterTicket6684Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function internalCarriageReturns(): array
    {
        return [
            'middle of destination' => ["[a](\rb)\n"],
            'empty label' => ["[](\r)\n"],
            'middle of paragraph' => ["before [a](x\ry) after\n"],
            'image destination' => ["![a](x\ry)\n"],
        ];
    }

    #[DataProvider('internalCarriageReturns')]
    public function testLoneCarriageReturnIsDestinationData(string $source): void
    {
        $parsed = Carve::parseWithLayout($source);
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
        $written = Carve::writeWithDiagnostics($parsed->tree, null, $parsed->layout);
        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
    }
}
