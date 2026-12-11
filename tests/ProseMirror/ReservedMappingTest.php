<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use InvalidArgumentException;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReservedMappingTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function reservedAttributes(): iterable
    {
        foreach (['nodes' => 'node', 'marks' => 'mark'] as $kind => $label) {
            foreach (['id', 'ID', 'class', 'Class'] as $attribute) {
                yield $kind . ' ' . $attribute => [$kind, $attribute];
            }
        }
    }

    #[DataProvider('reservedAttributes')]
    public function testDeclaredMappingRefusesReservedAttributeAtConstruction(string $kind, string $attribute): void
    {
        $mapping = [$kind => ['mention' => MappingEntry::declared(Placement::Inline, 'mention', [$attribute])]];
        $label = $kind === 'nodes' ? 'node' : 'mark';
        $message = sprintf(
            'option mapping: the %s "mention" cannot keep the attribute "%s": '
                . 'Carve folds a key named id or class into the node\'s id and classes (C2-A-034). '
                . 'Map it with toTree and fromTree, for example as data-id.',
            $label,
            $attribute,
        );
        foreach ([ProseMirrorToCarve::class, ProseMirrorRenderer::class] as $bridge) {
            try {
                new $bridge($mapping);
                self::fail($bridge . ' accepted ' . $attribute);
            } catch (InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
    }
}
