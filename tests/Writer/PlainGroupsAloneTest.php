<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6119, C2-W-088: a group's form does not depend on the other groups. The first paragraph is written as it
 * is alone, and as current carve-js writes the whole document (normalize keeps every group as authored).
 */
final class PlainGroupsAloneTest extends TestCase
{
    /**
     * @return array<string, array{string, bool, string}>
     */
    public static function provideGroups(): array
    {
        $source = "\\[^[\\`[[[^]\\[]][]\\[\n\n\\[^[\\`[`[[^]\\[]][]\\[\n\na[\\][]`a][\\`][[][\\``\\`\n";

        return [
            'three groups' => [$source, false, "\\[^[`[[[^]\\[]][][\n\n\\[^[\\`[`[[^]\\[]][][\n\na[\\][]`a][\\`][[][\\``\\`\n"],
            'three groups, normalize' => [$source, true, $source],
            'first group alone' => ["\\[^[\\`[[[^]\\[]][]\\[\n", false, "\\[^[`[[[^]\\[]][][\n"],
        ];
    }

    #[DataProvider('provideGroups')]
    public function testEachGroupKeepsItsAloneForm(string $source, bool $normalize, string $expected): void
    {
        $options = $normalize ? ['normalize' => true] : [];

        $result = Carve::formatWithDiagnostics($source, Opts::of($options));

        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, $result->source);
    }
}
