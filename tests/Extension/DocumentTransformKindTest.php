<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Node;
use PHPUnit\Framework\TestCase;

/**
 * An engine-view document transform may rewrite a node's `type`; the kind the engine reads follows it.
 */
final class DocumentTransformKindTest extends TestCase
{
    public function testLaterTransformsSeeTheRewrittenKind(): void
    {
        $retype = static function (Node $view): Node {
            $first = $view->children[0] ?? Node::of(NodeType::Paragraph);
            $first->type = 'heading';
            $first->f['level'] = 1;

            return $view;
        };
        $seen = [];
        $probe = static function (Node $view) use (&$seen): Node {
            $seen[] = ($view->children[0] ?? null)?->kind;

            return $view;
        };
        $result = Carve::renderWithDocumentTransforms(
            "First.\n\nSecond.\n",
            [
                new DocumentTransform('retype', new EngineViewTransform($retype)),
                new DocumentTransform('probe', new EngineViewTransform($probe)),
            ],
        );

        self::assertSame([NodeType::Heading], $seen);
        self::assertStringContainsString('<h1>First.</h1>', $result->html);
        self::assertSame([], $result->diagnostics);
    }

    public function testSyncReachesNodesInNestedFieldArrays(): void
    {
        $inner = Node::of(NodeType::Paragraph);
        $holder = Node::of(NodeType::BlockExtension);
        $holder->f['slots'] = ['body' => [$inner]];
        $inner->type = 'heading';
        $holder->syncKinds();

        self::assertSame(NodeType::Heading, $inner->kind);
    }

    public function testRetypedRootFailsTheTransform(): void
    {
        $retype = static function (Node $view): Node {
            $view->type = 'paragraph';

            return $view;
        };
        $result = Carve::renderWithDocumentTransforms("First.\n", [new DocumentTransform('retype', new EngineViewTransform($retype))]);

        self::assertSame(Carve::render("First.\n"), $result->html);
        self::assertSame(['extension-transform-failed'], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }
}
