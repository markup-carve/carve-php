<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\TestCase;

/**
 * The bracket cap probe counts brackets per blank-line block; a fenced code block elsewhere does not hide a capped run.
 */
final class BracketCapBlocks7295Test extends TestCase
{
    public function testCappedRunAfterAFenceIsStillRepaired(): void
    {
        $run = str_repeat('[', 150) . "\n" . str_repeat('[', 100) . '[a](x)';
        $plain = Carve::importDocument($run, ...Opts::import(['from' => 'gfm']));

        $result = Carve::importDocument("```js\nx[0]\n```\n\n" . $run, ...Opts::import(['from' => 'gfm']));

        self::assertStringEndsWith($plain->source, $result->source);
        self::assertStringContainsString('\\[', $result->source);
        $this->assertReadsBack($result);
    }

    public function testBracketsSpreadOverBlocksBesideAFenceReadBack(): void
    {
        $input = "```\ncode\n```\n\n" . str_repeat("See [a](x) and [b][r].\n\n", 120) . "[r]: https://example.com\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));

        self::assertStringNotContainsString('\\[', $result->source);
        $this->assertReadsBack($result);
    }

    private function assertReadsBack(ImportResult $result): void
    {
        self::assertNotContains('writer-refused', $result->codes());
        self::assertSame(
            TreeEquality::fingerprint((new ReadonlyInput())->tree($result->tree)),
            TreeEquality::fingerprint((new ReadonlyInput())->tree(Carve::parse($result->source, null, false))),
        );
    }
}
