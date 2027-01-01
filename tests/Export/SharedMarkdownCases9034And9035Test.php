<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Export\MarkdownExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shared cases of C2-T-084 that the pinned specification does not hold yet (carve#9034, carve#9035).
 */
final class SharedMarkdownCases9034And9035Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string, 2: string, 3: int, 4: int}>}>
     */
    public static function cases(): array
    {
        $a = '<abbr title="x">A</abbr>';

        return [
            'CC-9713' => ["*[A]: x\n\n***\n\nk: A\n\n***\n", "***\n\nk: {$a}\n\n---\n", []],
            'CC-9714' => ["*[A]: x\n\n+++\nk = A\n+++\n", "\\+++\nk = {$a}\n+++\n", []],
            'CC-9715' => ["*[A]: x\n\n***\n\nA\n\n***\n", "---\n\n{$a}\n\n---\n", []],
            'CC-9716' => ["*[A]: x\n\n[A]{abbr=x}\n", "{$a}\n", []],
            'CC-9717' => [
                "*[A]: x\n\n[*^[A]*]{abbr=x}\n",
                "<abbr title=\"x\">**[^1]**</abbr>\n\n[^1]: A\n",
                [['markdown-abbreviation-dropped', 'warning', 'render-loss', 0, 7]],
            ],
        ];
    }

    /**
     * @param string $input
     * @param string $output
     * @param list<array{0: string, 1: string, 2: string, 3: int, 4: int}> $diagnostics
     */
    #[DataProvider('cases')]
    public function testCase(string $input, string $output, array $diagnostics): void
    {
        $result = (new MarkdownExporter())->export(Carve::parse($input));

        self::assertSame($output, $result->output);
        self::assertSame($diagnostics, array_map(
            static fn (Diagnostic $d): array => [
                $d->code->value, $d->severity->value, $d->channel->value, $d->range?->startOffset, $d->range?->endOffset,
            ],
            $result->diagnostics,
        ));
    }
}
