<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: paragraphs of bracket groups, each settled on its own (carve-php#6082). Under the Stage B escape procedure
 * of carve#6579 expected outputs are current carve-js.
 */
final class GroupPassesTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2?: string}>
     */
    public static function cases(): array
    {
        return [
            // The third entry is the normalize form, which carve-js writes with the trailing escape.
            'collapsed label, one group' => [
                "\\[^[\\`[`[[^]\\[]][]\\[\n",
                "\\[^[\\`[`[[^]\\[]][][\n",
                "\\[^[\\`[`[[^]\\[]][]\\[\n",
            ],
            // The first two groups read back as the local write gives them.
            'groups settled by the local write' => [
                "a[\\][]a][\\`][][\\`\\`\n\n][^][\\`[][]^][]\\`\n\n\\[^[\\`[`[[^]]][][]\n",
                "a[\\][]a][\\`][][``\n\n][^][\\`[][]^][]`\n\n\\[^[\\`[`[[^]]][][]\n",
            ],
            'groups kept as authored' => [
                "\\[^[\\`[`[[^]`]][][]\n\n\\[^[\\`[`[[^]]][][]\n\n\\[^[\\`[`[[][^]\\[]][]^`[\n",
                "\\[^[\\`[`[[^]`]][][]\n\n\\[^[\\`[`[[^]]][][]\n\n\\[^[\\`[`[[][^]\\[]][]^`[\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testFormat(string $source, string $plain, ?string $normalized = null): void
    {
        foreach ([[], ['normalize' => true]] as $options) {
            $expected = $options === [] ? $plain : $normalized ?? $plain;
            $written = Carve::formatWithDiagnostics($source, Opts::of($options));
            self::assertSame($expected, $written->source);
            self::assertSame([], $written->diagnostics);
            self::assertSame($expected, Carve::format($expected, Opts::of($options)));
        }
    }
}
