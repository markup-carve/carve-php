<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Shared import fixtures at the pinned spec commit. A known failure must keep failing until its cause is fixed.
 *
 * @phpstan-type JsonValue null|bool|int|float|string|array<string, JsonValue>|list<JsonValue>
 */
final class ImportFixturesTest extends TestCase
{
    /**
     * Cases whose malformed input only the HTML5 parser (`Dom\HTMLDocument`, PHP 8.4) recovers as the fixture expects.
     *
     * @var array<string, true>
     */
    public const HTML5_PARSER = [
        'ticket-carve-php-7114' => true,
        'ticket-carve-php-7115' => true,
        'ticket-carve-php-7116' => true,
        'ticket-carve-php-7116-fostered-row-pop' => true,
        'ticket-carve-php-7116-fostered-swap' => true,
        'ticket-carve-php-7118' => true,
        'test-html-23a2a755e6' => true,
        'test-html-25b0fcc313' => true,
        'test-html-3fca90befe' => true,
        'test-html-47661dcf7e' => true,
        'test-html-5e38168e5e' => true,
        'test-html-706b38c8da' => true,
        'test-html-7fc282e811' => true,
        'test-html-8d92c11bd8' => true,
        'test-html-9b4a1199cd' => true,
        'test-html-a79a33640f' => true,
        'test-html-ce2afc9af9' => true,
    ];

    /**
     * Known failures that exhaust memory, so they cannot run in the suite.
     *
     * @var array<string, string>
     */
    public const CRASHES = [];

    /**
     * Pinned rows a later ruling replaced, left out until the spec pin updates them.
     *
     * @var array<string, string>
     */
    public const SUPERSEDED = [];

    /**
     * Rows whose expected tree pins carve-js's document-level import provenance, which the import README leaves out of
     * `expected.tree` (markup-carve/carve#8007); it is not compared until the pin carries the fix.
     *
     * @var array<string, true>
     */
    public const PROVENANCE = [];

