<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\SemanticKey;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * markup-carve/carve#8594: what a copied extension may not bring with it.
 */
final class SnippetCopyLimits8594Test extends TestCase
{
    /**
     * C2-X-031: only the extension nodes of the copies may pass the limit, not new ones a transform adds.
     */
    public function testANewExtensionGetsNoCopyDepth(): void
    {
        [$open, $close] = [str_repeat(':b[', 17), str_repeat(']', 17)];
        $source = '{$s0}: ' . $open . '{{ $s1 }}' . $close . "\n" . '{$s1}: ' . $open . 'API' . $close . "\n\n" . 'See {{ $s0 }}.';
        foreach ([32, 34] as $levels) {
            $append = new DocumentTransform('append', function (Document $view) use ($levels): Document {
                $node = new Text('New.');
                for ($i = 0; $i < $levels; $i++) {
                    $node = new InlineExtension([$node], 'c');
                }

                return $view->withChildren([...$view->children, new Paragraph([$node])]);
            });
            $result = Carve::renderWithDocumentTransforms($source, [$append]);
            self::assertSame($levels > 32, in_array('extension-transform-failed', $result->codes(), true));
            self::assertSame($levels <= 32, str_contains($result->html, 'New.'));
        }
    }

    /**
     * C2-H-075: the copy of a diff keeps the key that is semantic in this render as an attribute, and no other key changes.
     */
    public function testADiffReadsTheSemanticKeysOfTheRender(): void
    {
        $keys = new ExtensionDefinition('x.keys', '1', semanticKeys: [
            new SemanticKey('abbr'), new SemanticKey('time'), new SemanticKey('kbd'), new SemanticKey('mark'),
        ]);
        $options = Opts::of(['extensions' => ['carve.term', $keys]]);
        $source = '{$s}: :b[ABC]{mark=One dfn=Two}' . "\n\n" . 'See :term[{{ $s }}].';
        $html = Carve::renderDiff(Carve::parse($source, $options), Carve::parse($source . ' New', $options), $options);
        self::assertStringContainsString('<span class="ext-b" MARK="One" dfn="Two">ABC</span>', $html);
    }

    /**
     * C2-X-032: the inactive slot of a copied claim keeps its reference as it was read.
     */
    public function testASlotKeepsItsReferenceUnresolved(): void
    {
        $term = $this->term('{$s}: :term[[X][ref]]' . "\n\n" . 'See {{ $s }}.' . "\n\n[ref]: /url\n", ['carve.term']);
        self::assertSame('/url', $term['fallback'][0]['href']);
        self::assertSame('ref', $term['slots']['text'][0]['key']);
        self::assertArrayNotHasKey('href', $term['slots']['text'][0]);
    }

    /**
     * C2-N-094: a use past the budget leaves no copy in memory.
     */
    public function testRefusedUsesKeepNoCopies(): void
    {
        $source = '{$s}: :term[' . str_repeat('*x* ', 100) . "]\n\n";
        $kept = [];
        foreach ([100, 200] as $uses) {
            $tree = Carve::parse($source . str_repeat('{{ $s }} ', $uses), Opts::of(['extensions' => ['carve.term']]));
            $snippets = new TypedMarkdownSnippets($tree, new TypedMarkdownCopyRefs($tree, EngineOptions::from([])));
            $snippets->expand($tree);
            self::assertGreaterThan(50, $snippets->refused);
            $kept[] = count($snippets->standIns()->all()) - $snippets->refused;
        }
        self::assertSame($kept[0], $kept[1]);
    }

    /**
     * C2-N-091: a copied index marker is an extension beside the text of the fallback.
     */
    public function testACopiedIndexMarkerBesideText(): void
    {
        foreach (['Hi :index[ABC] world' => ['Hi ', ' world'], ':index[ABC]' => []] as $definition => $texts) {
            $term = $this->term('{$s}: ' . $definition . "\n\n" . 'See :term[{{ $s }}].', ['carve.indexTerm', 'carve.term']);
            self::assertSame($texts, array_column($term['fallback'], 'value'));
        }
    }

    /**
     * The extension after `See ` in the render view of `$source`.
     *
     * @param string $source
     * @param array<string> $extensions
     *
     * @return array<string, mixed>
     */
    private function term(string $source, array $extensions): array
    {
        $json = Carve::renderView($source, Opts::of(['extensions' => $extensions]))->json();

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR)['children'][1]['children'][1];
    }
}
