<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A heading section reports each reserved carrier it cannot read.
 */
final class SectionCarrierReport7550Test extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function carriers(): iterable
    {
        yield 'list spacing' => ['data-carve-tight', ['import-carrier-ignored']];
        yield 'other list spacing' => ['data-carve-loose', ['import-carrier-ignored']];
        yield 'heading level belongs on heading' => ['data-carve-source-level="1"', ['import-carrier-ignored']];
        yield 'raw belongs on span' => ['data-carve-raw="html"', ['import-carrier-ignored']];
        yield 'snippet belongs on a single block' => ['data-carve-snippet="1:inline:$x"', ['import-carrier-ignored']];
        yield 'authored id' => ['data-carve-explicit-id', []];
        yield 'source marker' => ['data-carve-src="input"', []];
    }

    /**
     * @param string $carrier
     * @param list<string> $codes
     */
    #[DataProvider('carriers')]
    public function testSectionReportsOnlyUnsupportedCarriers(string $carrier, array $codes): void
    {
        $result = Carve::importDocument('<section id=a ' . $carrier . '><h1>T</h1></section>');

        self::assertSame("{#a}\n= T\n", $result->source);
        self::assertSame($codes, $result->codes());
    }

    public function testReportsOrdinaryAttributeAndUnsupportedCarrierIndependently(): void
    {
        $result = Carve::importDocument('<section id=a class=b data-carve-tight><h1>T</h1></section>');

        self::assertSame("{#a}\n= T\n", $result->source);
        self::assertSame(['import-attribute-dropped', 'import-carrier-ignored'], $result->codes());
        self::assertSame('Carrier data-carve-tight ignored: a section reads only the id carriers', $result->diagnostics[1]->message);
    }

    public function testNestedSectionReportsACarrierOnlyOnce(): void
    {
        $result = Carve::importDocument('<div><section id=a data-carve-snippet="1:inline:$x"><h1>T</h1></section></div>');

        self::assertSame(['import-carrier-ignored'], $result->codes());
        self::assertSame('Carrier data-carve-snippet ignored: a block use is read only from a paragraph', $result->diagnostics[0]->message);
    }
}
