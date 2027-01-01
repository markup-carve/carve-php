<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-039: an id in the value of a snippet definition is no anchor and no duplicate.
 */
final class SnippetValueIdTest extends TestCase
{
    /**
     * @return array<string, array{string, list<int>}>
     */
    public static function sources(): array
    {
        return [
            'beside the document' => ['{$v}: [x]{#A}' . "\n\n[y]{#A} {{ \$v }}\n", []],
            'behind the document' => ["[y]{#A} {{ \$v }}\n\n" . '{$v}: [x]{#A}' . "\n", []],
            'twice in one value' => ['{$v}: [x]{#A} [z]{#A}' . "\n\n{{ \$v }}\n", []],
            'in two definitions' => ['{$v}: [x]{#A}' . "\n" . '{$w}: [x]{#A}' . "\n\n{{ \$v }} {{ \$w }}\n", []],
            'a duplicate in the document' => ['{$v}: [x]{#A}' . "\n\n{{ \$v }} [y]{#A} [z]{#A}\n", [3]],
        ];
    }

    /**
     * @param string $source
     * @param list<int> $lines
     */
    #[DataProvider('sources')]
    public function testIsNoDuplicate(string $source, array $lines): void
    {
        $found = [];
        foreach (Carve::lint($source) as $finding) {
            self::assertSame('duplicate-id', $finding->code->value);
            $found[] = substr_count($source, "\n", 0, $finding->range->startOffset ?? 0) + 1;
        }
        self::assertSame($lines, $found);
    }
}
