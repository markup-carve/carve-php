<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;

/**
 * Spans with their semantic layers, and abbreviations, which a span with an `abbr` layer writes as their term
 * (C2-H-075, C2-H-098, C2-H-099, C2-H-175).
 *
 * @internal
 */
final class TypedSpans
{
    /**
     * Open spans with an `abbr` layer.
     */
    private int $abbrSpan = 0;

    /**
     * C2-H-201: the derived-text bytes left; the document sets it from its source length.
     */
    public int $derivedRemaining = 0;

    /**
     * C2-H-201: the derived-text budget of the document.
     */
    private int $derivedBudget = 0;

    private bool $budgetReported = false;

    /**
     * Set while text is built that the render does not write (the degraded blocks a diff compares), which draws
     * nothing on the budget.
     */
    public bool $uncharged = false;

    /**
     * Every loss sends the render to the engine path (TypedHtmlRenderer::strict()).
     */
    public bool $strict = false;

    /**
     * The document's definitions are the only scope its abbreviations resolve in: no include was expanded into it.
     */
    public bool $oneScope = false;

    /**
     * @var array<string, string>|null The expansion of each top-level definition, first one per key.
     */
    private ?array $definitions = null;

    public function __construct(private Options $o, private AttrWriter $aw, private TypedInlineRenderer $inline)
    {
    }

    /**
     * C2-H-075, C2-H-099, C2-H-175: the semantic keys of a span become elements, nested from inside out.
     */
    public function span(Span $node): string
    {
        $attrs = $this->inline->attrsOf($node->attrs);
        $layers = [];
        $rest = $attrs;
        if ($attrs !== null) {
            $rest = clone $attrs;
            foreach ($this->o->semanticKeys as [$key, $target]) {
                $value = $rest->exact($key);
                if ($value !== null) {
                    $rest->removeExact($key);
                    $layers[] = [$key, $target, $value];
                }
            }
        }
        $citation = $this->quoteCitation($layers);
        $abbr = false;
        foreach ($layers as [$key]) {
            $abbr = $abbr || $key === 'abbr';
        }
        $this->abbrSpan += $abbr ? 1 : 0;
        $inner = $this->inline->inlines($node->children, true);
        $this->abbrSpan -= $abbr ? 1 : 0;
        if ($layers === []) {
            return '<span' . $this->aw->build([], null, $attrs, $node->lang, dir: $node->dir?->value) . '>' . $inner . '</span>';
        }
        $last = count($layers) - 1;
        foreach ($layers as $i => [$key, $target, $value]) {
            $structural = $this->semanticStructural($key, $target, $value, $citation, $i === $last, $rest);
            $attr = $i === $last
                ? $this->aw->build($structural, null, $rest, $node->lang, dir: $node->dir?->value)
                : AttrWriter::join($structural, $this->o->xhtml);
            $inner = '<' . $key . $attr . '>' . $inner . '</' . $key . '>';
        }

        return $inner;
    }

    /**
     * C2-H-175: a `q` layer takes the value of a `cite` layer as its citation.
     *
     * @param array<array{0: string, 1: string|null, 2: string}> $layers
     */
    private function quoteCitation(array &$layers): ?string
    {
        if ($layers === [] || $layers[count($layers) - 1][0] !== 'q') {
            return null;
        }
        foreach ($layers as $at => [$key, , $value]) {
            if ($key === 'cite' && $value !== '') {
                array_splice($layers, $at, 1);

                return $value;
            }
        }

        return null;
    }

    /**
     * @return array<array{0: string, 1: string}>
     */
    private function semanticStructural(string $key, ?string $target, string $value, ?string $citation, bool $outer, ?Attrs $rest): array
    {
        if ($key === 'q' && $citation !== null) {
            return [['cite', $this->aw->filterValue('cite', $citation)]];
        }
        if ($target === null || $value === '' || ($outer && $rest?->get($target) !== null)) {
            return [];
        }

        return [[$target, $this->aw->filterValue($target, $value)]];
    }

    /**
     * C2-H-098, C2-H-099: an abbreviation with its expansion as title; the expansion draws on the derived-text budget,
     * and past it the term is written alone (C2-H-201).
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function abbreviation(Abbreviation $node): string
    {
        $term = Escape::text($node->key);
        $resolution = $this->inline->resolution;
        $expansion = $resolution->expansion($node);
        if ($expansion === null && !$resolution->changed() && $this->oneScope) {
            // The parse's expansion budget is not the render's (C2-H-201): the engine resolves the use again.
            $expansion = $this->definedExpansion($node->key);
        }
        if ($expansion === null && $this->strict && !$resolution->changed()) {
            // The parse ran out of derived text before this one; the engine path resolves again and reports it.
            throw new UnsupportedNode();
        }
        if ($this->abbrSpan > 0 || $expansion === null) {
            return $term;
        }
        if (!$this->fits(strlen($expansion))) {
            return $term;
        }
        $attrs = $this->inline->attrsOf($node->attrs);

        $built = $this->aw->build([['title', $expansion]], null, $attrs, $node->lang, dir: $node->dir?->value);

        return '<abbr' . $built . '>' . $term . '</abbr>';
    }

    private function definedExpansion(string $key): ?string
    {
        if ($this->definitions === null) {
            $this->definitions = [];
            foreach ($this->inline->document->children ?? [] as $block) {
                if ($block instanceof AbbreviationDef) {
                    $this->definitions[$block->key] ??= $block->expansion;
                }
            }
        }

        return $this->definitions[$key] ?? null;
    }

    /**
     * C2-H-201: the derived-text budget of one render.
     */
    public function startBudget(int $budget): void
    {
        $this->definitions = null;
        $this->derivedBudget = $budget;
        $this->derivedRemaining = $budget;
        $this->budgetReported = false;
    }

    /**
     * C2-H-201: whether derived text fits the budget, which it then draws on; the first overrun is reported, and the
     * caller writes the text the derived text stands for. The engine charges every snippet copy before the render, so
     * in a document that defines a snippet an overrun is the engine path's. `$at` names the node the report is on
     * when it is not the one being written.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function fits(int $cost, ?Node $at = null): bool
    {
        if ($this->uncharged) {
            return true;
        }
        if ($cost <= $this->derivedRemaining) {
            $this->derivedRemaining -= $cost;

            return true;
        }
        if ($this->inline->snippetNodes && $this->inline->snippets?->defines() !== false) {
            throw new UnsupportedNode();
        }
        if (!$this->budgetReported) {
            $this->budgetReported = true;
            $this->inline->log->loss('derived-text-budget', 'warning', ['budget' => $this->derivedBudget], at: $at);
        }

        return false;
    }

    /**
     * C2-H-201: derived text draws on the budget; an overrun is the engine path's to report.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function spend(int $cost): void
    {
        if ($cost > $this->derivedRemaining) {
            throw new UnsupportedNode();
        }
        $this->derivedRemaining -= $cost;
    }
}
