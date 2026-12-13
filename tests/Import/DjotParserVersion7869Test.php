<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotParserVersion7869Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        yield 'brace and dash run' => ['{---', "{-–\n"];
        yield 'brace dash and underscore' => ['{--_', "{-\\-_\n"];
        yield 'colon and dash run' => [':--:', ":-\\-:\n"];
        yield 'alternating underscore and colon' => ['_:_:', "\\_:_:\n"];
        yield 'quoted escaped brace' => ["'*\\{'*", "‘\\*{’*\n"];
        yield 'empty term before paragraph' => [":\na\n", ":: %%\n: %%\n\na\n"];
        yield 'backtick in fence info' => ["```x`\n", "``x` ``\n"];
    }

    #[DataProvider('cases')]
    public function testDjotParserMatchesReference(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
