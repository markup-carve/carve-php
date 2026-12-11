<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypeError;

final class TypedMappingApiTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string|array<string, string>|null}>
     */
    public static function invalidEntries(): array
    {
        return [
            'node array' => ['nodes', 'badge', ['as' => 'span', 'class' => 'badge']],
            'mark array' => ['marks', 'badge', ['as' => 'span', 'class' => 'badge']],
            'node scalar' => ['nodes', 'badge', 'span'],
            'mark null' => ['marks', 'badge', null],
        ];
    }

    #[DataProvider('invalidEntries')]
    public function testBothConstructorsRejectNonEntryValues(string $kind, string $name, array|string|null $value): void
    {
        foreach ([ProseMirrorToCarve::class, ProseMirrorRenderer::class] as $bridge) {
            try {
                new $bridge([$kind => [$name => $value]]);
                self::fail($bridge . ' accepted a non-entry mapping value');
            } catch (CarveOptionError $error) {
                self::assertSame('/mapping/' . $kind . '/' . $name, $error->path);
                self::assertStringContainsString('MappingEntry object', $error->getMessage());
            }
        }
    }

    public function testADeclaredMarkMustBeASpan(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('the mark "badge" needs "as" (span)');
        new ProseMirrorRenderer(['marks' => ['badge' => MappingEntry::declared(Placement::Block, 'badge')]]);
    }

    public function testDeclaredPlacementIsClosedAtConstruction(): void
    {
        $inline = MappingEntry::declared(Placement::Inline, 'badge');
        $block = MappingEntry::declared(Placement::Block, 'badge');
        self::assertSame(Placement::Inline, $inline->as);
        self::assertSame(Placement::Block, $block->as);
        self::assertSame('span', $inline->as->value);
        self::assertSame('div', $block->as->value);

        $this->expectException(TypeError::class);
        MappingEntry::declared('section', 'badge');
    }

    public function testConstructorRejectsStringPlacement(): void
    {
        $this->expectException(TypeError::class);
        new MappingEntry('section', 'badge');
    }

    public function testACustomEntryNeedsAtLeastOneCallback(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('needs toTree or fromTree');
        new ProseMirrorToCarve(['nodes' => ['badge' => MappingEntry::custom()]]);
    }

    public function testTypedChildHelpersKeepEditorPointers(): void
    {
        $mapping = [

            'nodes' => [

                'host' => MappingEntry::custom(
                    toTree: static fn (array $pm, array $helpers): Div => new Div($helpers['blocks']($pm['content'])),
                ),
            ],
        ];
        $doc = [

            'type' => 'doc',
            'content' => [
                [
                    'type' => 'host',
                    'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x']]]],
                ],
            ],
        ];

        $pointers = (new ProseMirrorToCarve($mapping))->toTreeWithOrigins($doc)->pointers;
        self::assertSame('/content/0/content/0', $pointers['/children/0/children/0']);
        self::assertSame('/content/0/content/0/content/0', $pointers['/children/0/children/0/children/0']);
    }
}
