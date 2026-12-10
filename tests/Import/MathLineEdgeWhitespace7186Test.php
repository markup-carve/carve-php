<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7186 (C2-M-117): spaces and tabs at a line edge of a math value are dropped and reported as a hint.
// Cases from carve-js main import/test/math-line-edge-whitespace-7186.test.ts.
final class MathLineEdgeWhitespace7186Test extends TestCase
{
    /**
     * @var string
     */
    private const ALIGNED = "\$\$`\\begin{aligned}\na &= b\n\\end{aligned}`\n";

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function caseProvider(): array
    {
        $mathml = '<p><math display="block"><semantics><mi>x</mi>'
            . "<annotation encoding=\"application/x-tex\">a\n  b</annotation></semantics></math></p>";

        return [
            'gfm' => ['gfm', "\$\$\n\\begin{aligned}\n  a &= b\n\\end{aligned}\n\$\$\n", self::ALIGNED],
            'markdown' => ['markdown', "\$\$\n\\begin{aligned}\n  a &= b\n\\end{aligned}\n\$\$\n", self::ALIGNED],
            'html aligned' => [
                'html',
                "<p><span class=\"math display\">\\[\\begin{aligned}\n  a &= b\n\\end{aligned}\\]</span></p>",
                self::ALIGNED,
            ],
            'html space before line feed' => ['html', "<p><span class=\"math display\">\\[a \nb\\]</span></p>", "\$\$`a\nb`\n"],
            'html inline tab' => ['html', "<p>x <span class=\"math inline\">\\(a\n\tb\\)</span> y</p>", "x \$`a\nb` y\n"],
            'mathml' => ['html', $mathml, "\$\$`a\nb`\n"],
        ];
    }

    #[DataProvider('caseProvider')]
    public function testImportsWithoutALoss(string $from, string $input, string $source): void
    {
        $result = Carve::importDocument($input, ...Opts::import($from === 'html' ? ['from' => $from] : ['from' => $from, 'math' => true]));

        $this->assertSame($source, $result->source);
        $this->assertSame([], array_values(array_filter(
            $result->diagnostics,
            static fn ($d): bool => $d->channel->value === 'render-loss' && $d->severity->value !== 'hint',
        )));
        if ($from === 'html') {
            $this->assertSame(['import-whitespace-normalized'], $result->codes());
        }
        $this->assertReadsBack($result->source, $result->tree);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function escapedSpaceProvider(): array
    {
        return [
            'escaped space' => ["a\\ \nb", "a\\ \nb", false],
            'escaped space and a space' => ["a\\  \nb", "a\\ \nb", true],
            'escaped backslash' => ["a\\\\ \nb", "a\\\\\nb", true],
        ];
    }

    #[DataProvider('escapedSpaceProvider')]
    public function testKeepsASpaceABackslashEscapesBeforeALineFeed(string $formula, string $value, bool $reported): void
    {
        $result = Carve::importDocument("<p><span class=\"math display\">\\[{$formula}\\]</span></p>", ...Opts::import(['from' => 'html']));

        $this->assertSame($value, ImportTree::array($result)['children'][0]['children'][0]['value']);
        $this->assertSame($reported ? ['import-whitespace-normalized'] : [], $result->codes());
        $this->assertReadsBack($result->source, $result->tree);
    }

    public function testKeepsSpacesAtTheEndsOfTheValue(): void
    {
        $result = Carve::importDocument("<p><span class=\"math display\">\\[ a\nb \\]</span></p>", ...Opts::import(['from' => 'html']));

        $this->assertSame(" a\nb ", ImportTree::array($result)['children'][0]['children'][0]['value']);
        $this->assertSame([], $result->diagnostics);
    }

    private function assertReadsBack(string $source, mixed $tree): void
    {
        $back = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue(TreeEquality::equal($back, json_decode(Carve::encodeTree($tree), true, 512, JSON_THROW_ON_ERROR)));
    }
}
