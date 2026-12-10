<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7183: a math block is one display math line (C2-B-198), so only a single-line formula gets the role.
// Cases from carve-js main import/test/display-math-line-break-7183.test.ts.
final class DisplayMathLineBreak7183Test extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function options(string $from): array
    {
        return $from === 'html' ? ['from' => $from] : ['from' => $from, 'math' => true];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function inputProvider(): array
    {
        return [
            'gfm inline' => ['gfm', "\$\$a\nb\$\$\n"],
            'markdown inline' => ['markdown', "\$\$a\nb\$\$\n"],
            'gfm block' => ['gfm', "\$\$\na\nb\n\$\$\n"],
            'html paragraph' => ['html', "<p><span class=\"math display\">\\[a\nb\\]</span></p>"],
            'html bare' => ['html', "<span class=\"math display\">\\[a\nb\\]</span>"],
        ];
    }

    #[DataProvider('inputProvider')]
    public function testImportsWithoutALoss(string $from, string $input): void
    {
        $result = Carve::importDocument($input, ...Opts::import(self::options($from)));

        $this->assertSame("\$\$`a\nb`\n", $result->source);
        $losses = array_filter($result->diagnostics, static fn ($d): bool => $d->channel === Channel::RenderLoss);
        $this->assertSame([], array_values($losses));
        $paragraph = ImportTree::array($result)['children'][0];
        $this->assertSame('paragraph', $paragraph['type']);
        $this->assertArrayNotHasKey('role', $paragraph);
        $back = json_decode(Carve::encodeTree(Carve::parse($result->source)), true, 512, JSON_THROW_ON_ERROR)['children'][0];
        $this->assertArrayNotHasKey('role', $back);
        $math = $back['children'][0];
        $this->assertSame(['math', true, "a\nb"], [$math['type'], $math['display'], $math['value']]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function formatProvider(): array
    {
        return ['gfm' => ['gfm'], 'markdown' => ['markdown'], 'html' => ['html']];
    }

    #[DataProvider('formatProvider')]
    public function testSingleLineFormulaKeepsTheRole(string $from): void
    {
        $input = $from === 'html' ? '<p><span class="math display">\\[a+b\\]</span></p>' : "\$\$a+b\$\$\n";
        $paragraph = ImportTree::array(Carve::importDocument($input, ...Opts::import(self::options($from))))['children'][0];

        $this->assertSame('paragraph', $paragraph['type']);
        $this->assertSame('math', $paragraph['role'] ?? null);
    }
}
