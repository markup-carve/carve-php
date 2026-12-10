<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Closure;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7093, C2-A-171, C2-A-188, CC-3359: a host's tree nested past the block or inline depth is refused on the
 * readonly render and export paths with the error `decodeTree()` and the engine path raise.
 */
final class ReadonlyTreeDepthTest extends TestCase
{
    /**
     * @return array<string, array{\Closure(\MarkupCarve\Carve\Ast\Generated\Document): mixed}>
     */
    public static function paths(): array
    {
        $small = new Document([new Paragraph([new Text('b')])], '3.0');

        return [
            'render' => [static fn (Document $t): mixed => Carve::render($t)],
            'renderWithDiagnostics' => [static fn (Document $t): mixed => Carve::renderWithDiagnostics($t)],
            'renderView' => [static fn (Document $t): mixed => Carve::renderView($t)],
            'renderWithDocumentTransforms' => [static fn (Document $t): mixed => Carve::renderWithDocumentTransforms($t, [])],
            'renderDiff after' => [static fn (Document $t): mixed => Carve::renderDiff($small, $t)],
            'renderDiff before' => [static fn (Document $t): mixed => Carve::renderDiff($t, $small)],
            'markdown' => [static fn (Document $t): mixed => (new MarkdownExporter())->export($t)],
            'plain' => [static fn (Document $t): mixed => (new PlainTextExporter())->export($t)],
            'ansi' => [static fn (Document $t): mixed => (new AnsiExporter())->export($t)],
        ];
    }

    #[DataProvider('paths')]
    public function testBlocksPastTheDepthAreRefused(Closure $path): void
    {
        $this->assertRefusedAsTheEngineRefuses(self::blocks(201), $path);
    }

    #[DataProvider('paths')]
    public function testInlinesPastTheDepthAreRefused(Closure $path): void
    {
        $this->assertRefusedAsTheEngineRefuses(self::inlines(201), $path);
    }

    #[DataProvider('paths')]
    public function testTreesAtTheDepthRender(Closure $path): void
    {
        $path(self::blocks(200));
        $path(self::inlines(200));
        $this->addToAssertionCount(1);
    }

    private function assertRefusedAsTheEngineRefuses(Document $tree, Closure $path): void
    {
        try {
            Engine::render(TypedSources::internal($tree), []);
            $this->fail('The engine path renders the tree.');
        } catch (CarveTreeError $engine) {
            $this->assertSame(TreeErrorReason::TooDeep, $engine->reason);
        }
        try {
            Carve::decodeTree(Carve::encodeTree($tree));
            $this->fail('decodeTree() reads the tree.');
        } catch (CarveTreeError $decoded) {
            $this->assertSame($engine->getMessage(), $decoded->getMessage());
        }
        try {
            $path($tree);
            $this->fail('The readonly path writes the tree.');
        } catch (CarveTreeError $e) {
            $this->assertSame(TreeErrorReason::TooDeep, $e->reason);
            $this->assertSame($engine->path, $e->path);
            $this->assertSame($engine->getMessage(), $e->getMessage());
        }
    }

    /**
     * Block quotes and divs in turn around a paragraph, `$levels` deep.
     */
    private static function blocks(int $levels): Document
    {
        $block = new Paragraph([new Text('a')]);
        for ($i = 0; $i < $levels; $i++) {
            $block = $i % 2 === 0 ? new BlockQuote([$block]) : new Div([$block]);
        }

        return new Document([new Paragraph([new Text('sibling')]), $block], '3.0');
    }

    /**
     * Emphasis and links in turn around a text, `$levels` deep.
     */
    private static function inlines(int $levels): Document
    {
        $inline = new Text('a');
        for ($i = 0; $i < $levels; $i++) {
            $inline = $i % 2 === 0 ? new Emphasis([$inline]) : new Link([$inline], 'u');
        }

        return new Document([new Paragraph([$inline])], '3.0');
    }
}
