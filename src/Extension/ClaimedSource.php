<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\ReadbackScope;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;

/**
 * C2-X-026: the canonical spelling of the blocks of a claim, in the scope of the document that holds them: its link
 * keys, and the abbreviations and the headings that the blocks refer to.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class ClaimedSource
{
    /**
     * The expansion of each abbreviation the document defines.
     *
     * @var array<string, string>|null
     */
    private ?array $abbreviations = null;

    /**
     * The headings of the document by their destinations.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Heading>
     */
    private array $headings = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Node $document
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope The definitions of the outer document where the writer
     *   reads back a part of it.
     */
    public function __construct(private readonly AstNode|Node $document, private readonly ?ReadbackScope $scope = null)
    {
    }

    /**
     * @param array<string, DecodedValue> $holder Decoded AST JSON whose `children` are the blocks.
     * @param array<string, true> $linkKeys
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @throws \MarkupCarve\Carve\Extension\UnwritableClaim
     */
    public function of(array $holder, array $linkKeys, ?Layout $layout): string
    {
        $blocks = is_array($holder['children'] ?? null) ? $holder['children'] : [];
        $options = ['linkKeys' => $linkKeys + ($this->scope->linkKeys ?? [])];
        $written = Writer::writeBlocksWithDiagnostics($blocks, $options, $layout);
        if (Writer::refusing($written->diagnostics) !== []) {
            $context = $this->context($blocks);
            if ($context === []) {
                throw new UnwritableClaim();
            }
            // The blocks alone also lose what only the definitions of the document give back.
            $inDocument = Writer::writeBlocksWithDiagnostics([...array_values($blocks), ...$context], $options, $layout);
            $this->assertKept(Writer::refusing($inDocument->diagnostics), count($blocks));
        }

        return $written->source;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     * @param int $blocks How many blocks belong to the claim.
     *
     * @throws \MarkupCarve\Carve\Extension\UnwritableClaim
     */
    private function assertKept(array $losses, int $blocks): void
    {
        foreach ($losses as $loss) {
            if (preg_match('~^/children/(\d+)~', $loss->path ?? '', $at) !== 1 || (int)$at[1] < $blocks) {
                throw new UnwritableClaim();
            }
        }
    }

    /**
     * The spelling of the blocks of an engine div.
     *
     * @param \MarkupCarve\Carve\Node $div
     * @param array<string, true> $linkKeys
     * @param \MarkupCarve\Carve\Extension\UnclaimedOpeners $openers
     */
    public function ofEngineDiv(Node $div, array $linkKeys, UnclaimedOpeners $openers): string
    {
        return $this->of((new TreeEncoder())->encode($div, null), $linkKeys, $openers->layout($div->children ?? []));
    }

    /**
     * The definitions of the abbreviations and the headings that the blocks refer to.
     *
     * @param array<DecodedValue> $blocks
     *
     * @return list<array<string, DecodedValue>>
     */
    private function context(array $blocks): array
    {
        $terms = $targets = [];
        $pending = [$blocks];
        while (($value = array_pop($pending)) !== null) {
            $type = $value['type'] ?? null;
            $type = $type instanceof NodeType ? $type->value : $type;
            $key = $value['key'] ?? null;
            $href = $value['href'] ?? null;
            if ($type === NodeType::Abbreviation->value && is_string($key)) {
                $terms[$key] = true;
            } elseif ($type === NodeType::Link->value && is_string($key) && is_string($href)) {
                $targets[$href] = true;
            }
            foreach ($value as $child) {
                if (is_array($child)) {
                    $pending[] = $child;
                }
            }
        }
        if ($terms === [] && $targets === []) {
            return [];
        }
        $this->abbreviations ??= $this->definitions() + ($this->scope->abbreviations ?? []);
        $context = [];
        foreach (array_intersect_key($this->abbreviations, $terms) as $key => $expansion) {
            $context[] = [
                'type' => NodeType::AbbreviationDef->value,
                'key' => (string)$key,
                'namespace' => 'abbr',
                'expansion' => $expansion,
            ];
        }
        foreach (array_intersect_key($this->headings, $targets) as $target => $heading) {
            // Alone in the source, the heading can take another generated id.
            $copy = new Heading($heading->children, $heading->level, attrs: new Attributes(substr((string)$target, 1)));
            $context[] = (new ReadonlyInput(positions: false))->subtree($copy);
        }

        return $context;
    }

    /**
     * The abbreviations of the document; its headings are noted in the same walk.
     *
     * @return array<string, string>
     */
    private function definitions(): array
    {
        $found = [];
        if ($this->document instanceof AstNode) {
            foreach ((new NodeWalker($this->document))->walk() as $node) {
                if ($node instanceof AbbreviationDef) {
                    $found[$node->key] ??= $node->expansion;
                } elseif ($node instanceof Heading) {
                    $this->headings['#' . ($node->attrs->id ?? $node->generatedId)] = $node;
                }
            }

            return $found;
        }
        // The engine pass claims before the resolve, so no link of it has a heading as its destination yet.
        $pending = [$this->document];
        while (($node = array_pop($pending)) !== null) {
            $key = $node->f['key'] ?? null;
            $expansion = $node->f['expansion'] ?? null;
            if ($node->kind === NodeType::AbbreviationDef && is_string($key) && is_string($expansion)) {
                $found[$key] ??= $expansion;
            }
            array_push($pending, ...array_reverse($node->children ?? []));
        }

        return $found;
    }
}
