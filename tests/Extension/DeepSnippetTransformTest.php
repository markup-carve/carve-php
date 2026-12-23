<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\Transforms;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DeepSnippetTransformTest extends TestCase
{
    public function testGlossaryInsideExpandedContents(): void
    {
        $open = str_repeat('[', 150);
        $close = str_repeat(']{.x}', 150);
        foreach ([2, 3] as $copies) {
            $source = '';
            for ($i = 0; $i < $copies; $i++) {
                $body = $i + 1 === $copies ? ':term[API]' : '{{ $s' . ($i + 1) . ' }}';
                $source .= '{$s' . $i . '}: ' . $open . $body . $close . "\n";
            }
            $source .= "\nSee {{ \$s0 }}.\n\n::: glossary\n:: API\n: An interface.\n:::\n";
            $extensions = ['carve.glossary', 'carve.term'];
            $options = Opts::render([
                'extensions' => $extensions,
                'renderers' => ['carve.glossary' => 'standard', 'carve.term' => 'standard'],
            ]);
            $html = '<p>See ' . str_repeat('<span class="x">', 150 * $copies)
                . '<a href="#gloss-API" class="term">API</a>' . str_repeat('</span>', 150 * $copies)
                . ".</p>\n<div class=\"glossary\">\n  <dl class=\"glossary\">\n"
                . "    <dt id=\"gloss-API\">API</dt>\n    <dd>An interface.</dd>\n  </dl>\n</div>";
            self::assertSame($html, Carve::render($source, ...$options));
            $tree = Carve::parse($source, Opts::of(['extensions' => $extensions]));
            self::assertSame($html, Carve::render($tree, ...$options));
        }
    }

    public function testAnUnrelatedReplacementGetsNoCopyDepth(): void
    {
        $source = '{$s}: ' . str_repeat('[', 101) . 'A' . str_repeat(']{.x}', 101)
            . "\n\nSee " . str_repeat('[', 100) . '{{ $s }}' . str_repeat(']{.x}', 100);
        $replace = new DocumentTransform('replace', function (Document $view): Document {
            $node = new Text('New.');
            for ($i = 0; $i < 201; $i++) {
                $node = new Span([$node]);
            }

            return $view->withChildren([$view->children[0], new Paragraph([new Text('See '), $node])]);
        });
        $result = Carve::renderWithDocumentTransforms($source, [$replace]);
        self::assertContains('extension-transform-failed', $result->codes());
        self::assertStringNotContainsString('New.', $result->html);
    }

    public function testRemovingAFootnoteCanMoveTwoSpansUpOneLevel(): void
    {
        foreach ([100, 150] as $depth) {
            $open = str_repeat('[', $depth);
            $close = str_repeat(']{.x}', $depth);
            $source = '{$s}: ' . $open . 'x ^[foo [A]{.a} [B]{.b}]' . $close . "\n\nSee " . $open . '{{ $s }}' . $close;
            $result = Carve::renderWithDocumentTransforms($source, Transforms::inlineFootnotesToParentheses()->transforms());
            self::assertNotContains('extension-transform-failed', $result->codes());
            self::assertStringContainsString('(foo <span class="a">A</span> <span class="b">B</span>)', $result->html);
        }
    }

    public function testTableOfContentsMovesACopyWithoutChangingItsDepth(): void
    {
        $source = '{$s}: ' . str_repeat('[', 101) . 'A' . str_repeat(']{.x}', 101)
            . "\n\n= Heading\n\nSee " . str_repeat('[', 100) . '{{ $s }}' . str_repeat(']{.x}', 100);
        $options = Opts::of(['extensions' => [Navigation::tableOfContents()], 'renderers' => ['carve.toc' => 'standard']]);
        foreach ([$source, Carve::parse($source)] as $input) {
            $result = Carve::renderWithDiagnostics($input, $options);
            self::assertNotContains('extension-transform-failed', $result->codes());
            self::assertStringContainsString('<nav', $result->html);
        }
    }

    public function testACopyCannotSupplyDepthToADifferentAncestry(): void
    {
        $source = '{$s}: ' . str_repeat('[', 101) . 'A' . str_repeat(']{.x}', 101)
            . "\n\nSee " . str_repeat('[', 100) . '{{ $s }}' . str_repeat(']{.x}', 100);
        $replace = new DocumentTransform('replace', function (Document $view): Document {
            $node = new Span([new Code('A')], attrs: new Attributes(classes: ['x']));
            for ($i = 0; $i < 200; $i++) {
                $node = new Strong([$node]);
            }

            return $view->withChildren([$view->children[0], new Paragraph([new Text('See '), $node])]);
        });
        $result = Carve::renderWithDocumentTransforms($source, [$replace]);
        self::assertContains('extension-transform-failed', $result->codes());
    }

    public function testUnwrappedTextCanChangeInsideRetainedParents(): void
    {
        $open = str_repeat('[', 101);
        $close = str_repeat(']{.x}', 101);
        $source = '{$s}: ' . $open . 'x ^[foo]' . $close . "\n\nSee " . $open . '{{ $s }}' . $close;
        $result = Carve::renderWithDocumentTransforms($source, Transforms::inlineFootnotesToParentheses()->transforms());
        self::assertNotContains('extension-transform-failed', $result->codes());
        self::assertStringContainsString('(foo)', $result->html);
    }
}
