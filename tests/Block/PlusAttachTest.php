<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlusAttachTest extends TestCase
{
    /**
     * C2-B-242, C2-B-253: a plus while a fence body is open is no plus line, since the plus-free form keeps the
     * body open; the input reads as without plus attachment.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function openBodies(): array
    {
        return [
            'fence in an item' => ["- ```=html\n  x\n+\n+\n\ntail\n", "- ```=html\n  x\n\\+\n+\n\ntail\n"],
            'fence with a lazy body line' => ["1. a\n   ```\n - y\n+\n> q\n", "1. a\n   ```\n - y\n\\+\n> q\n"],
        ];
    }

    #[DataProvider('openBodies')]
    public function testPlusInsideAnOpenBodyIsText(string $input, string $escaped): void
    {
        $this->assertSame(Carve::toHtml($escaped), Carve::toHtml($input));
        $this->assertSame($input, Fixer::fix($input, []));
    }

    /**
     * C2-B-253: a quote prefix starts at column 0, so a produced marker-line plus followed by a region line takes
     * `\+`.
     */
    public function testProducedMarkerPlusBeforeAQuotedRegionLineIsEscaped(): void
    {
        $input = "> - +\n+\ntail\n";
        $fixed = Fixer::fix($input, []);
        $this->assertSame("> - \\+\n>   tail\n", $fixed);
        $this->assertSame(Carve::toHtml($input), Carve::toHtml($fixed));
    }

    public function testProducedPlusBehindABareDotMarkerIsEscaped(): void
    {
        $input = ". +\n+\n- sibling\n";
        $fixed = Fixer::fix($input, []);
        $this->assertSame(". \\+\n- sibling\n", $fixed);
        $this->assertSame(Carve::toHtml($input), Carve::toHtml($fixed));
    }

    public function testLayoutReadsRegionLinesAsIndented(): void
    {
        $nodes = Carve::parseWithLayout("- a\n+\nText\n")->layout->toArray()['nodes'];
        $item = array_values(array_filter($nodes, static fn (array $n): bool => $n['path'] === '/children/0/children/0'));
        $this->assertSame('indent', $item[0]['continuationStyle']);
    }

    public function testUpgradeLintSkipsLiteralPlusInFence(): void
    {
        $codes = array_map(static fn ($d): string => $d->code, Carve::lint("```\n+\n```\n", Opts::of(['upgrade' => true])));
        $this->assertNotContains('deprecated-continuation-marker', $codes);
    }
}
