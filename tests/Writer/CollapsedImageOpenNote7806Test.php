<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-075, C2-W-088: the alt of a collapsed image keeps the spelling of its key, also where it holds an open note.
 */
final class CollapsedImageOpenNote7806Test extends TestCase
{
    #[DataProvider('images')]
    public function testATreeIsWrittenWithTheBareKey(string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::parse($source . "\n"));

        $this->assertSame($source . "\n", $written->source);
        $this->assertSame([], $written->diagnostics);
    }

    #[DataProvider('images')]
    public function testALostCarriageReturnBehindItLeavesTheKey(string $source): void
    {
        $written = Carve::formatWithDiagnostics($source . "\r");

        $this->assertSame($source . "\r\n", $written->source);
        $this->assertSame(
            ['/children/0', '/children/0/children/1/value'],
            array_map(static fn ($entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function images(): iterable
    {
        yield 'an open note' => ['![ ^[[^][^][]'];
        yield 'a percent pair and an open note' => ['![ %%^[[^][^][]'];
    }
}
