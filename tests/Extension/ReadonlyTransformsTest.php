<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReadonlyTransformsTest extends TestCase
{
    public function testAReadonlyTransformRendersOnReadonlyNodes(): void
    {
        $append = new DocumentTransform('append', static fn (Document $view): Document => $view->withChildren([
            ...$view->children,
            new Paragraph([new Text('After.')]),
        ]));

        $result = (new ReadonlyTransforms())->of("# A\n\nText.\n", [$append], null, null);

        self::assertNotNull($result);
        self::assertSame(
            Engine::renderWithDocumentTransforms("# A\n\nText.\n", [$append])->html,
            $result->html,
        );
    }

    public function testAChangedViewDerivesItsHeadingIdsAgain(): void
    {
        $first = new DocumentTransform('first', static fn (Document $view): Document => $view->withChildren([
            new Heading([new Text('A')], 1),
            ...$view->children,
        ]));

        $html = Carve::renderWithDocumentTransforms("# A\n", [$first])->html;

        self::assertStringContainsString('<section id="A">', $html);
        self::assertStringContainsString('<section id="A-2">', $html);
    }

    /**
     * A node the readonly renderer cannot resolve again sends the render to the engine path after the transform ran;
     * the engine path uses what it gave instead of calling it again.
     */
    public function testATransformRunsOnceWhenTheRenderFallsBack(): void
    {
        $calls = 0;
        $define = new DocumentTransform('define', static function (Document $view) use (&$calls): Document {
            $calls++;

            return $view->withChildren([...$view->children, new LinkReferenceDefinition('/x', 'x', 'link')]);
        });
        $note = new DocumentTransform('note', static function (Document $view) use (&$calls): Document {
            $calls++;

            return $view->withChildren([...$view->children, new Footnote([new Paragraph([new Text('N.')])], 'n', 'note')]);
        });
        $failing = new DocumentTransform('failing', static function () use (&$calls): Document {
            $calls++;

            throw new RuntimeException('boom');
        });

        $result = Carve::renderWithDocumentTransforms("Hello [x][].\n", [$failing, $define, $note]);

        self::assertSame(3, $calls);
        $expected = Engine::renderWithDocumentTransforms("Hello [x][].\n", [$failing, $define, $note]);
        self::assertSame($expected->html, $result->html);
        self::assertSame($expected->codes(), $result->codes());
        self::assertStringContainsString('<a href="/x">x</a>', $result->html);
    }

    public function testARegisteredReadonlyTransformRunsOnce(): void
    {
        $calls = 0;
        $define = static function (Document $view) use (&$calls): Document {
            $calls++;

            return $view->withChildren([...$view->children, new LinkReferenceDefinition('/x', 'x', 'link')]);
        };
        $definition = new ExtensionDefinition('host.define', '1', documentTransform: $define);
        $options = new Options(extensions: [$definition]);

        $result = Carve::renderWithDocumentTransforms("Hello [x][].\n", [], $options);

        self::assertSame(1, $calls);
        self::assertSame(Engine::renderWithDocumentTransforms("Hello [x][].\n", [], $options)->html, $result->html);
    }
}
