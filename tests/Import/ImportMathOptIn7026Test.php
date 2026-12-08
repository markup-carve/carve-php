<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * carve#7026 ports the 0.1 opt-in contract pinned in carve-js test/markdown-migrate.test.ts.
 */
final class ImportMathOptIn7026Test extends TestCase
{
    public function testDollarMathIsLiteralByDefaultInBothFormats(): void
    {
        foreach (['markdown', 'gfm'] as $from) {
            $source = Carve::importDocument("costs \$5-\$10 today\n", ...Opts::import(['from' => $from]))->source;
            self::assertSame("costs \$5-\$10 today\n", $source);
            self::assertSame('<p>costs $5-$10 today</p>', Carve::render($source));
            self::assertSame("\$x\$ and \$y\$\n", Carve::importDocument("\$x\$ and \$y\$\n", ...Opts::import(['from' => $from]))->source);
        }
    }

    public function testMathOptionEnablesInlineAndBlockParsers(): void
    {
        foreach (['markdown', 'gfm'] as $from) {
            $options = ['from' => $from, 'math' => true];
            self::assertSame("\$`x` and \$`y`\n", Carve::importDocument("\$x\$ and \$y\$\n", ...Opts::import($options))->source);
            self::assertSame("\$\$`x`\n", Carve::importDocument("\$\$\nx\n\$\$\n", ...Opts::import($options))->source);
        }
    }

    public function testMathOptionMustBeBooleanAndOnlyAppliesToMarkdownFormats(): void
    {
        foreach ([['from' => 'gfm', 'math' => 'yes'], ['from' => 'gfm', 'math' => null], ['from' => 'djot', 'math' => true]] as $options) {
            try {
                Carve::importDocument('text', ...Opts::import($options));
                self::fail('Expected an invalid math option to be refused');
            } catch (CarveOptionError $error) {
                self::assertStringContainsString('option math:', $error->getMessage());
            }
        }
    }
}
