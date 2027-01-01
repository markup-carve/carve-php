<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\MigrationArrays;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TreeMigrationTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (Corpus::clauseCases() as $case) {
            if (($case['kind'] ?? null) === 'migrate' && is_string($case['id'] ?? null)) {
                $out[$case['id']] = [$case];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testMigrationClause(array $case): void
    {
        $tree = self::object($case['tree'] ?? null);
        $options = self::object($case['options'] ?? null);
        $expected = $case['expected'];
        if (!is_array($expected)) {
            self::fail('migration case has no expectation');
        }
        $result = MigrationArrays::of(Opts::json($tree), ...Opts::migrate($options));
        $document = $result->document;
        $expectedTree = $expected['tree'] ?? null;
        if (is_array($document) && is_array($expectedTree) && !isset($expectedTree['srcByteLength'])) {
            unset($document['srcByteLength']);
        }
        self::assertSame(self::sorted($expected['tree']), self::sorted($document));
        if (isset($expected['diagnosticsComplete'])) {
            self::assertSame($expected['diagnostics'], array_map(self::diagnostic(...), $result->diagnostics));
        }
    }

    public function testIdentityMovesUnderAMetadataFieldNamedData(): void
    {
        $text = ['type' => 'text', 'value' => 'Field', 'data' => ['carve.identity' => ['id' => 't-1']]];
        $tree = [
            'type' => 'document',
            'astVersion' => '2.0',
            'extensions' => [['name' => 'carve.identity', 'version' => '1', 'required' => false, 'slots' => []]],
            'metadata' => ['fields' => ['data' => ['kind' => 'inlines', 'value' => [$text]]]],
            'children' => [],
        ];
        $result = MigrationArrays::of(Opts::json($tree));
        self::assertSame([], $result->diagnostics);
        self::assertSame(
            ['type' => 'text', 'value' => 'Field', 'id' => 't-1'],
            self::at($result->document, ['metadata', 'fields', 'data', 'value', 0]),
        );
        self::assertArrayNotHasKey('extensions', $result->document);
    }

    public function testCurrentMinorEnvelopeKeepsItsVersion(): void
    {
        $document = ['type' => 'document', 'astVersion' => '3.1', 'children' => [], 'id' => 'root'];
        $result = MigrationArrays::of(Opts::json(['astVersion' => '3.1', 'document' => $document]));
        self::assertSame($document, $result->document);
        self::assertSame([], $result->diagnostics);
        self::assertSame('3.1', self::at($result->envelope ?? [], ['astVersion']));
        self::assertSame('root', Carve::decodeTree((string)json_encode($result->envelope))->id);
    }

    public function testCurrentEnvelopeKeepsEnvelopeOnlyExtensionDeclarations(): void
    {
        $extension = ['name' => 'org.example.x', 'version' => '1', 'required' => false, 'slots' => []];
        $document = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [],
            'data' => ['org.example.x' => ['value' => 'kept']],
        ];
        $input = ['astVersion' => '3.0', 'extensions' => [$extension], 'document' => $document];
        $result = MigrationArrays::of(Opts::json($input));
        self::assertSame($document, $result->document);
        self::assertSame($extension, self::at($result->envelope ?? [], ['extensions', 0]));
        self::assertSame($document, self::at($result->envelope ?? [], ['document']));
    }

    public function testContractTwoMinorVersionMigratesIdentity(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '2.1',
            'extensions' => [['name' => 'carve.identity', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => [
                [
                    'type' => 'paragraph',
                    'data' => ['carve.identity' => ['id' => 'p-1']],
                    'children' => [['type' => 'text', 'value' => 'Text']],
                ],
            ],
        ];
        $result = MigrationArrays::of(Opts::json($tree));
        self::assertSame('3.0', $result->document['astVersion']);
        self::assertSame('p-1', self::at($result->document, ['children', 0, 'id']));
        self::assertSame([], $result->diagnostics);
    }

    public function testCurrentTreeKeepsEmptyMetadataFieldMapObject(): void
    {
        $json = '{"type":"document","astVersion":"3.0","children":[],"metadata":{"fields":{}}}';
        $result = MigrationArrays::of($json);
        self::assertSame('{}', (string)json_encode($result->document['metadata']['fields']));
    }

    public function testContractTwoMinorKeepsLinkXrefNamespace(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '2.1',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'xref', 'namespace' => 'link', 'key' => 'a']],
                ],
            ],
        ];
        $result = MigrationArrays::of(Opts::json($tree));
        self::assertSame('link', self::at($result->document, ['children', 0, 'children', 0, 'namespace']));
    }

    public function testEnvelopeAndSpellingLayout(): void
    {
        $input = [
            'astVersion' => '1.2',
            'vocabulary' => ['name' => 'custom'],
            'document' => [
                'type' => 'document',
                'children' => [
                    [
                        'type' => 'block_quote',
                        'fenced' => true,
                        'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]]],
                    ],
                ],
            ],
        ];
        $result = MigrationArrays::of(Opts::json($input));
        self::assertSame('3.0', self::at($result->envelope ?? [], ['astVersion']));
        self::assertSame($result->document, self::at($result->envelope ?? [], ['document']));
        self::assertSame($input['vocabulary'], self::at($result->envelope ?? [], ['vocabulary']));
        self::assertSame([
            'path' => '/children/0',
            'startOffset' => 0,
            'endOffset' => 0,
            'fenced' => true,
        ], self::at($result->layout, ['nodes', 0]));
    }

    public function testLegacyTableGroupsAndPreservesWrapFact(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '1.2', 'children' => [
                [
                    'type' => 'table', 'rows' => [
                        [
                            'type' => 'table_row', 'cells' => [
                                [
                                    'type' => 'table_cell',
                                    'header' => false, 'children' => [
                                        ['type' => 'text', 'value' => 'a'],
                                        ['type' => 'cell_wrap', 'line' => 1],
                                        ['type' => 'text', 'value' => 'b'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $result = MigrationArrays::of(Opts::json($tree));
        self::assertSame('table_body', self::at($result->document, ['children', 0, 'children', 0, 'type']));
        self::assertSame('a b', self::at($result->document, [
            'children', 0, 'children', 0, 'children', 0, 'children', 0, 'children',
            0, 'children', 0, 'value',
        ]));
        self::assertSame([
            [
                'line' => 1,
                'path' => '/children/0/children/0/children/0/children/0/children/0/children/0',
                'offset' => 2,
            ],
        ], self::at($result->layout, ['nodes', 1, 'wraps']));
    }

    public function testExplicitHeadBodyAndFootGroupsSurviveMigration(): void
    {
        $row = static fn (string $value): array => [
            'type' => 'table_row', 'cells' => [
                [
                    'type' => 'table_cell',
                    'header' => false,
                    'children' => [['type' => 'text', 'value' => $value]],
                ],
            ],
        ];
        $tree = [
            'type' => 'document',
            'astVersion' => '1.2', 'children' => [
                [
                    'type' => 'table',
                    'rows' => [$row('h'), $row('a'), $row('b'), $row('f')],
                    'rowGroups' => [
                        'headRows' => 1, 'bodies' => [
                            ['headRows' => 0, 'bodyRows' => 1, 'rowHeadColumns' => 1],
                            ['headRows' => 0, 'bodyRows' => 1],
                        ], 'footRows' => 1,
                    ],
                ],
            ],
        ];
        $groups = MigrationArrays::of(Opts::json($tree))->document['children'][0]['children'];
        self::assertSame(['table_head', 'table_body', 'table_body', 'table_foot'], array_column($groups, 'type'));
        self::assertSame(1, $groups[1]['rowHeadColumns']);
        self::assertCount(1, $groups[3]['children']);
    }

    /**
     * C2-B-172: a `^` with its run of `<` joins the wide cell above, so both marks stay. Another `^` below it joins nothing.
     *
     * @return array<string, array{list<string>, list<list<string|null>>}> The rows of the old tree and the marks of the new one.
     */
    public static function wideMarks(): array
    {
        return [
            'below a wide cell' => [['A<1', '^<2'], [[null, 'colspan', null], ['rowspan', 'colspan', null]]],
            'a lone mark below a joined run' => [
                ['A<1', '^<2', '^34'], [[null, 'colspan', null], ['rowspan', 'colspan', null], [null, null, null]],
            ],
            'below a run that joins nothing' => [
                ['A<<1', '^<23', '^456'],
                [[null, 'colspan', 'colspan', null], [null, 'colspan', null, null], [null, null, null, null]],
            ],
        ];
    }

    /**
     * @param list<string> $lines
     * @param list<list<string|null>> $expected
     */
    #[DataProvider('wideMarks')]
    public function testMarksBelowAWideCell(array $lines, array $expected): void
    {
        $rows = [];
        foreach ($lines as $line) {
            $cells = [];
            foreach (str_split($line) as $mark) {
                $span = ['<' => 'colspan', '^' => 'rowspan'][$mark] ?? null;
                $cells[] = ['type' => 'table_cell', 'header' => false]
                    + ($span === null ? ['children' => [['type' => 'text', 'value' => $mark]]] : ['span' => $span, 'children' => []])
                    + ($mark === 'A' ? ['colspan' => (int)strspn($line, '<', 1) + 1, 'rowspan' => count($lines)] : []);
            }
            $rows[] = ['type' => 'table_row', 'children' => $cells];
        }
        $tree = ['type' => 'document', 'astVersion' => '2.0', 'srcByteLength' => 0, 'children' => [['type' => 'table', 'rows' => $rows]]];
        $document = MigrationArrays::of(Opts::json($tree))->document;
        $this->assertIsArray($document);
        $spans = array_map(
            static fn (array $row): array => array_map(static fn (array $cell): ?string => $cell['span'] ?? null, $row['children']),
            $document['children'][0]['children'][0]['children'],
        );
        $this->assertSame($expected, $spans);
    }

    public function testSourceLayoutDoesNotDescribeAnotherStoredTree(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '1.2', 'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'text', 'value' => 'edited']],
                ],
            ],
        ];
        $result = MigrationArrays::of(Opts::json($tree), ...Opts::migrate(['source' => "original\n"]));
        self::assertSame('', $result->layout['source']);
        self::assertSame([], $result->layout['nodes']);
    }

    public function testCurrentLineBlockAndCommentFormsArePreserved(): void
    {
        $line = ['type' => 'line', 'children' => [['type' => 'text', 'value' => 'kept']]];
        $tree = [
            'type' => 'document',
            'astVersion' => '2.0',
            'children' => [
                ['type' => 'line_block', 'children' => [$line]],
                ['type' => 'comment', 'form' => 'block', 'value' => 'block'],
                ['type' => 'comment', 'form' => 'braced', 'value' => 'braced'],
            ],
        ];
        $children = MigrationArrays::of(Opts::json($tree))->document['children'];
        self::assertSame($line, $children[0]['children'][0]);
        self::assertSame('block', $children[1]['form']);
        self::assertSame('braced', $children[2]['form']);
    }

    /**
     * @return array<string, string>
     */
    private static function diagnostic(Diagnostic $d): array
    {
        return [
            'code' => $d->code->value,
            'severity' => $d->severity->value,
            'channel' => $d->channel->value,
            'path' => (string)$d->path,
            'message' => $d->message,
        ];
    }

    /**
     * @param array<string, mixed> $value
     * @param array<int, int|string> $path
     */
    private static function at(array $value, array $path): mixed
    {
        $current = $value;
        foreach ($path as $step) {
            if (!is_array($current)) {
                return null;
            }
            $current = $current[$step] ?? null;
        }

        return $current;
    }

    /**
     * @return array<string, mixed>
     */
    private static function object(mixed $value): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            self::fail('migration case expected a JSON object');
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                self::fail('migration case expected string keys');
            }
            $out[$key] = $item;
        }

        return $out;
    }

    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
