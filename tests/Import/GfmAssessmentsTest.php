<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7059: a GFM import assesses each source construct, as the 0.1 Markdown importer's fidelity report did
 * (carve-php 0.1.18 tests/MarkdownImportDestinationDivergencesTest.php provider A2,
 * tests/TestCase/Converter/AMarkdownDeniedDestinationIsNotWrittenTest.php). The rows match carve-js.
 */
final class GfmAssessmentsTest extends TestCase
{
    /**
     * @return array<string, array{string, array<array{string, int|null, string|null, string}>}>
     */
    public static function inputs(): array
    {
        return [
            'autolink' => [
                "<https://e.com/a\\b>\n", [
                    ['markdown-paragraph', 1, 'preserved', 'info'],
                    ['markdown-autolink', 1, 'normalized', 'info'],
                ],
            ],
            'denied definition once at its line' => [
                "[x][r] [y][r]\n\n[r]: javascript:x\n", [
                    ['markdown-paragraph', 1, 'degraded', 'warning'],
                    ['markdown-link', 1, 'degraded', 'warning'],
                    ['markdown-link', 1, 'degraded', 'warning'],
                    ['markdown-definition', 3, 'dropped', 'warning'],
                    ['import-destination-denied', null, null, 'warning'],
                    ['import-destination-denied', null, null, 'warning'],
                ],
            ],
            'denied link and image' => [
                "Siehe [x](javascript:alert(1)) und ![b](data:image/png;base64,AA).\n", [
                    ['markdown-paragraph', 1, 'degraded', 'warning'],
                    ['markdown-link', 1, 'degraded', 'warning'],
                    ['markdown-image', 1, 'degraded', 'warning'],
                    ['import-destination-denied', null, null, 'warning'],
                    ['import-destination-denied', null, null, 'warning'],
                ],
            ],
            'a valid link beside a denied one' => [
                "[ok](/u) [bad](javascript:x)\n", [
                    ['markdown-paragraph', 1, 'degraded', 'warning'],
                    ['markdown-link', 1, 'preserved', 'info'],
                    ['markdown-link', 1, 'degraded', 'warning'],
                    ['import-destination-denied', null, null, 'warning'],
                ],
            ],
            'emphasis in image alt' => [
                "![a *b*](x)\n", [
                    ['markdown-paragraph', 1, 'degraded', 'warning'],
                    ['markdown-image', 1, 'preserved', 'info'],
                    ['markdown-emphasis', 1, 'degraded', 'warning'],
                ],
            ],
            'lines after frontmatter and a code span across lines' => [
                "---\ntitle: x\n---\n# H\n\n- a `x\ny`\n- b\n", [
                    ['markdown-yaml', 1, 'preserved', 'info'],
                    ['markdown-atx-heading', 4, 'preserved', 'info'],
                    ['markdown-list-unordered', 6, 'preserved', 'info'],
                    ['markdown-paragraph', 6, 'preserved', 'info'],
                    ['markdown-code-text', 6, 'preserved', 'info'],
                    ['markdown-paragraph', 8, 'preserved', 'info'],
                ],
            ],
            'frontmatter with CR line endings' => [
                "---\rx: y\r---\r# H\r", [
                    ['markdown-yaml', 1, 'preserved', 'info'],
                    ['markdown-atx-heading', 4, 'preserved', 'info'],
                ],
            ],
            'ATX heading in a footnote' => [
                "[^x]: # H\n", [
                    ['markdown-gfm-footnote-definition', 1, 'preserved', 'info'],
                    ['markdown-atx-heading', 1, 'preserved', 'info'],
                ],
            ],
            'ATX heading in a quote in a list item' => [
                "- > # H\n", [
                    ['markdown-list-unordered', 1, 'preserved', 'info'],
                    ['markdown-block-quote', 1, 'preserved', 'info'],
                    ['markdown-atx-heading', 1, 'preserved', 'info'],
                ],
            ],
            'setext heading in a footnote' => [
                "[^x]: H\n    ===\n", [
                    ['markdown-gfm-footnote-definition', 1, 'preserved', 'info'],
                    ['markdown-setext-heading', 1, 'preserved', 'info'],
                ],
            ],
            'code span closing on the next line beside runs of other lengths' => [
                "`x ``\n` *z* ``\n", [
                    ['markdown-paragraph', 1, 'degraded', 'warning'],
                    ['markdown-code-text', 1, 'degraded', 'warning'],
                    ['markdown-emphasis', 2, 'preserved', 'info'],
                    ['field-unspellable', null, null, 'warning'],
                    ['field-unspellable', null, null, 'warning'],
                ],
            ],
            'trimmed raw span located' => [
                "x\n\ny <b \nc=\"d  \ne\"> z\n", [
                    ['markdown-paragraph', 1, 'preserved', 'info'],
                    ['markdown-paragraph', 3, 'preserved', 'info'],
                    ['markdown-html-text', 3, 'preserved', 'info'],
                    ['raw-span-whitespace-trimmed', 3, 'degraded', 'warning'],
                    ['raw-span-whitespace-trimmed', 4, 'degraded', 'warning'],
                ],
            ],
        ];
    }

    /**
     * @param string $input
     * @param array<array{string, int|null, string|null, string}> $expected
     */
    #[DataProvider('inputs')]
    public function testEachConstructIsAssessed(string $input, array $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
        $rows = array_map(
            static fn ($d): array => [$d->code->value, $d->sourceLine, $d->fidelity?->value, $d->severity->value],
            $result->diagnostics,
        );

        $this->assertSame($expected, $rows);
    }

    public function testAnAssessmentIsNoLoss(): void
    {
        $result = Carve::importDocument(
            "<https://e.com/a\\b>\n",
            ...Opts::import(['from' => 'gfm', 'strictLosses' => true, 'maxLosses' => 0]),
        );

        $this->assertSame(['info', 'info'], array_map(static fn ($d): string => $d->severity->value, $result->diagnostics));
        $this->assertSame('import-assessment', $result->diagnostics[0]->channel->value);
        $this->assertSame('exact', $result->diagnostics[0]->confidence?->value);
    }

    public function testHtmlImportHasNoAssessments(): void
    {
        $this->assertSame([], Carve::importDocument('<p><a href="/u">a</a></p>', ...Opts::import(['from' => 'html']))->diagnostics);
    }

    public function testAssessmentIsLinear(): void
    {
        $unit = "- a *b* [c](/u) `d`\n  e\n\n";
        $small = str_repeat($unit, 100);
        $large = str_repeat($unit, 800);
        $excess = Linearity::excess(
            static fn () => Carve::importDocument($small, ...Opts::import(['from' => 'gfm'])),
            static fn () => Carve::importDocument($large, ...Opts::import(['from' => 'gfm'])),
            8,
            1,
        );

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }
}
