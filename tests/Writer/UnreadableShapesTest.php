<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\CarveEngine;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\UnreadableShapes;
use MarkupCarve\Carve\Writer\Writer;
use MarkupCarve\Carve\Writer\WriterInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a tree that lost something is written again on the recovery path, which cannot help a shape that no source
 * gives. A tree that holds one keeps its first write.
 */
final class UnreadableShapesTest extends TestCase
{
    /**
     * @var array
     */
    private const SOFT = ['type' => 'soft_break'];

    /**
     * @var array
     */
    private const HARD = ['type' => 'hard_break'];

    /**
     * @var array
     */
    private const COMMENT = ['type' => 'comment', 'form' => 'line', 'value' => ' c'];

    /**
     * @param array<string, mixed> $block
     */
    #[DataProvider('unreadable')]
    public function testShapeThatNoSourceGivesIsLost(array $block): void
    {
        $tree = self::tree($block);
        $this->assertTrue(self::holds($tree));
        $this->assertNotSame([], Writer::writeWithDiagnostics($tree)->diagnostics);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function unreadable(): array
    {
        $code = static fn (string $value): array => ['type' => 'code', 'value' => $value];

        return [
            'a soft break at the start' => [self::paragraph(self::SOFT, self::text('a'))],
            'a soft break at the end' => [self::paragraph(self::text('a'), self::SOFT)],
            'two soft breaks' => [self::paragraph(self::text('a'), self::SOFT, self::SOFT, self::text('b'))],
            'a blank at the start' => [self::paragraph(self::text(' a'))],
            'a line comment at the start' => [self::paragraph(self::COMMENT, self::SOFT, self::text('a'))],
            'a text behind a line comment' => [self::paragraph(self::text('a'), self::COMMENT, self::text('b'))],
            'two bare code spans' => [self::paragraph($code('a'), $code('b'))],
            'a blank line in a code span' => [self::paragraph(self::text('a'), $code("x\n\ny"))],
            'a soft break in a line' => [self::line(self::text('a'), self::SOFT, self::text('b'))],
            'a hard break within a line' => [self::line(self::text('a'), self::HARD, self::text('b'))],
            'a description without a term' => [
                [

                    'type' => 'definition_list',
                    'children' => [
                        ['type' => 'definition_description', 'children' => [self::paragraph(self::text('a'))]],
                    ],
                ],
            ],
        ];
    }

    #[DataProvider('readable')]
    public function testParsedTreeHoldsNoSuchShape(string $source): void
    {
        $this->assertFalse((new UnreadableShapes())->in((new CarveEngine())->parse($source)));
    }

    /**
     * @return array<array{string}>
     */
    public static function readable(): array
    {
        return [
            ["a\nb\n"], ["a %% c\nb\n"], ["`a`{.c}`b`\n"], ["%% c\n\na\n"], ["- %% c\n  a\n"], ["\\\na\n"], ["{%  c  %}\na\n"],
            ["> a\n> %% c\n>\n> b\n"], ["::: |\n  a\\\nb\n:::\n"], [":: t\n: d\n"], ["| a %% c |\n+ b |\n"],
            ["{table}\n```csv\na\n b\n```\n"], ["{.hardbreaks}\n:::\na %% c\nb\n:::\n"],
        ];
    }

    public function testBlankThatTheWriterLeavesOutHidesNoLineEnd(): void
    {
        $blocks = [
            self::paragraph(self::text('a'), self::COMMENT, self::text(' '), self::SOFT, self::text('b')),
            self::line(self::text('a'), self::HARD, self::text(' ')),
        ];
        foreach ($blocks as $block) {
            $this->assertFalse(self::holds(self::tree($block)));
            $this->assertSame([], Writer::writeWithDiagnostics(self::tree($block))->diagnostics);
        }
    }

    /**
     * The blank before the soft break is left out, so only the tree without it is written.
     */
    public function testTrimmedTreeKeepsItsLosses(): void
    {
        $tree = self::tree(self::paragraph(self::SOFT, self::text('a '), self::SOFT, self::text('^[[{k="]"}]')));
        $written = Writer::writeWithDiagnostics($tree);
        $this->assertSame("\na\n^[[{k=\"]\"}]\n", $written->source);
        $this->assertSame(
            ['/children/0/children/0'],
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    /**
     * @param array<string, mixed> $tree
     */
    private static function holds(array $tree): bool
    {
        $document = (new WriterInput())->node($tree);
        self::assertInstanceOf(Document::class, $document);

        return (new UnreadableShapes())->in($document);
    }

    /**
     * @param array<string, mixed> ...$blocks
     *
     * @return array<string, mixed>
     */
    private static function tree(array ...$blocks): array
    {
        return ['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function paragraph(array ...$children): array
    {
        return ['type' => 'paragraph', 'children' => $children];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function line(array ...$children): array
    {
        return ['type' => 'line_block', 'children' => [['type' => 'line', 'children' => $children]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
