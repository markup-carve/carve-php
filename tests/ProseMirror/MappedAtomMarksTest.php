<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 AnApplicationNodeRendersAsItselfTest::testAnAtomInsideAMarkReceivesNoMarksUnlessItAsks.
 */
final class MappedAtomMarksTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "{*[]{.placeholder-token label=Projektname key=project.name}*}\n";

    /**
     * @var array
     */
    private const EXPECTED = [
        'type' => 'placeholderToken',
        'attrs' => ['label' => 'Projektname', 'key' => 'project.name'],
    ];

    /**
     * @return array<string, mixed>
     */
    private static function mapping(bool $marks = false): array
    {
        return [

            'nodes' => [

                'placeholderToken' => MappingEntry::declared(Placement::Inline, 'placeholder-token', ['label', 'key'], marks: $marks),
            ],
        ];
    }

    public function testAtomInsideStrongHasNoInheritedMarksAndRoundTrips(): void
    {
        $mapping = self::mapping();
        $loaded = (new ProseMirrorRenderer(mapping: $mapping))->renderSource(self::SOURCE);
        self::assertSame([self::EXPECTED], $loaded['content'][0]['content']);

        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [self::EXPECTED]]]];
        $source = (new ProseMirrorToCarve(mapping: $mapping))->convert($doc);
        $roundTrip = (new ProseMirrorRenderer(mapping: $mapping))->renderSource($source);
        self::assertSame($doc['content'][0]['content'], $roundTrip['content'][0]['content']);
    }

    public function testMappingCanRequestSurroundingMarks(): void
    {
        $loaded = (new ProseMirrorRenderer(mapping: self::mapping(true)))->renderSource(self::SOURCE);
        self::assertSame('bold', $loaded['content'][0]['content'][0]['marks'][0]['type']);
    }

    public function testEmptyContentBearingNodeKeepsSurroundingMarks(): void
    {
        $mapping = ['nodes' => ['wrap' => MappingEntry::declared(Placement::Inline, 'wrap', content: true)]];
        $loaded = (new ProseMirrorRenderer(mapping: $mapping))->renderSource("{*[]{.wrap}*}\n");
        self::assertSame('bold', $loaded['content'][0]['content'][0]['marks'][0]['type']);
        $source = (new ProseMirrorToCarve(mapping: $mapping))->convert($loaded);
        $roundTrip = (new ProseMirrorRenderer(mapping: $mapping))->renderSource($source);
        self::assertSame($loaded['content'][0]['content'], $roundTrip['content'][0]['content']);
    }

    public function testCallbackKeepsItsExplicitMarks(): void
    {
        $mapping = [

            'nodes' => [

                'placeholderToken' => MappingEntry::custom(
                    fromTree: static fn (Node $node): ?array => $node instanceof Span
                        && ($node->attrs?->classes[0] ?? null) === 'placeholder-token'
                            ? self::EXPECTED + ['marks' => [['type' => 'italic']]] : null,
                ),
            ],
        ];
        $loaded = (new ProseMirrorRenderer(mapping: $mapping))->renderSource(self::SOURCE);
        self::assertSame('italic', $loaded['content'][0]['content'][0]['marks'][0]['type']);
        self::assertCount(1, $loaded['content'][0]['content'][0]['marks']);
    }
}
