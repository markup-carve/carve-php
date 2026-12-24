<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Placement;
use MarkupCarve\Carve\Writer\ReadbackScope;
use function count;
use function is_array;
use function strlen;

/**
 * C2-N-091, C2-X-022: the content that a claimed inline extension was written with. Its copy in a fallback reads as the
 * text written there, while the fallback of an index marker is empty and that of a wiki link or a citation is its label.
 *
 * @internal
 */
final readonly class CopiedClaim
{
    /**
     * The extensions whose fallback is not the written content, which only the source record holds.
     *
     * @var array<string, true>
     */
    private const LABELED = ['carve.wiki' => true, 'carve.cite' => true];

    /**
     * The content that a node of the copy holds; `read()` gives that of one whose source record alone holds it.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function typed(InlineExtension $copy): array
    {
        if ($copy->name !== IndexTerms::MARKER) {
            return $copy->fallback ?? [];
        }

        return array_values(array_filter(
            $copy->slots->items['term'] ?? [],
            static fn (object $node): bool => $node instanceof InlineContent,
        ));
    }

    /**
     * The unresolved content of a node whose source record alone holds it, or null for any other node.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public function read(InlineExtension $node, ReadbackScope $scope): ?array
    {
        if ($node->source === null || !isset(self::LABELED[$node->name])) {
            return null;
        }
        $parse = new TypedParse(EngineOptions::from([], ['parse', 'resolve']));
        $text = $this->spelled($node->source->name, $node->source->body);
        $blocks = $parse->parse($text, false, scope: $scope, findings: false)->tree->children;
        $read = count($blocks) === 1 && $blocks[0] instanceof Paragraph ? $blocks[0]->children : [];

        return count($read) === 1 && $read[0] instanceof InlineExtension ? $read[0]->children : null;
    }

    /**
     * @param \MarkupCarve\Carve\Node $copy
     * @param \MarkupCarve\Carve\Writer\ReadbackScope $scope The definitions the source is read with.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function engine(Node $copy, ReadbackScope $scope): array
    {
        $name = PlainText::str($copy->f['name'] ?? '');
        if ($name === IndexTerms::MARKER) {
            $slots = $copy->f['slots'] ?? null;

            return is_array($slots) ? PlainText::nodes($slots['term'] ?? []) : [];
        }
        $source = $copy->f['source'] ?? null;
        if (is_array($source) && isset(self::LABELED[$name])) {
            $text = $this->spelled(PlainText::str($source['name'] ?? ''), PlainText::str($source['body'] ?? ''));
            $read = InlineRunner::parse($text, $this->lineSpans($text), $this->context($scope));
            if (count($read) === 1 && $read[0]->kind === NodeType::InlineExtension) {
                return $this->standingFor((new Placement())->standIn($copy), $read[0]->children ?? []);
            }
        }

        return $copy->fallbackNodes();
    }

    private function context(ReadbackScope $scope): InlineContext
    {
        $context = new InlineContext();
        $context->scope($scope->linkKeys, $scope->abbreviations);

        return $context;
    }

    /**
     * C2-N-092: a copy has no positions and no ids. A finding in it is located at the authored extension.
     *
     * @param \MarkupCarve\Carve\Node $authored
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function standingFor(Node $authored, array $nodes): array
    {
        foreach ($nodes as $node) {
            $node->start = $node->end = -1;
            $node->layout[Placement::STANDS_FOR] = $authored;
            $attrs = $node->attrs();
            if ($attrs !== null) {
                $attrs->id = $attrs->idRange = null;
                if ($attrs->isEmpty()) {
                    unset($node->f['attrs']);
                }
            }
            $this->standingFor($authored, Walk::allKids($node));
        }

        return $nodes;
    }

    /**
     * @return list<int>
     */
    private function lineSpans(string $text): array
    {
        $spans = [];
        $at = 0;
        foreach (explode("\n", $text) as $line) {
            array_push($spans, $at, $at + strlen($line));
            $at += strlen($line) + 1;
        }

        return $spans;
    }

    private function spelled(string $name, string $body): string
    {
        return ':' . $name . '[' . $body . ']';
    }
}
