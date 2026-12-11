<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-164 (carve#7897): lint entries in source order; the shapes of CC-3444 and CC-3445.
 */
final class LintEntryOrderTest extends TestCase
{
    public function testEntriesAtOneOffsetFollowTheirCode(): void
    {
        $source = "::: note Title\nbody\n:::\n\n{#x}\n{{ missing.txt }}\n";

        self::assertSame([
            '1:10 fence-title-syntax',
            '5:1 include-attributes-unused',
            '5:1 include-not-found',
        ], $this->lint($source, []));
    }

    public function testIncludedEntriesSortAtTheirIncludeAfterItsOwnEntries(): void
    {
        $source = "::: note Title\nbody\n:::\n\n{#x}\n{{ inc.crv }}\n\n[w][v]\n";
        $files = [
            'inc.crv' => "::: note T\nb\n:::\n\n[a][b]\n\n{{ deep.crv }}\n\n{{ gone.crv }}\n",
            'deep.crv' => "[c][d]\n",
        ];

        self::assertSame([
            '1:10 fence-title-syntax',
            '5:1 include-attributes-unused',
            'inc.crv 1:10 fence-title-syntax',
            'inc.crv 5:1 unresolved-reference-link',
            'deep.crv 1:1 unresolved-reference-link',
            'inc.crv 9:1 include-not-found',
            '8:1 unresolved-reference-link',
        ], $this->lint($source, $files));
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     *
     * @return array<string>
     */
    private function lint(string $source, array $files): array
    {
        $resolver = static fn (array $request): array => isset($files[$request['path']])
            ? ['text' => $files[$request['path']], 'id' => $request['path']]
            : ['error' => 'not-found'];
        $texts = $files + ['' => $source];

        return array_map(
            static function (Diagnostic $d) use ($texts): string {
                $text = $texts[$d->file ?? ''];
                $before = substr($text, 0, $d->range?->startOffset ?? 0);
                $line = substr_count($before, "\n") + 1;
                $column = mb_strlen(substr($before, (int)strrpos("\n" . $before, "\n"))) + 1;

                return ($d->file !== null ? $d->file . ' ' : '') . $line . ':' . $column . ' ' . $d->code->value;
            },
            Carve::lint($source, Opts::of(['includes' => $resolver])),
        );
    }
}
