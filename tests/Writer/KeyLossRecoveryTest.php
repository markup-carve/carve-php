<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-075: a write that loses a node and changes a reference key is still tried again without a loss.
 */
final class KeyLossRecoveryTest extends TestCase
{
    #[DataProvider('sources')]
    public function testReferenceBesideAPendingNoteKeepsItsSource(string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::parse($source));

        $this->assertSame($source . "\n", $written->source);
        $this->assertSame([], $written->diagnostics);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'behind a slash' => ['^[/^[[^a][^]\\[][]'];
        yield 'behind a slash and a star' => ['^[/*^[[^a][^]\\[][]'];
        yield 'two references' => ['^[\\]x ^[[^b][][^][^][]'];
    }
}
