<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-093: with losses reported, each use the expansion refuses is reported before the render's own losses, in the
 * order the expansion meets it, also when another use expands. The expected records are the engine path's on
 * typed-api 1299b7ae.
 */
final class RefusedSnippetUseTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string}>}>
     */
    public static function cases(): array
    {
        return [
            'cycle in a copy, then an unresolved use' => [
                "{\$v}: a {{ \$w }}\n\n{\$w}: b {{ \$v }}\n\nX {{ \$v }} {{ \$nope }}\n",
                '<p>X a b {{ $v }} {{ $nope }}</p>',
                [['snippet-cycle', '/children/1/children/1'], ['snippet-unresolved', '/children/2/children/3']],
            ],
            'unresolved before an expanding use' => [
                "{{ \$nope }}\n\n{\$v}: me {{ \$v }}\n\nY {{ \$v }}\n",
                "<p>{{ \$nope }}</p>\n<p>Y me {{ \$v }}</p>",
                [['snippet-unresolved', '/children/0'], ['snippet-cycle', '/children/1/children/1']],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $html
     * @param list<array{0: string, 1: string}> $records
     */
    #[DataProvider('cases')]
    public function testRefusedUsesAreReportedFromReadonlyNodes(string $source, string $html, array $records): void
    {
        $readonly = (new ReadonlyHtml())->ofSource($source, null, true);
        $this->assertNotNull($readonly);
        foreach ([$readonly, Carve::renderWithDiagnostics($source)] as $result) {
            $this->assertSame($html, $result->html);
            $this->assertSame(
                $records,
                array_map(static fn ($d): array => [$d->code->value, (string)$d->path], $result->diagnostics),
            );
        }
    }

    /**
     * A refused use inside a leaf extension the comment profile degrades is still reported, from source and from a
     * decoded tree (#6956 lost the report).
     */
    public function testARefusedUseInADegradedLeafIsReported(): void
    {
        $source = "{\$v}: loop {{ \$v }}\n\n::a[leaf {{ \$v }}]{}\n";
        $options = new Options(profile: RenderProfile::Comment);
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse($source)));
        foreach ([$source, $tree] as $input) {
            $result = Carve::renderWithDiagnostics($input, $options);
            $this->assertSame('<p>leaf loop {{ $v }}</p>', $result->html);
            $this->assertSame(
                [
                    ['snippet-cycle', '/children/0/children/1'],
                    ['profile-construct-degraded', '/children/0'],
                    ['profile-construct-degraded', '/children/1'],
                ],
                array_map(static fn ($d): array => [$d->code->value, (string)$d->path], $result->diagnostics),
            );
        }
    }
}
