<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (carve#6787): a parsed source whose local brace escape gives a kind goes to the kind rounds, so `fmt` writes
 * what `write()` of the same tree writes.
 */
final class KindRounds6787Test extends TestCase
{
    public function testEscapesTheCaretBehindTheEscapedBrace(): void
    {
        $source = '{^\\{^^}{^{^{^^{^{^x^}^}^}^}^}^}';

        $this->assertSame("{^\\{\\^^}{^{^{^^{^{^x^}^}^}^}^}^}\n", Carve::format($source));
        $this->assertSame(Carve::write(Carve::parse($source)), Carve::format($source));
    }

    public function testKeepsTheFormThatAlreadyCarriesTheRounds(): void
    {
        $source = "{^\\{^^}{^{^{^^{^{^x^}^}^}^}^}^}^}\n";

        $this->assertSame($source, Carve::format($source));
    }
}
