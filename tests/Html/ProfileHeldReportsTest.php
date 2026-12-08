<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-165 under the `comment` profile on the readonly path: a silent block in a list item or a quote is reported
 * where it is found, held until a loss of a later node, and a denied link written as text reports its destination
 * (C2-H-160). The expected records are the engine path's on typed-api b37d09c8.
 */
final class ProfileHeldReportsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<array{0: string, 1: string}>}>
     */
    public static function cases(): array
    {
        $degraded = 'profile-construct-degraded';

        return [
            'comment in an item' => [
                "- a\n  %% #region x\n  b\n",
                "<ul>\n  <li>a\n    <p>b</p>\n  </li>\n</ul>",
                [[$degraded, '/children/0/children/0/children/1']],
            ],
            'comment between losses in a quote' => [
                "> x [^n]\n>\n> %% note\n>\n> y [^m]\n\n[^n]: z\n\n[^m]: w\n",
                "<blockquote>\n  <p>x [^n]</p>\n  <p>y [^m]</p>\n</blockquote>",
                [
                    [$degraded, '/children/0/children/0/children/1'],
                    [$degraded, '/children/0/children/1'],
                    [$degraded, '/children/0/children/2/children/1'],
                    [$degraded, '/children/1'],
                    [$degraded, '/children/2'],
                ],
            ],
            'comment leading an item' => [
                "- %% first\n  a [^n]\n\n[^n]: z\n",
                "<ul>\n  <li>a [^n]</li>\n</ul>",
                [
                    [$degraded, '/children/0/children/0/children/0'],
                    [$degraded, '/children/0/children/0/children/1/children/1'],
                    [$degraded, '/children/1'],
                ],
            ],
            'denied links as text' => [
                "[x *y*](javascript:a){.c} and <javascript:b>\n",
                '<p>x y and javascript:b</p>',
                [
                    ['destination-denied', '/children/0/children/0/href'],
                    ['destination-denied', '/children/0/children/2/href'],
                ],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $html
     * @param array<array{0: string, 1: string}> $entries
     */
    #[DataProvider('cases')]
    public function testReportedInEngineOrderOnTheReadonlyPath(string $source, string $html, array $entries): void
    {
        $options = new Options(profile: RenderProfile::Comment);

        $result = Carve::renderWithDiagnostics($source, $options);

        $this->assertNotNull((new ReadonlyHtml())->ofSource($source, $options, true));
        $this->assertSame($html, $result->html);
        $this->assertSame($entries, array_map(
            static fn (Diagnostic $d): array => [$d->code, $d->path],
            $result->diagnostics,
        ));
    }
}
