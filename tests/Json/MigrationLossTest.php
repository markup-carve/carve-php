<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-180: a stored fact migration cannot preserve is a `migration-loss` at its input path, as carve-js
 * migrate/shapes.ts and migrate/index.ts report it.
 */
final class MigrationLossTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, array<string>}>
     */
    public static function losses(): array
    {
        $doc = static fn (array $children): array => ['type' => 'document', 'astVersion' => '1.2', 'children' => $children];
        $paragraph = static fn (array $children): array => ['type' => 'paragraph', 'children' => $children];
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];

        return [
            'CC-2690 inline math label' => [
                $doc([$paragraph([['type' => 'math', 'display' => false, 'content' => 'E', 'label' => 'Eq']])]),
                ['/children/0/children/0/label'],
            ],
            'display math label is kept' => [
                $doc([$paragraph([['type' => 'math', 'display' => true, 'content' => 'E', 'label' => 'Eq']])]),
                [],
            ],
            'substitution attributes' => [
                $doc([$paragraph([['type' => 'critic_substitution', 'old' => 'a', 'new' => 'b', 'attrs' => ['id' => 'x']]])]),
                ['/children/0/children/0/attrs'],
            ],
            'a node without a type' => [
                $doc([$paragraph([$text('a'), ['value' => 'b'], $text('c')])]),
                ['/children/0/children/1'],
            ],
            'a block in a line block' => [
                $doc([
                    [
                        'type' => 'line_block',
                        'children' => [
                            $paragraph([$text('a')]),
                            ['type' => 'list', 'children' => []],
                            $paragraph([$text('b')]),
                        ],
                    ],
                ]),
                ['/children/0/children/1'],
            ],
            'other vocabulary in an envelope' => [
                ['vocabulary' => 'https://other', 'document' => $doc([$paragraph([$text('a')])])],
                ['/vocabulary'],
            ],
            'node paths in an envelope' => [
                ['document' => $doc([$paragraph([['type' => 'math', 'display' => false, 'content' => 'E', 'label' => 'Eq']])])],
                ['/document/children/0/children/0/label'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $tree
     * @param array<string> $paths
     */
    #[DataProvider('losses')]
    public function testReportsTheLossAtItsInputPath(array $tree, array $paths): void
    {
        $diagnostics = self::diagnostics($tree);
        self::assertSame($paths, array_map(static fn (array $d): string => $d['path'], $diagnostics));
        foreach ($diagnostics as $d) {
            self::assertSame(['migration-loss', 'warning', 'render-loss'], [$d['code'], $d['severity'], $d['channel']]);
        }
    }

    public function testAPositionLossFollowsTheNodeLosses(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '1.2',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'math', 'display' => false, 'content' => 'é', 'label' => 'Eq']],
                    'pos' => [
                        'startOffset' => 0,
                        'endOffset' => 5,
                        'startLine' => 1,
                        'endLine' => 1,
                        'startColumn' => 1,
                        'endColumn' => 6,
                    ],
                ],
            ],
        ];
        self::assertSame(
            ['/children/0/children/0/label', '/children/0/pos'],
            array_map(static fn (array $d): string => $d['path'], self::diagnostics($tree)),
        );
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return array<array{code: string, severity: string, channel: string, path: string}>
     */
    private static function diagnostics(array $tree): array
    {
        $result = Carve::migrateTree(Opts::json($tree));

        return array_map(
            static fn (Diagnostic $d): array => [
                'code' => $d->code->value,
                'severity' => $d->severity->value,
                'channel' => $d->channel->value,
                'path' => (string)$d->path,
            ],
            $result->diagnostics,
        );
    }
}
