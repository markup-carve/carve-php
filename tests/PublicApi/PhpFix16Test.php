<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class PhpFix16Test extends TestCase
{
    public function testRenderResultToArrayKeepsCurrentFieldsAndDiagnosticRecords(): void
    {
        $this->assertSame([
            'html' => '<p>Hello</p>',
            'diagnostics' => [],
            'suppressedDiagnostics' => 0,
        ], Carve::renderWithDiagnostics('Hello')->jsonSerialize());

        $result = new RenderResult('x', [new Diagnostic(new RecordCode('sample'), Severity::Warning, Channel::Parse, 'sample message')], 2);
        $this->assertSame([
            'html' => 'x',
            'diagnostics' => [['code' => 'sample', 'severity' => 'warning', 'channel' => 'parse', 'message' => 'sample message']],
            'suppressedDiagnostics' => 2,
        ], $result->jsonSerialize());
    }

    public function testC2X034RegisteredInlineRendererHandlesSourceAndDecodedTree(): void
    {
        $extension = self::inlineExtension();
        $source = "Watch :embed[abc].\n";
        $expected = '<p>Watch <b>handled</b>.</p>';

        $this->assertSame($expected, Carve::render($source, ...Opts::render(['extensions' => [$extension]])));
        $tree = Carve::parse($source, Opts::of(['extensions' => [$extension]]));
        $decoded = Carve::decodeTree(Carve::encodeTree($tree), ...Opts::tree(['extensions' => [$extension]]));
        $this->assertSame($expected, Carve::render(Opts::doc($decoded), ...Opts::render(['extensions' => [$extension]])));
        $this->assertSame('<p>Watch abc.</p>', Carve::render(Opts::doc($decoded)));
        $this->assertSame(
            [],
            Carve::renderWithDiagnostics(Opts::doc($decoded), ...Opts::render(['extensions' => [$extension]]))->diagnostics,
        );
    }

    public function testC2A058EmptyOptionalExtensionFieldsAreOmittedForRoundTrip(): void
    {
        $extension = self::inlineExtension();
        $source = "Watch :embed[abc].\n";
        $json = Carve::encodeTree(Carve::parse($source, Opts::of(['extensions' => [$extension]])));
        $tree = json_decode($json, true);

        $this->assertIsArray($tree);
        $node = $tree['children'][0]['children'][1];
        $this->assertArrayNotHasKey('props', $node);
        $this->assertArrayNotHasKey('slots', $node);
        $this->assertSame($json, Carve::encodeTree(Carve::decodeTree($json, ...Opts::tree(['extensions' => [$extension]]))));
    }

    public function testC2H016DecodedPositionsSupplySourceLines(): void
    {
        $source = "a\n\nb\n";
        $json = Carve::encodeTree(Carve::parse($source));
        $want = "<p data-source-line=\"1\">a</p>\n<p data-source-line=\"3\">b</p>";

        $this->assertSame($want, Carve::render(Carve::decodeTree($json), ...Opts::render(['sourceLines' => true])));
        $this->assertSame($want, Carve::render(Opts::doc(json_decode($json, true)), ...Opts::render(['sourceLines' => true])));
        $this->assertSame('<p>a</p>', Carve::render(Opts::doc([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'a']]],
            ],
        ]), ...Opts::render(['sourceLines' => true])));
        $paragraph = Node::at('paragraph', 3, 4);
        $paragraph->children = [Node::text('b', 3, 4)];
        $this->assertSame('<p>b</p>', HtmlRenderer::render(new Node('document', [$paragraph]), Options::from(['sourceLines' => true])));
    }

    public function testC2N085IncludedParseFindingKeepsItsFileAndRange(): void
    {
        $child = "{#a}\nx\n\n{#a}\ny\n";
        $resolver = static fn (array $request): array => ['text' => $child, 'id' => 'part.crv'];
        $findings = Carve::lint("{{ part.crv }}\n", Opts::of(['includes' => ['resolver' => $resolver, 'file' => 'main.crv']]));

        $this->assertCount(1, $findings);
        $this->assertSame('duplicate-id', $findings[0]->code->value);
        $this->assertSame('part.crv', $findings[0]->file);
        $this->assertSame('/children/0/children/1', $findings[0]->path);
        $this->assertSame(9, $findings[0]->range?->startOffset);
        $this->assertSame(11, $findings[0]->range?->endOffset);
    }

    private static function inlineExtension(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'media.embed',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'embed'),
            transform: static function (Claim $claim): InlineExtension {
                $core = $claim->typedNode();

                return new InlineExtension(
                    children: [],
                    name: 'media.embed',
                    version: '1',
                    fallback: $core instanceof InlineExtension ? $core->children : [],
                );
            },
            renderer: static fn (InlineExtension $node, RenderHost $host): OutputNode => new Element('b', [], [new Text('handled')]),
        );
    }
}
