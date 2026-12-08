<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * markup-carve/carve#7241: repeated TOC placements share one output budget (carve-js test/toc-placement-budget-7241.test.ts).
 */
final class TocPlacementBudgetTest extends TestCase
{
    /**
     * @var string
     */
    private const NAV = '<nav class="toc" aria-label="Table of contents">';

    private const EMPTY_NAV = self::NAV . '</nav>';

    /**
     * @var string
     */
    private const FIRST_ENTRY = '<li><a href="#Heading-number-0-with-length">';

    /**
     * Raises the limit only: lowering it would leak into later tests in the same CI shard.
     */
    private static function raiseMemoryLimit(int $bytes): void
    {
        $limit = trim((string)ini_get('memory_limit'));
        if ($limit === '-1') {
            return;
        }
        $units = ['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3];
        $current = (int)$limit * ($units[strtolower(substr($limit, -1))] ?? 1);
        if ($current < $bytes) {
            ini_set('memory_limit', (string)$bytes);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function options(): array
    {
        return ['extensions' => [Navigation::tocPlacement()], 'renderers' => ['carve.tocPlacement' => 'standard']];
    }

    private static function source(int $k): string
    {
        $headings = '';
        for ($i = 0; $i < 50; $i++) {
            $headings .= "# Heading number $i with length\n\n";
        }

        return str_repeat("::: toc\n:::\n\n", $k) . $headings;
    }

    /**
     * @return array<string, array{int}>
     */
    public static function placementCounts(): array
    {
        return ['one' => [1], 'ten' => [10], 'many' => [300]];
    }

    #[DataProvider('placementCounts')]
    public function testPlacementsStayLinearAndKeepANamedNav(int $k): void
    {
        $input = self::source($k);
        $html = Carve::render($input, ...Opts::render(self::options()));
        $full = substr_count($html, self::FIRST_ENTRY);
        $empty = substr_count($html, self::EMPTY_NAV);
        self::assertSame($k, substr_count($html, self::NAV));
        self::assertSame($k, $full + $empty);
        if ($k <= 10) {
            self::assertSame(0, $empty);
        } else {
            self::assertGreaterThan(0, $empty);
        }
        $control = Carve::render(Opts::doc(self::source(1)), ...Opts::render(self::options()));
        $oneNav = substr($control, 0, (int)strpos($control, '</nav>') + 6);
        self::assertLessThanOrEqual(max(1_000_000, 8 * strlen($input)), $full * strlen($oneNav));
        self::assertLessThanOrEqual(1_000_000 + 16 * strlen($input), strlen($html));
    }

    public function testBoundsTheFallbackWithoutARenderer(): void
    {
        $input = self::source(300);
        $html = Carve::render($input, ...Opts::render(['extensions' => [Navigation::tocPlacement()]]));
        self::assertSame(300, substr_count($html, '<div class="toc">'));
        self::assertGreaterThan(0, substr_count($html, self::FIRST_ENTRY));
        self::assertLessThanOrEqual(1_000_000 + 16 * strlen($input), strlen($html));
    }

    public function testDegradesSilently(): void
    {
        $result = Carve::renderWithDiagnostics(Opts::doc(self::source(300)), ...Opts::render(self::options()));
        self::assertGreaterThan(0, substr_count($result->html, self::EMPTY_NAV));
        self::assertSame([], $result->diagnostics);
    }

    public function testKeepsTheBudgetThroughALaterTransform(): void
    {
        // A view past the budget holds about 1 MB of entries; its checked copy does not fit 128 MB.
        self::raiseMemoryLimit(512 * 1024 ** 2);
        $input = self::source(210);
        $noop = new DocumentTransform('noop', static fn ($view) => $view);
        $copied = Carve::renderWithDocumentTransforms($input, [$noop], ...Opts::render(self::options()))->html;
        self::assertGreaterThan(0, substr_count($copied, self::EMPTY_NAV));
        self::assertSame(Carve::render($input, ...Opts::render(self::options())), $copied);
    }

    public function testChargesIndentationOfADeepList(): void
    {
        $deep = '';
        foreach ([1, 2, 3, 4, 5, 6] as $level) {
            $deep .= str_repeat('#', $level) . " H\n\n";
        }
        $deep .= str_repeat("###### B\n\n", 1000);
        $input = str_repeat("::: toc\n:::\n\n", 100) . $deep;
        $html = Carve::render($input, ...Opts::render(self::options()));
        $one = Carve::render("::: toc\n:::\n\n" . $deep, ...Opts::render(self::options()));
        $nav = substr($one, 0, (int)strpos($one, '</nav>') + 6);
        self::assertGreaterThan(0, substr_count($html, self::EMPTY_NAV));
        self::assertLessThanOrEqual(max(1_000_000, 8 * strlen($input)), substr_count($html, '<li><a href="#H">') * strlen($nav));
    }

    public function testDoesNotTrustAnInflatedSourceByteCount(): void
    {
        /** @var array<string, mixed> $tree */
        $tree = json_decode(Engine::toJson(self::source(300)), true);
        $tree['srcByteLength'] = 1_000_000_000;
        $json = (string)json_encode($tree);
        $html = Carve::render(Carve::decodeTree($json), ...Opts::render(self::options()));
        self::assertGreaterThan(0, substr_count($html, self::EMPTY_NAV));
        self::assertLessThanOrEqual(1_000_000 + 16 * strlen($json), strlen($html));
    }

    public function testSharesTheBudgetAcrossWindowsAndNesting(): void
    {
        $input = "# A\n\n## B\n\n{depth=1}\n::: toc\n:::\n\n> ::: toc \"Contents\"\n> :::\n\n{from=2 to=2}\n::: toc\n:::\n";
        $html = Carve::render($input, ...Opts::render(self::options()));
        self::assertSame(3, substr_count($html, '<nav class="toc"'));
        self::assertSame(2, substr_count($html, '<a href="#A">A</a>'));
        self::assertSame(2, substr_count($html, '<a href="#B">B</a>'));
    }

    public function testTransformsANestedPlacementFirst(): void
    {
        $html = Carve::render("::: toc\n::: toc\n:::\n:::\n\n= A\n", ...Opts::render(self::options()));
        self::assertSame(2, substr_count($html, '<nav class="toc"'));
        self::assertSame(2, substr_count($html, '<li><a href="#A">A</a></li>'));
        self::assertStringNotContainsString('<div class="toc">', $html);
    }
}
