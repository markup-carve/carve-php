<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// C2-W-055, C2-W-056: the label of a definition keeps its key (carve#7496).
final class WriterDefinitionLabel7496Test extends TestCase
{
    /**
     * @return array<array{string}>
     */
    public static function keptProvider(): array
    {
        return [
            ["[t][ ^x]\n\n[ ^x]: /o\n"],
            ["![t][ ^x]\n\n{.c}\n[ ^x]: /o \"T\"\n"],
            ["[ ^x][]\n\n[ ^x]: /o\n"],
            ["[t][ @x]\n\n[@x]: /o\n"],
            ["[t][a\\ ]\n\n[a\\ ]: /o\n"],
            ["[t][ ^x\\ ]\n\n[ ^x\\ ]: /o\n"],
            ["[t][a\\\\]\n\n[a\\\\]: /o\n"],
            ["x[^a\\ ]\n\n[^a\\ ]: n\n"],
            ["x[^a\\\\]\n\n[^a\\\\]: n\n"],
        ];
    }

    #[DataProvider('keptProvider')]
    public function testFormatReturnsTheSource(string $source): void
    {
        $this->assertSame($source, Carve::format($source));
    }

    public function testEveryKeyKeepsItsTree(): void
    {
        $atoms = ['^', '\\', 'x', ' '];
        foreach ($atoms as $a) {
            foreach ($atoms as $b) {
                foreach ($atoms as $c) {
                    foreach ([$a . $b . $c, ' ' . $a . $b . $c . ' '] as $key) {
                        $this->assertKeepsTree("[t][{$key}]\n\n[{$key}]: /o\n");
                        $this->assertKeepsTree("x[^{$key}]\n\n[^{$key}]: n\n");
                    }
                }
            }
        }
    }

    /**
     * @return array<array{string, string}>
     */
    public static function importProvider(): array
    {
        return [
            ['<p><a href="/o" data-carve-ref="^x">t</a></p>', "[t][ ^x]\n\n[ ^x]: /o\n"],
            ['<p>a <img src="/o" alt="t" data-carve-ref="^x"></p>', "a ![t][ ^x]\n\n[ ^x]: /o\n"],
            ['<p><a href="/o" data-carve-ref="a\\">t</a></p>', "[t][a\\ ]\n\n[a\\ ]: /o\n"],
        ];
    }

    #[DataProvider('importProvider')]
    public function testHtmlReferenceKeepsItsDefinition(string $html, string $source): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));
        $this->assertSame($source, $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    private function assertKeepsTree(string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::parse($source));
        $this->assertSame([], $written->diagnostics, $source);
        $this->assertTrue(TreeEquality::same(self::tree($source), self::tree($written->source)), $source);
        $this->assertSame(Carve::render($source), Carve::render(Carve::format($source)), $source);
    }

    /**
     * @return array<mixed>
     */
    private static function tree(string $source): array
    {
        $tree = json_decode(Engine::toJson($source), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($tree);
        unset($tree['srcByteLength']);

        return $tree;
    }
}
