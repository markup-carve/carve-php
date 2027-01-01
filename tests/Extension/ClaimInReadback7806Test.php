<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The writer reads back one block alone, and a claim in it still sees the definitions of the whole document.
 */
final class ClaimInReadback7806Test extends TestCase
{
    #[DataProvider('sources')]
    public function testAClaimThatRefersToADefinitionKeepsTheEscapesAroundIt(string $definition, string $claim): void
    {
        $options = Opts::of(['extensions' => ['carve.term']]);

        $written = Carve::formatWithDiagnostics($definition . "\n\n^ a " . $claim . "\n", $options);

        $this->assertSame($definition . "\n\n\\^ a " . $claim . "\n", $written->source);
        $this->assertSame([], $written->diagnostics);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        yield 'an abbreviation' => ['*[x]: y', ':term[x]'];
        yield 'a link' => ['[a]: u', ':term[[a]]'];
    }
}
