<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Output\Content;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Snippet\Expander;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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

    private function describedParagraph(): Paragraph
    {
        $description = new Paragraph([new Text('description')]);
        $image = new Image(src: 'i', alt: 'x', longDescription: [$description]);

        return new Paragraph([new Text('x'), $image]);
    }

    public function testAnEmptyFallbackDoesNotEncloseTheDescription(): void
    {
        $paragraph = $this->describedParagraph();
        $empty = new BlockExtension([], 'shop.card', [], '1');
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $expected = '<blockquote><p>x<img src="i" alt="x"></p></blockquote>' . "\n<p>description</p>";
        foreach ([[$paragraph, $empty], [$empty, $paragraph]] as $children) {
            $tree = new Document([new BlockQuote($children)], extensions: [$declaration]);
            self::assertSame($expected, Carve::render($tree));
            self::assertSame($expected, Engine::renderWithDiagnostics(TypedSources::input($tree))->html);
        }
    }

    public function testADegradedImageDoesNotLeaveItsDescriptionBehind(): void
    {
        $comment = new Comment(CommentForm::Line, 'note');
        $tree = new Document([new BlockQuote([$this->describedParagraph(), $comment])]);
        $options = new Options(profile: RenderProfile::Comment);
        $expected = '<blockquote><p>x[img: x]</p></blockquote>';
        self::assertSame($expected, Carve::render($tree, $options));
        self::assertSame($expected, Carve::renderWithDiagnostics($tree, $options)->html);
    }

    public function testQuoteMeasurementDoesNotConsumeDerivedText(): void
    {
        $tree = Carve::parse("{#h}\n= ABC\n\n> x\n> | </#h> |\n");
        $tree = $tree->withChildren([...$tree->children, $this->describedParagraph()]);
        $options = new Options(profile: RenderProfile::Comment);
        Expander::$testLimits = ['derivedTextBytes' => 3];
        try {
            $result = Engine::renderWithDiagnostics(TypedSources::input($tree), $options);
        } finally {
            Expander::$testLimits = null;
        }
        self::assertStringContainsString('<p>ABC</p>', $result->html);
        self::assertNotContains('derived-text-budget', $result->codes());
    }

    public function testFallbackVisibilityUsesEmittedAttributesAndProfile(): void
    {
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $options = new Options(profile: RenderProfile::Article);
        $dropped = new Attributes(keyValues: [['data-carve-raw', 'html']]);
        $empty = new BlockExtension([], 'shop.card', [], '1', attrs: $dropped);
        $degraded = new BlockExtension([], 'shop.card', [new RawBlock('latex', 'a')], '1');
        $paragraph = '<p>x<img src="i" alt="x"></p>';
        $cases = [
            [$empty, "<blockquote>\n  {$paragraph}\n  <p>description</p>\n  <div>\n\n  </div>\n</blockquote>"],
            [$degraded, "<blockquote>\n  {$paragraph}\n  <p>description</p>\n  <p>a</p>\n</blockquote>"],
        ];
        foreach ($cases as [$extension, $expected]) {
            $quote = new BlockQuote([$this->describedParagraph(), $extension]);
            $tree = new Document([$quote], extensions: [$declaration]);
            self::assertSame($expected, Carve::render($tree, $options));
            self::assertSame($expected, Engine::renderWithDiagnostics(TypedSources::input($tree), $options)->html);
        }
    }

    public function testTheRenderedImageOwnsTheDescription(): void
    {
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $description = new Paragraph([new Text('visible')]);
        $image = new Image(src: 'shown', alt: 'y', longDescription: [$description]);
        $expected = '<blockquote><p>x<img src="shown" alt="y"></p></blockquote>' . "\n<p>visible</p>";
        foreach ([[], $this->describedParagraph()->children] as $hidden) {
            $extension = new InlineExtension($hidden, 'shop.card', '1', fallback: [$image]);
            $quote = new BlockQuote([new Paragraph([new Text('x'), $extension])]);
            $tree = new Document([$quote], extensions: [$declaration]);
            self::assertSame($expected, Carve::render($tree));
            self::assertSame($expected, Engine::renderWithDiagnostics(TypedSources::input($tree))->html);
        }
    }

    public function testIncludeExpansionInsideAnExtensionFallback(): void
    {
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $empty = new IncludeNode('a', file: 'a', children: []);
        $paragraph = $this->describedParagraph();
        $expected = '<blockquote><p>x<img src="i" alt="x"></p></blockquote>' . "\n<p>description</p>";
        foreach ([$empty, new IncludeNode('b', file: 'b', children: [$empty])] as $include) {
            $extension = new BlockExtension([], 'shop.card', [$include], '1');
            $tree = new Document([new BlockQuote([$paragraph, $extension])], extensions: [$declaration]);
            self::assertSame($expected, Carve::render($tree));
            self::assertSame($expected, Engine::renderWithDiagnostics(TypedSources::input($tree))->html);
        }
    }

    public function testAnInnerDescriptionRemainsABlockWhenTheNextRendererFails(): void
    {
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $extension = new BlockExtension([], 'shop.card', [], '1');
        $definition = new ExtensionDefinition('shop.card', '1', renderer: fn (): never => throw new RuntimeException('failed'));
        $options = new Options(extensions: [$definition]);
        $paragraph = $this->describedParagraph();
        $expected = "<blockquote>\n  " . '<p>x<img src="i" alt="x"></p>' . "\n  <p>description</p>\n</blockquote>";
        foreach ([[$paragraph, $extension], [$extension, $paragraph]] as $children) {
            $tree = new Document([new BlockQuote($children)], extensions: [$declaration]);
            self::assertSame($expected, Carve::render($tree, $options));
            self::assertSame($expected, Engine::renderWithDiagnostics(TypedSources::input($tree), $options)->html);
        }
    }

    public function testTheOnlyDescriptionCanComeFromAFailedRenderersFallback(): void
    {
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $description = new Paragraph([new Text('visible')]);
        $image = new Image(src: 'shown', alt: 'y', longDescription: [$description]);
        $extension = new InlineExtension([], 'shop.card', '1', fallback: [$image]);
        $definition = new ExtensionDefinition('shop.card', '1', renderer: fn (): never => throw new RuntimeException('failed'));
        $options = new Options(profile: RenderProfile::Article, extensions: [$definition]);
        $quote = new BlockQuote([new Paragraph([new Text('x'), $extension])]);
        $tree = new Document([$quote], extensions: [$declaration]);
        $expected = '<blockquote><p>x<img src="shown" alt="y"></p></blockquote>' . "\n<p>visible</p>";
        self::assertSame($expected, Carve::render($tree, $options));
        self::assertSame($expected, Engine::renderWithDiagnostics(TypedSources::input($tree), $options)->html);
    }

    public function testTheFootnoteDescriptionFollowsTheImageInTheNote(): void
    {
        $image = new Image(src: 'i', alt: 'x', longDescription: [new Paragraph([new Text('description')])]);
        $paragraph = new Paragraph([new Text('a '), new InlineFootnote([$image])]);
        $doc = new Document([new BlockQuote([$paragraph])]);
        foreach ([Carve::render($doc), Engine::renderWithDiagnostics(TypedSources::input($doc))->html] as $html) {
            self::assertSame(1, substr_count($html, '<p>description</p>'));
            self::assertStringContainsString("</a></p>\n      <p>description</p>\n    </li>", $html);
        }
    }

    public function testSilentParagraphInAnExpandedFallback(): void
    {
        $paragraph = new Paragraph([new RawInline('latex', '')]);
        $include = new IncludeNode('a', file: 'a', children: [$paragraph]);
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $extension = new BlockExtension([], 'shop.card', [$include], '1');
        $tree = new Document([new BlockQuote([$this->describedParagraph(), $extension])], extensions: [$declaration]);
        $options = new Options(profile: RenderProfile::Article);
        $expected = '<blockquote><p>x<img src="i" alt="x"></p></blockquote>' . "\n<p>description</p>";
        self::assertSame($expected, Carve::render($tree, $options));
        self::assertSame($expected, Engine::renderWithDiagnostics(TypedSources::input($tree), $options)->html);
    }

    public function testEmptyIncludesDoNotAddDescriptionLines(): void
    {
        $include = new IncludeNode('a', file: 'a', children: []);
        $expected = '<blockquote><p>x<img src="i" alt="x"></p></blockquote>';
        foreach ([[], [new Paragraph([new Text('description')])]] as $body) {
            $image = new Image(src: 'i', alt: 'x', longDescription: [$include, ...$body]);
            $tree = new Document([new BlockQuote([new Paragraph([new Text('x'), $image])])]);
            $html = $expected . ($body === [] ? '' : "\n<p>description</p>");
            self::assertSame($html, Carve::render($tree));
            self::assertSame($html, Engine::renderWithDiagnostics(TypedSources::input($tree))->html);
        }
    }

    public function testCommentAfterExtensionDoesNotReplayItsImage(): void
    {
        $calls = 0;
        $renderer = function (Node $node, RenderHost $host) use (&$calls): Content {
            $calls++;
            $description = new Paragraph([new Text('description ' . $calls)]);

            return $host->inlines([new Image(src: 'i' . $calls, alt: 'x', longDescription: [$description])]);
        };
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $extension = new InlineExtension([], 'shop.card', '1', fallback: [new Text('fallback')]);
        $paragraph = new Paragraph([$extension, new Comment(CommentForm::Line, 'comment')]);
        $tree = new Document([new BlockQuote([$paragraph])], extensions: [$declaration]);
        $options = new Options(extensions: [new ExtensionDefinition('shop.card', '1', renderer: $renderer)]);
        $expected = '<blockquote><p><img src="i1" alt="x"></p></blockquote>' . "\n<p>description 1</p>";
        self::assertSame($expected, Carve::render($tree, $options));
        self::assertSame(1, $calls);
    }

    public function testAnInnerBlockConsumesItsOwnDescriptions(): void
    {
        $description = new RawBlock('html', "<span>description</span>\n");
        $image = new Image(src: 'i', alt: 'x', longDescription: [$description]);
        $paragraph = new Paragraph([$image], role: ParagraphRole::Image);
        $renderer = fn (Node $node, RenderHost $host): Content => $host->blocks([$paragraph]);
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $extension = new InlineExtension([], 'shop.card', '1', fallback: [new Text('fallback')]);
        $tree = new Document([new BlockQuote([new Paragraph([$extension])])], extensions: [$declaration]);
        $options = new Options(rawHtml: true, extensions: [new ExtensionDefinition('shop.card', '1', renderer: $renderer)]);
        self::assertSame(1, substr_count(Carve::render($tree, $options), '<span>description</span>'));
        $html = Engine::renderWithDiagnostics(TypedSources::input($tree), $options)->html;
        self::assertSame(1, substr_count($html, '<span>description</span>'));
    }

    public function testNestedCommentAfterAMovedNoteDoesNotReplayAnExtension(): void
    {
        $calls = 0;
        $renderer = function (Node $node, RenderHost $host) use (&$calls): Content {
            return $host->inlines([new Text('call' . ++$calls)]);
        };
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $extension = new InlineExtension([], 'shop.card', '1', fallback: [new Text('fallback')]);
        $note = new InlineFootnote([new Text('note')]);
        $comment = new Comment(CommentForm::Line, 'comment');
        foreach ([[$comment], [$comment, new Text('tail')]] as $body) {
            $calls = 0;
            $link = new Link([new Text('foo'), $note, new Emphasis($body)], href: 'link');
            $tree = new Document([new Paragraph([$extension, $link])], extensions: [$declaration]);
            $options = new Options(extensions: [new ExtensionDefinition('shop.card', '1', renderer: $renderer)]);
            self::assertStringContainsString('call1', Carve::render($tree, $options));
            self::assertSame(1, $calls);
        }
    }

    public function testAHostBlockCannotLeaveDescriptionsForTheOuterParagraph(): void
    {
        $item = new ListItem([$this->describedParagraph()]);
        $list = Carve::parse('- item')->children[0];
        self::assertInstanceOf(ListNode::class, $list);
        $renderer = fn (Node $node, RenderHost $host): Content => $host->blocks([$list->withChildren([$item])]);
        $declaration = new DocumentExtensionsItem('shop.card', false, '1', []);
        $extension = new InlineExtension([], 'shop.card', '1', fallback: [new Text('fallback')]);
        $tree = new Document([new BlockQuote([new Paragraph([$extension])])], extensions: [$declaration]);
        $options = new Options(extensions: [new ExtensionDefinition('shop.card', '1', renderer: $renderer)]);
        self::assertStringNotContainsString('description', Carve::render($tree, $options));
        $html = Engine::renderWithDiagnostics(TypedSources::input($tree), $options)->html;
        self::assertStringNotContainsString('description', $html);
    }
}
