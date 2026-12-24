<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Placement;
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
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function typed(InlineExtension $copy): array
    {
        if ($copy->name === IndexTerms::MARKER) {
            return array_values(array_filter(
                $copy->slots->items['term'] ?? [],
                static fn (object $node): bool => $node instanceof InlineContent,
            ));
        }
        if ($copy->source !== null && isset(self::LABELED[$copy->name])) {
            $blocks = Carve::parse($this->spelled($copy->source->name, $copy->source->body), positions: false)->children;
            $read = count($blocks) === 1 && $blocks[0] instanceof Paragraph ? $blocks[0]->children : [];
            if (count($read) === 1 && $read[0] instanceof InlineExtension) {
                return (new ViewApparatus())->withoutIds($read[0]->children, InlineContent::class);
            }
        }

        return $copy->fallback ?? [];
    }

    /**
     * @param \MarkupCarve\Carve\Node $copy
     * @param \MarkupCarve\Carve\Node $doc The document whose definitions the source is read with.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function engine(Node $copy, Node $doc): array
    {
        $name = PlainText::str($copy->f['name'] ?? '');
        if ($name === IndexTerms::MARKER) {
            $slots = $copy->f['slots'] ?? null;

            return is_array($slots) ? PlainText::nodes($slots['term'] ?? []) : [];
        }
        $source = $copy->f['source'] ?? null;
        if (is_array($source) && isset(self::LABELED[$name])) {
            $text = $this->spelled(PlainText::str($source['name'] ?? ''), PlainText::str($source['body'] ?? ''));
            $read = InlineRunner::parse($text, $this->lineSpans($text), $this->context($doc));
            if (count($read) === 1 && $read[0]->kind === NodeType::InlineExtension) {
                return $this->standingFor((new Placement())->standIn($copy), $read[0]->children ?? []);
            }
        }

        return $copy->fallbackNodes();
    }

    private function context(Node $doc): InlineContext
    {
        $linkKeys = [];
        $abbreviations = [];
        foreach ($doc->children ?? [] as $node) {
            $key = PlainText::str($node->f['key'] ?? '');
            if ($node->kind === NodeType::LinkReferenceDefinition) {
                $linkKeys[$key] = true;
            } elseif ($node->kind === NodeType::AbbreviationDef) {
                $abbreviations[$key] ??= PlainText::str($node->f['expansion'] ?? '');
            }
        }
        $context = new InlineContext();
        $context->scope($linkKeys, $abbreviations);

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
