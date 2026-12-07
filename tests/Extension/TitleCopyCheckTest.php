<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Extension\NavTree;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\ViewCheck;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * carve-php#5978: the view check reads a title copy as its template, and still gives the result of the full check.
 */
final class TitleCopyCheckTest extends TestCase
{
    public function testATemplateIsWalkedAgainInADeeperPlace(): void
    {
        $template = self::emphasis(NavTree::text('t'));
        $deep = Extensions::copy($template);
        $copies = [spl_object_id($deep) => [$deep, $template]];
        $nested = $deep;
        for ($i = 0; $i < Tables::INLINE_DEPTH; $i++) {
            $nested = self::emphasis($nested);
        }
        $view = self::document([new Node('paragraph', [$template]), new Node('paragraph', [$nested])]);

        self::assertFalse(self::fullCheck($view));
        self::assertFalse(ViewCheck::passes($view, [], $copies));

        $shallow = Extensions::copy($template);
        $view = self::document([new Node('paragraph', [$template]), new Node('paragraph', [self::emphasis($shallow)])]);
        self::assertTrue(self::fullCheck($view));
        self::assertTrue(ViewCheck::passes($view, [], [spl_object_id($shallow) => [$shallow, $template]]));
    }

    public function testATemplateIsCheckedAgainInAnotherKindOfPlace(): void
    {
        $template = NavTree::text('t');
        $copy = Extensions::copy($template);
        $view = self::document([new Node('paragraph', [$template]), $copy]);

        self::assertFalse(self::fullCheck($view));
        self::assertFalse(ViewCheck::passes($view, [], [spl_object_id($copy) => [$copy, $template]]));
    }

    public function testAnInvalidTemplateFailsInEveryPlace(): void
    {
        $template = NavTree::text('t');
        $template->f['value'] = 5;
        $copy = Extensions::copy($template);
        $view = self::document([new Node('paragraph', [NavTree::text('x')]), new Node('paragraph', [$copy])]);

        self::assertFalse(self::fullCheck($view));
        self::assertFalse(ViewCheck::passes($view, [], [spl_object_id($copy) => [$copy, $template]]));
    }

    private static function resolved(string $source): Node
    {
        $captured = null;
        $transform = static function (Node $view) use (&$captured): Node {
            $captured = Extensions::copy($view);

            return $view;
        };
        $spy = new ExtensionDefinition('x.spy', '1', documentTransform: new EngineViewTransform($transform));
        Carve::render($source, ...Opts::render(['extensions' => [$spy]]));
        self::assertInstanceOf(Node::class, $captured);

        return $captured;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $children
     */
    private static function document(array $children): Node
    {
        $view = self::resolved("x\n");
        $view->children = $children;

        return $view;
    }

    private static function emphasis(Node $child): Node
    {
        return new Node('emphasis', [$child]);
    }

    private static function fullCheck(Node $view): bool
    {
        try {
            TreeReader::checkTreeOf($view, []);
        } catch (Throwable) {
            return false;
        }

        return true;
    }
}
