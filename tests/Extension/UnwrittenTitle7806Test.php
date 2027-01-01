<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-087, C2-X-032: the title of a claimed list table that no renderer writes takes no note number.
 */
final class UnwrittenTitle7806Test extends TestCase
{
    /**
     * @param string $source
     * @param list<string> $ids The note marks and notes of the page.
     */
    #[DataProvider('sources')]
    public function testTheTitleTakesNoNumber(string $source, array $ids): void
    {
        $options = new Options(extensions: ListTable::bundle()->withoutRenderers()->definitions());
        $html = Carve::render($source, $options);

        preg_match_all('/ id="([^"]+)"/', $html, $found);
        self::assertSame($ids, $found[1]);
        self::assertSame(Engine::renderWithDiagnostics($source, $options)->html, $html);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function sources(): iterable
    {
        yield 'inline footnote' => ["::: list-table \"x^[n]\"\n- - pre x^[m] post\n:::\n", ['fnref1', 'fn1']];
        yield 'footnote reference' => [
            "::: list-table \"x[^n]\"\n- - a\n:::\n\nx[^m]\n\n[^n]: N\n\n[^m]: M\n", ['fnref1', 'fn1'],
        ];

        yield 'note of the cells alone' => ["::: list-table \"x\"\n- - a^[n]\n  - b^[m]\n:::\n", ['fnref1', 'fnref2', 'fn1', 'fn2']];
    }

    public function testAWrittenTitleKeepsItsNumber(): void
    {
        $options = new Options(extensions: ListTable::bundle()->definitions());

        $html = Carve::render("::: list-table \"x^[n]\"\n- - pre x^[m] post\n:::\n", $options);

        self::assertStringContainsString('<sup>2</sup></a> post', $html);
    }
}
