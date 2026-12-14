<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CC-3117 (carve-js#6178): a heading reference around an unresolved one keeps the heading's destination, as every
 * other heading reference does (carve#7221), instead of a reference definition the source does not have.
 */
final class DjotNestedHeadingReference7436Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function inputs(): iterable
    {
        yield 'comment-shaped label' => ["# %% x\n\n[[q][z]][%% x]\n", "= \\%% x\n\n[[q][z]](#x)\n"];
        yield 'plain label' => ["# A\n\n[[q][z]][A]\n", "= A\n\n[[q][z]](#A)\n"];
        yield 'label with a space' => ["# A b\n\n[[q][z]][A b]\n", "= A b\n\n[[q][z]](#A-b)\n"];
        yield 'inside strong' => ["# A\n\n[*[q][z]*][A]\n", "= A\n\n[*[q][z]*](#A)\n"];
        yield 'in a quote' => ["# A\n\n> [[q][z]][A]\n", "= A\n\n> [[q][z]](#A)\n"];
    }

    #[DataProvider('inputs')]
    public function testHeadingDestinationIsWritten(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame(['structure-unspellable'], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }

    public function testAuthoredDefinitionKeepsTheReference(): void
    {
        $result = Carve::importDocument("[[q][z]][w]\n\n[w]: /u\n", ...Opts::import(['from' => 'djot']));

        self::assertStringContainsString('[w]: /u', $result->source);
    }
}
