<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class QuoteVisibilityTest extends TestCase
{
    public function testEmptyDegradedBlocksLeaveOneVisibleParagraph(): void
    {
        $options = new Options(profile: RenderProfile::Comment);
        $empty = "> :::\n> :::\n";
        foreach (["> x\n" . $empty, $empty . "> x\n"] as $source) {
            foreach ([$source, Carve::parse($source)] as $input) {
                $result = Carve::renderWithDiagnostics($input, $options);
                self::assertSame('<blockquote><p>x</p></blockquote>', $result->html);
                self::assertSame(['profile-construct-degraded'], $result->codes());
            }
        }
    }

    public function testEachSurvivingParagraphCounts(): void
    {
        $options = new Options(profile: RenderProfile::Comment);
        $source = "> x\n> :::\n> y\n> :::\n";
        $expected = "<blockquote>\n  <p>x</p>\n  <p>y</p>\n</blockquote>";
        self::assertSame($expected, Carve::render($source, $options));
        self::assertSame($expected, Carve::render(Carve::parse($source), $options));
    }

    public function testLongDescriptionFollowsTheEnclosingBlock(): void
    {
        $image = '<p>a <img src="i" alt="x" longdesc="/d"></p>';
        $paragraph = '<p>a <img src="i" alt="x"></p>';
        $description = '<p><a href="/d">/d</a></p>';
        $cases = [
            '' => "<blockquote>{$paragraph}</blockquote>\n{$description}",
            '<p>y</p>' => "<blockquote>\n  {$paragraph}\n  {$description}\n  <p>y</p>\n</blockquote>",
        ];
        foreach ($cases as $sibling => $expected) {
            $tree = Carve::importDocument('<blockquote>' . $image . $sibling . '</blockquote>')->tree;
            self::assertSame($expected, Carve::render($tree));
            $renderer = new TypedHtmlRenderer(EngineOptions::from([], ['parse', 'resolve', 'render']));
            self::assertSame($expected, $renderer->render($tree));
        }
    }

    public function testParagraphOwnsItsDiagnostics(): void
    {
        $source = "> {data-carve-raw=html}\n> a\n>\n> b\n";
        foreach ([$source, Carve::parse($source)] as $input) {
            $result = Carve::renderWithDiagnostics($input);
            self::assertSame(['carrier-attribute-dropped'], $result->codes());
            self::assertSame('/children/0/children/0', $result->diagnostics[0]->path);
        }
    }

    public function testLongDescriptionsRenderInDocumentOrder(): void
    {
        $paragraphs = [];
        foreach (['one', 'two'] as $name) {
            $image = new Image(src: $name, alt: $name, longDescription: [new CodeBlock($name . "\n")]);
            $paragraphs[] = new Paragraph([new Text('See '), $image]);
        }
        $tree = new Document([new BlockQuote($paragraphs)]);
        $seen = [];
        $options = new Options(codeBlockRenderer: function (CodeBlock $block, string $html) use (&$seen): string {
            $seen[] = $block->value;

            return $html;
        });
        Carve::render($tree, $options);
        self::assertSame(["one\n", "two\n"], $seen);
    }
}
