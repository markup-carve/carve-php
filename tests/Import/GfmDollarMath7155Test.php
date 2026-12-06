<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7155: opt-in dollar math follows the 0.1 rules. Cases from carve-js main
// import/test/gfm-dollar-math-7155.test.ts; bytes match carve-js main.
final class GfmDollarMath7155Test extends TestCase
{
    private static function source(string $input, string $from, bool $math = true): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => $from] + ($math ? ['math' => true] : [])))->source;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function formatProvider(): array
    {
        return ['markdown' => ['markdown'], 'gfm' => ['gfm']];
    }

    #[DataProvider('formatProvider')]
    public function testTicketReproductionReadsAsZeroOne(string $from): void
    {
        $result = self::source("costs $5 and $6 today\n\ninline $\$a+b$$ here\n\ngitlab $`x`$ form\n", $from);

        $this->assertSame("costs $5 and $6 today\n\ninline $$`a+b` here\n\ngitlab $`x` form\n", $result);
        $this->assertSame(
            "<p>costs $5 and $6 today</p>\n"
            . "<p>inline <span class=\"math display\" role=\"math\">\\[a+b\\]</span> here</p>\n"
            . '<p>gitlab <span class="math inline" role="math">\\(x\\)</span> form</p>',
            Carve::render(Opts::doc($result)),
        );
    }

    #[DataProvider('formatProvider')]
    public function testEveryDollarLiteralWithMathOff(string $from): void
    {
        foreach (['costs $5 and $6 today', 'inline $$a+b$$ here', 'value $a+b$ here'] as $input) {
            $this->assertSame($input . "\n", self::source($input, $from, false), $input);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ruleProvider(): array
    {
        return [
            'space after opener' => ['a $ x$ b', "a $ x$ b\n"],
            'space before closer' => ['a $x $ b', "a \$x $ b\n"],
            'digit after closer' => ['$x$5', "\$x$5\n"],
            'currency range' => ['$5-$10', "$5-$10\n"],
            'currency pair' => ['price $5, tax $3', "price $5, tax $3\n"],
            'punctuation after closer' => ['a $x$, b', "a $`x`, b\n"],
            'bare number' => ['$3.50$ ok', "$3.50$ ok\n"],
            'no reopening closer' => ['$5$x$', "$5\$x$\n"],
            'escaped opener' => ['\\$x$ and $y$', "\$x$ and $`y`\n"],
            'escaped dollar in body' => ['$a\\$b$', "$`a\\\$b`\n"],
            'code span body' => ['a $` x `$ b', "a $`x` b\n"],
            'display code span body' => ['$$`x`$$', "$$`x`\n"],
            'dollars in code span' => ['`$a$`', "`\$a$`\n"],
            'display across lines' => ["$\$a\nb$$", "$$`a\nb`\n"],
            'display block in a quote' => ["> $$\n> x\n> $$\n", "> $$`x`\n"],
            'display without closer' => ["$$\nfoo\n", "$$\nfoo\n"],
            'display across a blank line' => ["$$\nx\n\ny\n$$\n", "$$\nx\n\ny\n$$\n"],
            'dollar in display body' => ["$$\na\$b\n$$\n", "$$\na\$b\n$$\n"],
            'math before a code span' => ['$x$`c`', "$`x`{%%}`c`\n"],
        ];
    }

    #[DataProvider('ruleProvider')]
    public function testZeroOneRules(string $input, string $expected): void
    {
        $this->assertSame($expected, self::source($input, 'gfm'));
    }
}
