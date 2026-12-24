<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DefaultAttributes;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\SemanticSpan;
use MarkupCarve\Carve\Extension\Transforms;
use MarkupCarve\Carve\Html\Typed\Diff\DiffNodeKeys;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The copy of a snippet has the form its definition has at the place of the use: as core content in a fallback (#7752,
 * markup-carve/carve#8594), and with its roundtrip carrier after a transform changed its attributes (#7753). The
 * expected output is that of carve-js.
 */
final class SnippetCopyFormTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function captions(): array
    {
        return [
            'ticket' => [':term[API]', '<span class="ext-term">API</span>'],
            'classes' => [':term[API]{.c}', '<span class="ext-term c">API</span>'],
            'language' => [':term[API]{lang=de}', '<span class="ext-term" lang="de">API</span>'],
            'semantic key' => [':term[API]{abbr=foo}', '<abbr title="foo" class="ext-term">API</abbr>'],
            'below a node' => ['*:term[API]*', '<strong><span class="ext-term">API</span></strong>'],
            'unclaimed extension' => [':b[API]', '<span class="ext-b">API</span>'],
        ];
    }

    #[DataProvider('captions')]
    public function testACopyInAClaimedCaptionIsTheSpanOfItsSource(string $definition, string $html): void
    {
        $extensions = ['carve.term', 'carve.fencedRender.mermaid'];
        $fence = "\n\n```mermaid\ngraph\n```\n^ Cap ";
        $source = '{$s}: ' . $definition . $fence . '{{ $s }}' . "\n";
        $caption = '<figcaption>Cap ' . $html . '</figcaption>';
        $read = Opts::of(['extensions' => $extensions]);
        $write = Opts::of(['extensions' => $extensions, 'renderers' => array_fill_keys($extensions, 'standard')]);

        self::assertStringContainsString($caption, Carve::render($definition . $fence . $definition . "\n", $read));
        foreach ([$read, $write] as $options) {
            self::assertStringContainsString($caption, Carve::render($source, $options));
            self::assertStringContainsString($caption, Carve::render(Carve::parse($source, $read), $options));
            self::assertStringContainsString(
                $caption,
                Engine::render(TypedSources::internal(Carve::parse($source, $read)), $options ?? []),
            );
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function changed(): array
    {
        $use = "\n\n" . 'See {{ $s }}, *API* and {{ $s }}.';
        $strong = static fn (int $n, string $class, string $text): string => '<strong class="' . $class
            . '" data-carve-snippet="' . $n . ':inline:$s">' . $text . '</strong>';
        $see = static fn (string $first, string $second): string => 'See ' . $first . ', <strong class="d">API</strong> and '
            . $second . '.';

        return [
            'ticket' => ['{$s}: *API*' . "\n\n" . 'See {{ $s }}.', 'See ' . $strong(1, 'd', 'API') . '.'],
            'beside an equal node' => ['{$s}: *API*' . $use, $see($strong(1, 'd', 'API'), $strong(2, 'd', 'API'))],
            'authored class' => ['{$s}: *API*{.x}' . $use, $see($strong(1, 'x d', 'API'), $strong(2, 'x d', 'API'))],
            'nested copies' => [
                '{$s}: *{{ $t }}*' . "\n" . '{$t}: *q*' . "\n\n" . 'See {{ $s }}.',
                'See ' . $strong(1, 'd', '<strong class="d" data-carve-snippet="2:inline:$t">q</strong>') . '.',
            ],
        ];
    }

    #[DataProvider('changed')]
    public function testACopyWithChangedAttributesKeepsItsCarrier(string $source, string $html): void
    {
        $defaults = Transforms::defaultAttributes(new DefaultAttributes(NodeType::Strong, new Attributes(classes: ['d'])));
        foreach ([$source, Carve::parse($source)] as $input) {
            $result = Carve::renderWithDocumentTransforms($input, $defaults->transforms(), new Options(roundtrip: true));
            self::assertStringEndsWith('<p>' . $html . '</p>', $result->html);
        }
    }

    /**
     * `SemanticSpan` takes the render to the engine path, which carries the same.
     */
    #[DataProvider('changed')]
    public function testTheEnginePathKeepsTheCarrierToo(string $source, string $html): void
    {
        $defaults = Transforms::defaultAttributes(new DefaultAttributes(NodeType::Strong, new Attributes(classes: ['d'])));
        $options = new Options(extensions: [SemanticSpan::bundle()], roundtrip: true);
        $result = Carve::renderWithDocumentTransforms($source, $defaults->transforms(), $options);
        self::assertStringEndsWith('<p>' . $html . '</p>', $result->html);
    }

    /**
     * An import would drop the class of the authored node and put the use in its place.
     */
    public function testANodeMovedToThePlaceOfACopyTakesNoCarrier(): void
    {
        $swap = new DocumentTransform('swap', static fn (Document $view): Document => (
            new ChildListRewriter(static function (array $nodes): array {
                $strong = array_keys(array_filter($nodes, static fn (Node $node): bool => $node instanceof Strong));
                if (count($strong) === 2) {
                    [$first, $second] = $strong;
                    self::assertInstanceOf(Strong::class, $nodes[$first]);
                    [$nodes[$first], $nodes[$second]] = [$nodes[$second], $nodes[$first]->withLang('de')];
                }

                return $nodes;
            })
        )->document($view));
        foreach ([[], [SemanticSpan::bundle()]] as $extensions) {
            $html = Carve::renderWithDocumentTransforms(
                '{$s}: *API*' . "\n\n" . 'See {{ $s }} and *API*{.manual}.',
                [$swap],
                new Options(extensions: $extensions, roundtrip: true),
            )->html;
            self::assertStringContainsString('<strong class="manual">API</strong>', $html);
        }
    }

    /**
     * A slot of an extension named like an attribute is content.
     */
    public function testTheSlotsOfAnExtensionAreContent(): void
    {
        $strong = static fn (string $text, ?string $lang): Strong => new Strong([
            new InlineExtension([], 'm.x', version: '1', fallback: [new Text('f')], slots: new NodeSlots(['lang' => [new Text($text)]])),
        ], lang: $lang);
        $keys = new DiffNodeKeys(true);
        self::assertTrue($keys->equal($strong('ABC', null), $strong('ABC', 'de')));
        self::assertFalse($keys->equal($strong('ABC', null), $strong('XYZ', 'de')));
    }

    /**
     * An import replaces the content of a carrier with the use, so other content under other attributes takes none.
     */
    public function testAReplacedCopyLosesItsCarrier(): void
    {
        $replace = new DocumentTransform('replace', static fn (Document $view): Document => (
            new ChildListRewriter(static fn (array $nodes): array => array_map(
                static fn (Node $node): Node => $node instanceof Strong
                    ? new Strong([new Text('other')], new Attributes(classes: ['d'])) : $node,
                $nodes,
            ))
        )->document($view));
        $html = Carve::renderWithDocumentTransforms(
            '{$s}: *API*' . "\n\n" . 'See {{ $s }}.',
            [$replace],
            new Options(roundtrip: true),
        )->html;
        self::assertStringEndsWith('<p>See <strong class="d">other</strong>.</p>', $html);
    }
}