    /**
     * Expected results a ruling corrected after the pinned spec commit, until the pin moves.
     *
     * @var array<string, array<string, mixed>>
     */
    public const CORRECTED = [
        // carve#8832: the GitHub anchor of a heading wins over an equal id that no author wrote.
        'test-gfm-581639aa77' => [
            'tree' => [
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    ['type' => 'heading', 'level' => 1, 'generatedId' => 'Fn1', 'children' => [['type' => 'text', 'value' => 'Fn1']]],
                    [
                        'type' => 'paragraph',
                        'children' => [
                            ['type' => 'text', 'value' => 'note'],
                            ['type' => 'footnote_ref', 'namespace' => 'footnote', 'key' => '1', 'number' => 1],
                            ['type' => 'text', 'value' => ' '],
                            ['type' => 'link', 'href' => '#Fn1', 'children' => [['type' => 'text', 'value' => 'note']]],
                        ],
                    ],
                    [
                        'type' => 'footnote',
                        'namespace' => 'footnote',
                        'key' => '1',
                        'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'body']]]],
                    ],
                ],
            ],
            'carve' => "= Fn1\n\nnote[^1] [note](#Fn1)\n\n[^1]: body\n",
            'losses' => [],
        ],
        'test-gfm-b965d7c558' => [
            'tree' => [
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    ['type' => 'heading', 'level' => 1, 'generatedId' => 'Fn1', 'children' => [['type' => 'text', 'value' => 'Fn1']]],
                    [
                        'type' => 'paragraph',
                        'children' => [
                            ['type' => 'text', 'value' => 'note'],
                            ['type' => 'footnote_ref', 'namespace' => 'footnote', 'key' => '1', 'number' => 1],
                            ['type' => 'text', 'value' => ' '],
                            ['type' => 'link', 'href' => '#Fn1', 'children' => [['type' => 'text', 'value' => 'note']]],
                        ],
                    ],
                    [
                        'type' => 'footnote',
                        'namespace' => 'footnote',
                        'key' => '1',
                        'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'body']]]],
                    ],
                ],
            ],
            'carve' => "= Fn1\n\nnote[^1] [note](#Fn1)\n\n[^1]: body\n",
            'losses' => [],
        ],
        'test-gfm-87b18e89ef' => [
            'tree' => [
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    ['type' => 'heading', 'level' => 1, 'generatedId' => 'Foo', 'children' => [['type' => 'text', 'value' => 'Foo']]],
                    ['type' => 'heading', 'level' => 1, 'generatedId' => 'FOO', 'children' => [['type' => 'text', 'value' => 'FOO']]],
                    [
                        'type' => 'paragraph',
                        'children' => [
                            ['type' => 'link', 'href' => '#Foo', 'children' => [['type' => 'text', 'value' => 'a']]],
                        ],
                    ],
                ],
            ],
            'carve' => "= Foo\n\n= FOO\n\n[a](#Foo)\n",
            'losses' => [],
        ],
        'ticket-carve-8811-own-id' => [
            'tree' => [
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    ['type' => 'heading', 'level' => 1, 'generatedId' => 'x', 'children' => [['type' => 'text', 'value' => 'x']]],
                    ['type' => 'heading', 'level' => 1, 'generatedId' => 'x-2', 'children' => [['type' => 'text', 'value' => 'x']]],
                    ['type' => 'heading', 'level' => 1, 'generatedId' => 'x-3', 'children' => [['type' => 'text', 'value' => 'x']]],
                    [
                        'type' => 'paragraph',
                        'children' => [
                            ['type' => 'link', 'href' => '#x-3', 'children' => [['type' => 'text', 'value' => 'a']]],
                        ],
                    ],
                ],
            ],
            'carve' => "= x\n\n= x\n\n= x\n\n[a](#x-3)\n",
            'losses' => [],
        ],
        // C2-M-022: a `<br>` in a code span is one space.
        'test-html-8484e8b355' => [
            'tree' => [
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    [
                        'type' => 'table',
                        'columns' => [['type' => 'table_column']],
                        'children' => [
                            [
                                'type' => 'table_body',
                                'children' => [
                                    [
                                        'type' => 'table_row',
                                        'children' => [
                                            [
                                                'type' => 'table_cell',
                                                'header' => false,
                                                'children' => [
                                                    [
                                                        'type' => 'cell_paragraph',
                                                        'children' => [
                                                            ['type' => 'text', 'value' => 'a'],
                                                            ['type' => 'hard_break', 'attrs' => ['keyValues' => [['title', 'x']]]],
                                                            ['type' => 'code', 'value' => 'c d'],
                                                            ['type' => 'text', 'value' => 'b'],
                                                        ],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'carve' => "| a\\ |\n+ `c d`b |\n",
            'losses' => [
                [
                    'code' => 'field-unspellable',
                    'path' => '/children/0/children/0/children/0/children/0/children/0/children/1/attrs',
                ],
            ],
            'lossesComplete' => true,
        ],
        'test-html-a3482dcc8f' => [
            'tree' => [
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    [
                        'type' => 'line_block',
                        'children' => [
                            ['type' => 'line', 'children' => [['type' => 'text', 'value' => 'z']]],
                            ['type' => 'line', 'children' => [['type' => 'code', 'value' => ' ']]],
                        ],
                    ],
                ],
            ],
            'carve' => "::: |\nz\n` `\n:::\n",
            'losses' => [],
            'lossesComplete' => true,
        ],
        // C2-W-145: the marks `^` and `<` spell the row span of a cell of two columns.
        'test-html-8495b8fdcf' => ['carve' => "| A | < | B |\n| ^ | < | C |\n", 'losses' => []],
        'test-html-a08e375c45' => ['carve' => "| a | < | b |\n| ^ | < | c |\n| 1 | 2 | 3 |\n", 'losses' => []],
        'test-html-daf1ab6a11' => ['carve' => "| a | < | b |\n| ^ | < | c |\n| 1 | 2 | 3 |\n", 'losses' => []],
    ];

    /**
     * @return array<string, array{0: array<string, JsonValue>, 1: string}>
     */
    public static function cases(): array
    {
        $out = [];
        $manifest = Corpus::file('conformance/import/manifest.json');
        foreach ($manifest['formats'] as $format => $entry) {
            $from = $entry['from'] ?? $format;
            foreach ($entry['files'] as $file) {
                $data = Corpus::file('conformance/import/' . $file);
                foreach ($data['cases'] as $case) {
                    if (isset(self::CRASHES[$case['id']]) || isset(self::SUPERSEDED[$case['id']])) {
                        continue;
                    }
                    $out[$case['id']] = [$case, $from];
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, JsonValue> $case
     * @param string $from
     */
    #[DataProvider('cases')]
    public function testFixture(array $case, string $from): void
    {
        if (isset(self::HTML5_PARSER[$case['id']]) && !HtmlParser::html5()) {
            $this->markTestSkipped('the libxml parser recovers this input differently');
        }
        $mismatches = $this->mismatches($case, $from);
        $html5Only = in_array($case['id'], ['ticket-carve-7681', 'ticket-carve-7683'], true);
        if (ImportFixtureKnownFails::has($case['format'], $case['id']) && (!$html5Only || !HtmlParser::html5())) {
            $this->assertNotSame([], $mismatches, $case['id'] . ' passes now: remove its expected failure');

            return;
        }
        $this->assertSame([], $mismatches, $case['id'] . ': ' . json_encode($mismatches));
    }

    public function testProvenanceRowsStillCarryProvenanceAtThePin(): void
    {
        $cases = self::cases();
        $this->addToAssertionCount(1);
        foreach (array_keys(self::PROVENANCE) as $id) {
            $this->assertArrayHasKey($id, $cases);
            $tree = $cases[$id][0]['expected']['tree'] ?? [];
            $this->assertIsArray($tree);
            $this->assertArrayHasKey('data', $tree, $id . ' no longer pins provenance: remove it from PROVENANCE');
        }
    }

    public function testKnownFailuresBelongToThePinnedManifest(): void
    {
        $manifest = Corpus::file('conformance/import/manifest.json');
        $this->assertSame([], array_diff(array_keys(ImportFixtureKnownFails::BY_FORMAT), array_keys($manifest['formats'])));
        $cases = self::cases();
        foreach ($manifest['formats'] as $format => $entry) {
            $known = array_keys(ImportFixtureKnownFails::BY_FORMAT[$format] ?? []);
            if ($format === 'gfm') {
                $known = [...$known, ...array_keys(ImportFixtureKnownFails::GFM_BELOW_COMMONMARK_2_11_2)];
            }
            $this->assertSame([], array_diff($known, $entry['expectedFails']['php']), $format);
            $this->assertSame([], array_diff($known, array_keys($cases)), $format);
        }
    }

    /**
     * @param array<string, JsonValue> $case
     * @param string $from
     *
     * @return array<string>
     */
    private function mismatches(array $case, string $from): array
    {
        $expected = (self::CORRECTED[$case['id']] ?? []) + $case['expected'];
        if (isset(self::PROVENANCE[$case['id']])) {
            unset($expected['tree']['extensions'], $expected['tree']['data']);
        }
        $input = self::input($case);
        // `constructs` only adds carve-js construct assessments, which the fixture contract does not compare.
        unset($case['options']['constructs']);
        try {
            $result = $from === 'html'
                ? HtmlImporter::refuseStrictLosses(HtmlImporter::import($input, $case['options']), $case['options'])
                : Carve::importDocument($input, ...Opts::import(['from' => $from] + $case['options']));
        } catch (Throwable $error) {
            return $this->refusalMismatches($expected, $error);
        }
        if (isset($expected['refusal'])) {
            return ['expected refusal ' . $expected['refusal']];
        }
        $out = [];
        if (isset($expected['tree'])) {
            $tree = Corpus::withoutPositions(ImportTree::array($result));
            foreach (['srcByteLength', 'extensions', 'data'] as $field) {
                if (!array_key_exists($field, $expected['tree'])) {
                    unset($tree[$field]);
                }
            }
            if (Corpus::sorted($expected['tree']) !== Corpus::sorted($tree)) {
                $out[] = 'tree differs: got ' . json_encode($tree);
            }
        }
        // C2-W-166: other backslashes conform only where the call reported exactly the stated losses.
        $sameLosses = $this->lossMismatches(['lossesComplete' => true] + $expected, $result->diagnostics) === [];
        if (isset($expected['carve']) && !WrittenSource::ofEngine()->conforms($expected['carve'], $result->source, $sameLosses)) {
            $out[] = 'carve differs: got ' . json_encode($result->source);
        }

        return [...$out, ...$this->lossMismatches($expected, $result->diagnostics)];
    }

    /**
     * `inputParts` carries an input too large to inline: each part's text repeated, in order.
     *
     * @param array<string, JsonValue> $case
     */
    private static function input(array $case): string
    {
        if (!isset($case['inputParts'])) {
            return $case['input'];
        }

        return implode('', array_map(static fn (array $part): string => str_repeat($part['text'], $part['repeat']), $case['inputParts']));
    }

    /**
     * @param array<string, JsonValue> $expected
     * @param \Throwable $error
     *
     * @return array<string>
     */
    private function refusalMismatches(array $expected, Throwable $error): array
    {
        // The fixtures name a budget refusal `import-input-invalid`, as the command line reports it (C2-M-114).
        $classes = [
            'import-input-invalid' => [ImportInputError::class, ImportLimitError::class],
            'import-limit' => [ImportLimitError::class],
            'option-invalid' => [CarveOptionError::class],
            'render-loss' => [CarveRenderError::class],
            'usage' => [CarveOptionError::class],
        ];
        $matches = array_filter($classes[$expected['refusal'] ?? ''] ?? [], static fn (string $class): bool => $error instanceof $class);
        if ($matches !== []) {
            return $error instanceof CarveRenderError && isset($expected['losses'])
                ? $this->lossMismatches($expected, $error->diagnostics)
                : [];
        }

        return ['threw ' . $error::class . ': ' . $error->getMessage()];
    }

    /**
     * @param array<string, JsonValue> $expected
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $actual
     *
     * @return array<string>
     */
    private function lossMismatches(array $expected, array $actual): array
    {
        $actual = array_values(array_filter($actual, static fn (Diagnostic $d): bool => $d->channel->value !== 'import-assessment'));
        $used = [];
        $out = [];
        foreach ($expected['losses'] as $loss) {
            $found = false;
            foreach ($actual as $index => $diagnostic) {
                if (!isset($used[$index]) && $this->lossMatches($loss, $diagnostic)) {
                    $used[$index] = true;
                    $found = true;

                    break;
                }
            }
            if (!$found) {
                $out[] = 'missing loss ' . json_encode($loss);
            }
        }
        if (($expected['lossesComplete'] ?? false) && count($used) !== count($actual)) {
            $out[] = 'extra losses: ' . json_encode(array_map(static fn (Diagnostic $d): array => $d->jsonSerialize(), $actual));
        }

        return $out;
    }

    /**
     * @param array{code: string, path?: string, range?: array{startOffset: int, endOffset: int}} $loss
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $diagnostic
     */
    private function lossMatches(array $loss, Diagnostic $diagnostic): bool
    {
        if ($loss['code'] !== $diagnostic->code->value) {
            return false;
        }
        if (isset($loss['path']) && $loss['path'] !== $diagnostic->path) {
            return false;
        }

        return !isset($loss['range']) || $loss['range'] === [
            'startOffset' => $diagnostic->range?->startOffset,
            'endOffset' => $diagnostic->range?->endOffset,
        ];
    }
}
