<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-075: a collapsed reference whose content holds attributes is written as its key spells them.
 */
final class CollapsedKeyAttributes7806Test extends TestCase
{
    #[DataProvider('sources')]
    public function testTheKeyKeepsTheSpellingOfItsAttributes(string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::parse($source . "\n"));

        $this->assertSame($source . "\n", $written->source);
        $this->assertSame([], $written->diagnostics);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'a strong and an open note label' => ['[*b*{a="b"}^[n] [^][]'];
        yield 'a reference' => ['[[a][b]{a="b"}[^][]'];
        yield 'a class and a value' => ['[`a`{.c x="y"}][]'];
        yield 'an id' => ['[*b*{#i x="y"}][]'];
        yield 'a language' => ['[*b*{lang="de"}][]'];
        yield 'in a nested node' => ['[a [b]{.k a="c"} [^][]'];
    }
}
