<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// C2-H-185, C2-H-192: the destination of an HTML reference carrier (carve#7510).
final class EmptyReference7510Test extends TestCase
{
    /**
     * @var string
     */
    private const IGNORED = 'import-carrier-ignored';

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    private function assertImport(string $html, string $source, array $codes = []): void
    {
        $result = HtmlImporter::import($html);

        $this->assertSame($source, $result->source, $html);
        $this->assertSame($codes, $result->codes(), $html);
        $this->assertNotNull($result->tree);
        $this->assertSame(Carve::render($source), Carve::render($result->tree), $html);
    }

    /**
     * @return array<array{string, string}>
     */
    public static function emptyProvider(): array
    {
        return [
            ['<a href="" data-carve-ref="k">t</a>', '[t]()'],
            ['<a href=" " title="T" data-carve-ref="k">t</a>', '[t]( "T")'],
            ['<a href="" data-carve-ref="k" data-carve-ref-collapsed>k</a>', '[k]()'],
            ['<img src="" alt="t" data-carve-ref="k">', '![t]()'],
            ['<img src="" alt="k" data-carve-ref="k" data-carve-ref-shortcut>', '![k]()'],
        ];
    }

    #[DataProvider('emptyProvider')]
    public function testIgnoresACarrierThatWouldDefineItsKeyWithAnEmptyDestination(string $html, string $source): void
    {
        $this->assertImport("<p>x $html</p>", "x $source\n", [self::IGNORED]);
    }

    public function testReadsTheRenderOfAReferenceWhoseDestinationIsDenied(): void
    {
        $html = Carve::render("[t][k] ![i][k] [k][]\n\n[k]: javascript:a\n", ...Opts::render(['roundtrip' => true]));
        $this->assertImport($html, "[t]() ![i]() [k]()\n", [self::IGNORED, self::IGNORED, self::IGNORED]);
    }

    public function testLetsTheNextElementWithADestinationDefineTheKey(): void
    {
        $html = '<p><a href="" data-carve-ref="k">t</a> <a href="/o" data-carve-ref="k">u</a></p>';
        $this->assertImport($html, "[t]() [u][k]\n\n[k]: /o\n", [self::IGNORED]);
    }

    public function testKeepsAReferenceWithoutADestinationAttribute(): void
    {
        $result = HtmlImporter::import('<p>x <a data-carve-ref="k">t</a></p>');
        $this->assertSame("x [t][k]\n", $result->source);
        $this->assertSame([], $result->codes());
    }

    /**
     * @return array<array{string}>
     */
    public static function laterProvider(): array
    {
        return [['/v'], [''], ['#v w']];
    }

    #[DataProvider('laterProvider')]
    public function testALaterElementDoesNotReadItsOwnDestination(string $url): void
    {
        $html = "<p><a href=\"/u\" data-carve-ref=\"r\">a</a> <a href=\"$url\" data-carve-ref=\"r\">b</a>"
            . " <img src=\"$url\" alt=\"c\" data-carve-ref=\"r\"></p>";
        $this->assertImport($html, "[a][r] [b][r] ![c][r]\n\n[r]: /u\n");
    }

    public function testSpellsAFragmentWithASpaceInTheDefinitionAndEachReference(): void
    {
        $html = '<p><a href="#a b" data-carve-ref="k">a</a> <img src="/v" alt="b" data-carve-ref="k"></p>';
        $this->assertImport($html, "[a][k] ![b][k]\n\n[k]: #a%20b\n");
    }

    public function testReadsItsOwnDestinationWhereTheCarrierIsIgnored(): void
    {
        $links = '<a href="/o" data-carve-ref="a[b">t</a> <a href="/p" data-carve-ref="a[b">t</a>';
        $html = "<p>$links <img src=\"/q\" alt=\"z\" data-carve-ref=\"a[b\"></p>";
        $this->assertImport($html, "[t](/o) [t](/p) ![z](/q)\n", [self::IGNORED, self::IGNORED, self::IGNORED]);
    }
}
