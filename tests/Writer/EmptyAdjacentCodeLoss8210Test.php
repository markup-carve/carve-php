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
