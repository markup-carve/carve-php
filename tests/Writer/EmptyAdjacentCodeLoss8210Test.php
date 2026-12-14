<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\TestCase;

final class EmptyAdjacentCodeLoss8210Test extends TestCase
{
    public function testEarlierEmptyParagraphDoesNotMoveLaterCodeLosses(): void
    {
        $json = json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '']]],
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                        ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                        ['type' => 'code', 'value' => ''],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $result = Carve::writeWithDiagnostics(Carve::decodeTree($json));
        self::assertSame([
            ['structure-unspellable', '/children/0/children/0'],
            ['field-unspellable', '/children/1/children/0/attrs'],
            ['field-unspellable', '/children/1/children/0/value'],
            ['structure-unspellable', '/children/1/children/1'],
            ['structure-unspellable', '/children/1/children/2'],
        ], array_map(
            static fn (Diagnostic $entry): array => [$entry->code->value, $entry->path],
            $result->diagnostics,
        ));
    }

    public function testShiftedReadbackCodeDoesNotBelongToAnEarlierBareRun(): void
    {
        $json = json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '']]],
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'code', 'value' => ''], ['type' => 'code', 'value' => ''],
                    ],
                ],
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                        ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $result = Carve::writeWithDiagnostics(Carve::decodeTree($json));
        $paths = array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $result->diagnostics,
        );
        self::assertNotContains('field-unspellable /children/1/children/0/value', $paths);
    }

    public function testThreeEmptyCodesRetainAllOriginalLossPaths(): void
    {
        $this->check(
            [
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                ['type' => 'code', 'value' => ''],
            ],
            "``{.c}``{.c}``\n",
            [
                ['field-unspellable', '/children/0/children/0/attrs'],
                ['field-unspellable', '/children/0/children/0/value'],
                ['structure-unspellable', '/children/0/children/1'],
                ['structure-unspellable', '/children/0/children/2'],
            ],
        );
    }

    public function testRepeatedAttributeSpellingDoesNotPreserveFirstAttribute(): void
    {
        $this->check(
            [
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
            ],
            "``{.c}``{.c}\n",
            [
                ['field-unspellable', '/children/0/children/0/attrs'],
                ['field-unspellable', '/children/0/children/0/value'],
                ['structure-unspellable', '/children/0/children/1'],
            ],
        );
    }

    public function testLaterAttributeSuffixAcrossEmptyCodeDoesNotPreserveFirstAttribute(): void
    {
        $this->check(
            [
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['a']]],
                ['type' => 'code', 'value' => ''],
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['a']]],
            ],
            "``{.a}``{.a}\n",
            [
                ['field-unspellable', '/children/0/children/0/attrs'],
                ['field-unspellable', '/children/0/children/0/value'],
                ['structure-unspellable', '/children/0/children/1'],
                ['structure-unspellable', '/children/0/children/2'],
            ],
        );
    }

    public function testEmptyAttributedCodeLosesBothFields(): void
    {
        $this->check(
            [
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                ['type' => 'code', 'value' => ''],
            ],
            "``{.c}``\n",
            [
                ['field-unspellable', '/children/0/children/0/attrs'],
                ['field-unspellable', '/children/0/children/0/value'],
                ['structure-unspellable', '/children/0/children/1'],
            ],
        );
    }

    public function testLaterEmptyCodeNodesLoseTheirBoundaries(): void
    {
        $this->check(
            [
                ['type' => 'code', 'value' => 'a', 'attrs' => ['classes' => ['c']]],
                ['type' => 'code', 'value' => ''],
                ['type' => 'code', 'value' => ''],
            ],
            "`a`{.c}``\n",
            [
                ['structure-unspellable', '/children/0/children/1'],
                ['structure-unspellable', '/children/0/children/2'],
            ],
        );
    }

    public function testShiftedLaterCodeKeepsTheMiddleStructureLoss(): void
    {
        $this->check(
            [
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['d']]],
                ['type' => 'code', 'value' => 'a'],
            ],
            "``{.c}``{.d}`a`\n",
            [
                ['field-unspellable', '/children/0/children/0/attrs'],
                ['field-unspellable', '/children/0/children/0/value'],
                ['structure-unspellable', '/children/0/children/1'],
            ],
        );
    }

    public function testShiftAcrossTextKeepsTheStructureLoss(): void
    {
        $this->check(
            [
                ['type' => 'text', 'value' => 'x'],
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                ['type' => 'text', 'value' => 'x'],
                ['type' => 'code', 'value' => 'a'],
            ],
            "x``{.c}x`a`\n",
            [
                ['structure-unspellable', '/children/0/children/1'],
            ],
        );
    }

    public function testMatchingLaterCodeThatRemainsAfterTextDoesNotShiftFirstReadback(): void
    {
        $this->check(
            [
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['a']]],
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['b']]],
                ['type' => 'text', 'value' => 'x'],
                ['type' => 'code', 'value' => '{.a}', 'attrs' => ['classes' => ['b']]],
            ],
            "``{.a}``{.b}x`{.a}`{.b}\n",
            [
                ['field-unspellable', '/children/0/children/0/attrs'],
                ['field-unspellable', '/children/0/children/0/value'],
                ['structure-unspellable', '/children/0/children/1'],
            ],
        );
    }

    public function testOtherCodeFieldsKeepTheStructureLoss(): void
    {
        $this->check(
            [
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']], 'lang' => 'de'],
                ['type' => 'code', 'value' => ''],
            ],
            "``{.c :de}``\n",
            [
                ['structure-unspellable', '/children/0/children/0'],
                ['structure-unspellable', '/children/0/children/1'],
            ],
        );
    }

    public function testAbsorbedSeparatorTextReportsEachOriginalPath8230(): void
    {
        $this->check(
            [
                [
                    'type' => 'code',
                    'value' => '',
                ], [
                    'type' => 'code',
                    'value' => '',
                ],
                ['type' => 'text', 'value' => 'x'], ['type' => 'code', 'value' => ''],
            ],
            "``x``\n",
            [
                ['field-unspellable', '/children/0/children/0/value'],
                ['structure-unspellable', '/children/0/children/1'],
                ['structure-unspellable', '/children/0/children/2'],
                ['structure-unspellable', '/children/0/children/3'],
            ],
        );
    }

    public function testHardBreakSeparatesTwoEmptyCodeRuns8231(): void
    {
        $this->check(
            [
                [
                    'type' => 'code',
                    'value' => '',
                    'attrs' => ['classes' => ['a']],
                ],
                ['type' => 'code', 'value' => ''], ['type' => 'hard_break'],
                ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['b']]],
                ['type' => 'code', 'value' => ''],
            ],
            "``{.a}``\\\n``{.b}``\n",
            [
                ['field-unspellable', '/children/0/children/0/attrs'],
                ['field-unspellable', '/children/0/children/0/value'],
                ['structure-unspellable', '/children/0/children/1'],
                ['field-unspellable', '/children/0/children/3/attrs'],
                ['field-unspellable', '/children/0/children/3/value'],
                ['structure-unspellable', '/children/0/children/4'],
            ],
        );
    }

    public function testSwallowedHardBreakKeepsFirstAttributeLoss(): void
    {
        $json = json_encode([

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                        ['type' => 'hard_break'],
                        ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $result = Carve::writeWithDiagnostics(Carve::decodeTree($json));
        $paths = array_map(static fn (Diagnostic $entry): ?string => $entry->path, $result->diagnostics);
        self::assertContains('/children/0/children/0/attrs', $paths);
    }

    public function testSyntheticTextAfterHardBreakKeepsLaterCode(): void
    {
        $json = json_encode([

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'hard_break'],
                        ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['c']]],
                        ['type' => 'code', 'value' => 'x'],
                        ['type' => 'code', 'value' => ''],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $result = Carve::writeWithDiagnostics(Carve::decodeTree($json));
        $losses = array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics);
        self::assertNotContains('structure-unspellable /children/0/children/2', $losses);
    }

    public function testCodeWithNewReadbackAttributesReportsItsNode(): void
    {
        $json = json_encode([

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'code', 'value' => ''], ['type' => 'hard_break'],
                        ['type' => 'code', 'value' => 'x'],
                        ['type' => 'code', 'value' => '', 'attrs' => ['classes' => ['a']]],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $result = Carve::writeWithDiagnostics(Carve::decodeTree($json));
        $losses = array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics);
        self::assertContains('structure-unspellable /children/0/children/2', $losses);
    }

    public function testGeneratedTextAndHardBreakRunPaths(): void
    {
        for ($seed = 0; $seed < 1000; $seed++) {
            $left = 2 + $seed % 3;
            $right = 1 + $seed % 3;
            $nodes = [];
            for ($at = 0; $at < $left; $at++) {
                $node = ['type' => 'code', 'value' => ''];
                if ($seed % 2 !== 0 && $at === 0) {
                    $node['attrs'] = ['classes' => ['a' . $seed]];
                }
                $nodes[] = $node;
            }
            $nodes[] = $seed % 2 === 0 ? ['type' => 'text', 'value' => 'x' . $seed] : ['type' => 'hard_break'];
            for ($at = 0, $count = $right + ($seed % 2); $at < $count; $at++) {
                $node = ['type' => 'code', 'value' => ''];
                if ($seed % 2 !== 0 && $at === 0) {
                    $node['attrs'] = ['classes' => ['b' . $seed]];
                }
                $nodes[] = $node;
            }
            $json = json_encode([

                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    ['type' => 'paragraph', 'children' => $nodes],
                ],
            ], JSON_THROW_ON_ERROR);
            $result = Carve::writeWithDiagnostics(Carve::decodeTree($json));
            $losses = array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics);
            $expected = ['field-unspellable /children/0/children/0/value'];
            if ($seed % 2 === 0) {
                for ($at = 1, $count = count($nodes); $at < $count; $at++) {
                    $expected[] = 'structure-unspellable /children/0/children/' . $at;
                }
            } else {
                $expected[] = 'field-unspellable /children/0/children/0/attrs';
                $expected[] = 'field-unspellable /children/0/children/' . ($left + 1) . '/attrs';
                $expected[] = 'field-unspellable /children/0/children/' . ($left + 1) . '/value';
                for ($at = 1; $at < $left; $at++) {
                    $expected[] = 'structure-unspellable /children/0/children/' . $at;
                }
                for ($at = $left + 2, $count = count($nodes); $at < $count; $at++) {
                    $expected[] = 'structure-unspellable /children/0/children/' . $at;
                }
            }
            sort($losses);
            sort($expected);
            self::assertSame($expected, $losses, (string)$seed);
        }
    }

    /**
     * @param list<array<string, string|array<string, array<int, string>>>> $children
     * @param string $source
     * @param list<array{string, string}> $expected
     */
    private function check(array $children, string $source, array $expected): void
    {
        $json = json_encode([

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => $children],
            ],
        ], JSON_THROW_ON_ERROR);
        $result = Carve::writeWithDiagnostics(Carve::decodeTree($json));
        self::assertSame($source, $result->source);
        self::assertSame($expected, array_map(
            static fn (Diagnostic $entry): array => [$entry->code->value, $entry->path],
            $result->diagnostics,
        ));
    }
}
