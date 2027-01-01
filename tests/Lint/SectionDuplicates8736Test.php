<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-086: a section is linted in its whole file, and the findings in its lines are kept.
 */
final class SectionDuplicates8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function files(): iterable
    {
        yield 'a link definition' => ["[l]: /a\n\n# T\n\n[l]: /b\n\npara\n", ['duplicate-link 5 /children/0/children/1']];
        yield 'a link definition in the section alone' => [
            "# T\n\n[l]: /a\n\n[l]: /b\n\npara\n",
            ['duplicate-link 5 /children/0/children/2'],
        ];

        yield 'a link definition outside the section alone' => ["[l]: /a\n\n[l]: /b\n\n# T\n\npara\n", []];
        yield 'a snippet' => ["{\$s}: a\n\n# T\n\n{\$s}: b\n\npara\n", ['duplicate-snippet 5 /children/0/children/1']];
        yield 'an id' => ["{#r}\npara\n\n# T\n\n{#r}\npara\n", ['duplicate-id 6 /children/0/children/1']];
        yield 'a footnote' => ["[^n]: a\n\n# T\n\n[^n]: b\n\npara\n", ['duplicate-footnote-definition 5 /children/0/children/1']];
    }

    /**
     * @param string $file
     * @param list<string> $expected
     */
    #[DataProvider('files')]
    public function testFindings(string $file, array $expected): void
    {
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse($file, 'f.crv'));
        $found = [];
        foreach (Carve::lint("{{ f.crv #T }}\n", new Options(includes: $includes)) as $entry) {
            if (str_starts_with($entry->code->value, 'duplicate-')) {
                self::assertSame('f.crv', $entry->file);
                self::assertCount(1, $entry->includedBy ?? []);
                $code = str_replace('-reference-definition', '', $entry->code->value);
                $found[] = $code . ' ' . $this->line($file, $entry) . ' ' . $entry->path;
            }
        }

        self::assertSame($expected, $found);
    }

    private function line(string $file, Diagnostic $entry): int
    {
        return substr_count($file, "\n", 0, $entry->range->startOffset ?? 0) + 1;
    }
}
