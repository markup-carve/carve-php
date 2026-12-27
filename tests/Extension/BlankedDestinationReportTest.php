<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-160, C2-X-085: a denied destination that `RenderHost::attributes()` gives blanked is reported once.
 */
final class BlankedDestinationReportTest extends TestCase
{
    /**
     * @var string
     */
    private const TABS = ":::: tabs\n::: tab \"One\"\nF\n:::\n::::\n";

    /**
     * @return array<string, array{0: string, 1: string, 2: list<array{string, int, int}>, 3?: \MarkupCarve\Carve\Option\UrlPolicy}>
     */
    public static function sources(): array
    {
        $https = new UrlPolicy(allow: ['https']);

        return [
            'href' => ['{href=javascript:x}', 'href=""', [['/children/0', 0, 54]]],
            'below a paragraph' => ["a\n\n{href=javascript:x}", 'href=""', [['/children/1', 3, 57]]],
            'a token of a list' => ['{ping="https:a javascript:x"}', 'ping=""', [['/children/0', 0, 64]]],
            'two attributes' => ['{href=javascript:x src=data:y}', 'href="" src=""', [['/children/0', 0, 65], ['/children/0', 0, 65]]],
            'no URL sink' => ['{title="javascript:x"}', 'title=""', []],
            'both filters fail' => ['{href=javascript:x}', 'href=""', [['/children/0', 0, 54]], $https],
            'reported by the output writer' => ['{href=ftp:x}', 'href=""', [['/children/0', 0, 47]], $https],
            'reported by the attribute writer' => ['{ping=ftp:x}', 'ping=""', [['/children/0', 6, 11]], $https],
            'admitted by the policy' => ['{href=javascript:x}', 'href=""', [], new UrlPolicy(deny: ['ftp'])],
        ];
    }

    /**
     * @param string $before
     * @param string $written
     * @param list<array{string, int, int}> $reports
     * @param \MarkupCarve\Carve\Option\UrlPolicy|null $policy
     */
    #[DataProvider('sources')]
    public function testEachDeniedDestinationIsReportedOnce(
        string $before,
        string $written,
        array $reports,
        ?UrlPolicy $policy = null,
    ): void {
        $options = new Options(extensions: [Tabs::bundle()], urlPolicy: $policy ?? new UrlPolicy());
        $result = Carve::renderWithDiagnostics($before . "\n" . self::TABS, $options);

        self::assertStringContainsString('<div class="tabs" ' . $written . ' role="group"', $result->html);
        self::assertSame(
            array_map(static fn (array $report): array => ['destination-denied', 'error', ...$report], $reports),
            array_map(static fn (Diagnostic $diagnostic): array => [
                $diagnostic->code->value,
                $diagnostic->severity->value,
                $diagnostic->path,
                $diagnostic->range?->startOffset,
                $diagnostic->range?->endOffset,
            ], $result->diagnostics),
        );
    }
}
