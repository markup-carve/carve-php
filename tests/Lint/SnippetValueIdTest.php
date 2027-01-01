<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-039: an id in the value of a snippet definition is no anchor, so it is no duplicate and no link reaches it.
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

    /**
     * @return array<string, array{string, string, list<string>}> The value of the snippet, the text below it, the codes.
     */
    public static function links(): array
    {
        return [
            'an unused snippet' => ['[x]{#A}', '[y](#A)', ['unused-snippet', 'broken-fragment-link']],
            'a used snippet' => ['[x]{#A}', '{{ $v }} [y](#A)', ['broken-fragment-link']],
            'inside other marks' => ['*[x]{#A}*', '{{ $v }} [y](#A)', ['broken-fragment-link']],
            'a link in the value' => ['[x]{#A} [y](#A)', '{{ $v }}', ['broken-fragment-link']],
            'the id in the document too' => ['[x]{#A}', '{{ $v }} [z]{#A} [y](#A)', []],
            'a heading reference' => ['[x]{#A}', '{{ $v }} </#A>', ['broken-crossref']],
        ];
    }

    /**
     * @param string $value
     * @param string $text
     * @param list<string> $codes
     */
    #[DataProvider('links')]
    public function testIsNoTarget(string $value, string $text, array $codes): void
    {
        $found = Carve::lint('{$v}: ' . $value . "\n\n" . $text . "\n");

        self::assertSame($codes, array_map(static fn (object $finding): string => $finding->code->value, $found));
        foreach ($found as $finding) {
            self::assertStringNotContainsString('names the id', $finding->message);
        }
    }
}
