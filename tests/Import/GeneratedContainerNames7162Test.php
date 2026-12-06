<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports the tab set and code group cases of 0.1.18 tests/TestCase/Converter/ADerivedNameIsNotReportedAsDroppedTest.php
 * (markup-carve/carve#7162, carve-js#5827).
 */
final class GeneratedContainerNames7162Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function groupKinds(): array
    {
        return [
            'tabs' => ['tabs', 'Tabs', 'tabsGroup'],
            'code group' => ['code-group', 'Code examples', 'codeGroup'],
        ];
    }

    #[DataProvider('groupKinds')]
    public function testTheGeneratedNameGivesNoAttribute(string $kind, string $label, string $key): void
    {
        $source = "::: {$kind}\nx\n:::\n";
        $result = Carve::importDocument("<div class=\"{$kind}\" aria-label=\"{$label}\">x</div>", ...Opts::import(['from' => 'html']));
        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);

        $translated = Carve::importDocument(
            "<div class=\"{$kind}\" aria-label=\"Eigen\">x</div>",
            ...Opts::import(['from' => 'html', 'labels' => [$key => 'Eigen']]),
        );
        self::assertSame($source, $translated->source);
        self::assertSame([], $translated->diagnostics);

        $authored = Carve::importDocument("<div class=\"{$kind}\" aria-label=\"Authored\">x</div>", ...Opts::import(['from' => 'html']));
        self::assertStringContainsString('aria-label=Authored', $authored->source);
    }

    public function testASecondaryTabsClassKeepsTheName(): void
    {
        $result = Carve::importDocument('<div class="foo tabs" aria-label="Tabs">x</div>', ...Opts::import(['from' => 'html']));
        self::assertSame("{.tabs aria-label=Tabs}\n::: foo\nx\n:::\n", $result->source);
    }
}
