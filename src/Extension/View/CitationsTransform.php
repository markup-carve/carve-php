<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use Closure;
use MarkupCarve\Carve\Ast\Enum\DirectiveKind;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\Apparatus;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeNumbers;
use function count;
use function is_array;
use function is_string;

/**
 * `Citations::bundle()` and the standard `carve.cite` (C2-X-058): each citation gets the resolved references of its
 * keys, numbered in order of first use (the body first, then the notes, as 0.1 numbered them), and each `references`
 * or `bibliography` directive becomes `carve.references` with the list of its entries; without one the list goes at
 * the end of the document.
 *
 * @internal
 */
final readonly class CitationsTransform implements ScopedViewTransform, BuildsFallbacks
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    private ViewApparatus $apparatus;

    /**
     * @param string $mode `numbered` or `author-date`.
     * @param array<mixed>|null $bibliography An external CSL-JSON pool (decoded); when given, each use gets an id and
     *   each listed entry back-links to its uses.
     * @param \MarkupCarve\Carve\Extension\View\CoreFallback $fallback
     */
    public function __construct(
        private string $mode,
        private ?array $bibliography,
        CoreFallback $fallback = new CoreFallback(),
    ) {
        $this->apparatus = new ViewApparatus($fallback);
    }

    public function withFallback(CoreFallback $fallback): self
    {
        return new self($this->mode, $this->bibliography, $fallback);
    }

    public function transform(Document $view): Document
    {
        return $this->transformIn($view, null, new ViewTypography());
    }

    public function transformIn(Document $view, ?IncludeScope $scope, ViewTypography $typography): Document
    {
        [$entries, $directives] = $this->collect($view, $typography->plain());
        $numbers = new CitationNumbers($this->apparatus->ids($view));
        foreach ($directives as $keys) {
            array_map($numbers->defined(...), $keys);
        }
        $refs = $this->refs($this->uses($view), $entries, $numbers);
        $lists = new CitationLists($this->mode, $entries, $numbers, $this->apparatus);
        $placed = 0;
        $use = 0;
        $view = $this->walk(
            $view,
            function (InlineExtension $node) use (&$use, $refs): ?InlineExtension {
                $at = $use++;

                return isset($refs[$at]) ? $node->withProps($this->withRefs($node, $refs[$at])) : null;
            },
            function (Directive $node) use (&$placed, $directives, $lists): BlockExtension {
                $keys = $directives[$placed++] ?? [];
                // carve#6759: the last directive also lists the pool entries the document cites, so items keep their numbers.
                if ($placed === count($directives)) {
                    $keys = [...$keys, ...$lists->numbers->pooled()];
                }

                return $this->apparatus->claimDirective(Citations::REFERENCES, $node, [$this->body($node, $lists->sourceList($keys))]);
            },
        );
        if ($placed === 0 && $numbers->order !== []) {
            // No directive places the list: it goes at the end of the document, as in 0.1.
            $list = $lists->citedList($numbers->order);
            $view = $view->withChildren([
                ...$view->children,
                new BlockExtension([], Citations::REFERENCES, [], '1', slots: new NodeSlots(['body' => [$list]])),
            ]);
        }

        return $placed === 0 && $numbers->order === [] ? $view : $this->apparatus->declared($view, Citations::REFERENCES);
    }

    /**
     * The walk of the uses and the directives: a citation in a note is met after the body's (`$inNote`), a directive
     * is not entered.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\InlineExtension, bool): (\MarkupCarve\Carve\Ast\Node|null) $cite
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Directive, bool): (\MarkupCarve\Carve\Ast\Node|false) $directive
     */
    private function walk(Document $view, Closure $cite, Closure $directive): Document
    {
        return ViewRewrite::document($view, $this->visitor($cite, $directive, $this->visitor($cite, $directive, null)), false, false);
    }

    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\InlineExtension, bool): (\MarkupCarve\Carve\Ast\Node|null) $cite
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Directive, bool): (\MarkupCarve\Carve\Ast\Node|false) $directive
     * @param \Closure|null $notes The visitor inside a note; null inside one.
     *
     * @return \Closure(\MarkupCarve\Carve\Ast\Node): (\MarkupCarve\Carve\Ast\Node|false|null)
     */
    private function visitor(Closure $cite, Closure $directive, ?Closure $notes): Closure
    {
        return function (Node $node) use ($cite, $directive, $notes): Node|false|null {
            if ($this->isReferences($node)) {
                return $directive($node, $notes === null);
            }
            if ($notes !== null && ($node instanceof Footnote || $node instanceof InlineFootnote)) {
                return ViewRewrite::below($node, $notes, false, false);
            }
            if ($node instanceof InlineExtension && $node->name === Citations::CITE) {
                return $cite($node, $notes === null) ?? false;
            }

            return null;
        };
    }

    /**
     * The citations in document order with their keys, and whether each is in a note.
     *
     * @return list<array{list<string>|null, bool, \MarkupCarve\Carve\Ast\Node\InlineExtension}>
     */
    private function uses(Document $view): array
    {
        $uses = [];
        $this->walk(
            $view,
            function (InlineExtension $node, bool $inNote) use (&$uses): null {
                $uses[] = [$this->keysOf($node), $inNote, $node];

                return null;
            },
            static fn (): false => false,
        );

        return $uses;
    }

    /**
     * The resolved references of each use, by its place in document order; numbering takes the body's uses first.
     * A citation with an undefined key keeps its text, as in 0.1: it is no use and takes no number.
     *
     * @param list<array{list<string>|null, bool, \MarkupCarve\Carve\Ast\Node\InlineExtension}> $uses
     * @param array<string, \MarkupCarve\Carve\Extension\View\CitationEntry> $entries
     * @param \MarkupCarve\Carve\Extension\View\CitationNumbers $numbers
     *
     * @return array<int, list<array<string, string>>>
     */
    private function refs(array $uses, array $entries, CitationNumbers $numbers): array
    {
        $body = [];
        $notes = [];
        foreach ($uses as $at => [, $inNote]) {
            if ($inNote) {
                $notes[] = $at;
            } else {
                $body[] = $at;
            }
        }
        $refs = [];
        foreach ([...$body, ...$notes] as $at) {
            [$keys, , $node] = $uses[$at];
            if ($keys === null || array_filter($keys, static fn (string $key): bool => !isset($entries[$key])) !== []) {
                continue;
            }
            $suppress = Apparatus::attributeOf($node->attrs, 'mode') === 'suppress-author';
            $refs[$at] = [];
            foreach ($keys as $key) {
                $refs[$at][] = $this->ref($key, $entries[$key], $numbers, $suppress);
            }
        }

        return $refs;
    }

    /**
     * @return array<string, string>
     */
    private function ref(string $key, CitationEntry $entry, CitationNumbers $numbers, bool $suppress): array
    {
        $numbers->cited($key);
        $ref = [
            'key' => $key,
            'href' => '#' . $numbers->refIds[$key],
            'label' => $entry->label($numbers->numbers[$key], $this->mode, $suppress),
        ];
        if ($this->bibliography !== null) {
            $ref['id'] = $numbers->useId($key);
        }

        return $ref;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param list<array<string, string>> $refs
     */
    private function withRefs(InlineExtension $node, array $refs): JsonValue
    {
        $props = $node->props === null ? null : DeepJson::decode($node->props->json, true);

        $cited = [...is_array($props) ? $props : [], 'refs' => $refs];

        return new JsonValue((string)(new TreeNumbers())->encode($cited, self::JSON, DeepJson::DEPTH));
    }

    /**
     * @return list<string>|null
     */
    private function keysOf(InlineExtension $node): ?array
    {
        $props = $node->props === null ? null : DeepJson::decode($node->props->json, true);
        $keys = is_array($props) && is_array($props['keys'] ?? null) ? $props['keys'] : null;

        return $keys === null ? null : array_values(array_filter($keys, 'is_string'));
    }

    /**
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Node\Directive $node
     */
    private function isReferences(Node $node): bool
    {
        return $node instanceof Directive && ($node->kind === DirectiveKind::References || $node->kind === DirectiveKind::Bibliography);
    }

    /**
     * The directive's blocks without the description lists the entries came from, then the list.
     */
    private function body(Directive $node, ListNode $list): Directive
    {
        $kept = array_filter($node->children, fn (object $child): bool => !$this->isEntryList($child));

        return $node->withChildren([...array_values($kept), $list]);
    }

    private function isEntryList(object $node): bool
    {
        if (!$node instanceof DefinitionList) {
            return false;
        }
        foreach ($node->children as $item) {
            if ($item instanceof DefinitionDescription) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-X-058: each term of a description list in a directive is a key, and its description the entry; then the
     * CSL-JSON pool for keys the document does not define. A duplicate key resolves to its last definition and has one
     * list item, as in the 0.1 catalog.
     *
     * @return array{array<string, \MarkupCarve\Carve\Extension\View\CitationEntry>, list<list<string>>}
     */
    private function collect(Document $view, TypedPlainText $plain): array
    {
        $entries = [];
        $directives = [];
        $this->apparatus->walk($view, function (Node $node) use (&$entries, &$directives, $plain): ?bool {
            if (!$this->isReferences($node)) {
                return null;
            }
            $keys = [];
            foreach ($node->children as $list) {
                if ($list instanceof DefinitionList) {
                    $this->listEntries($list, $plain, $entries, $keys);
                }
            }
            $directives[] = $keys;

            return false;
        });
        foreach ($this->bibliography ?? [] as $csl) {
            if (is_array($csl) && is_string($csl['id'] ?? null) && !isset($entries[$csl['id']])) {
                $entries[$csl['id']] = CitationEntry::fromCsl($csl);
            }
        }

        return [$entries, $this->lastDefinitions($directives)];
    }

    /**
     * Each directive's keys with every key kept only where it is defined last, once.
     *
     * @param list<list<string>> $directives
     *
     * @return list<list<string>>
     */
    private function lastDefinitions(array $directives): array
    {
        $last = [];
        foreach ($directives as $at => $keys) {
            foreach ($keys as $key) {
                $last[$key] = $at;
            }
        }
        foreach ($directives as $at => $keys) {
            $kept = [];
            foreach (array_reverse($keys) as $key) {
                if ($last[$key] === $at) {
                    $kept[$key] = true;
                }
            }
            $directives[$at] = array_reverse(array_map('strval', array_keys($kept)));
        }

        return $directives;
    }

    /**
     * The entries of one description list: each run of terms takes the description that follows it; the last entry
     * of a duplicate key wins, as in 0.1.
     *
     * @param \MarkupCarve\Carve\Ast\Node\DefinitionList $list
     * @param \MarkupCarve\Carve\Html\Typed\TypedPlainText $plain
     * @param array<string, \MarkupCarve\Carve\Extension\View\CitationEntry> $entries
     * @param list<string> $keys The keys in source order, duplicates included.
     */
    private function listEntries(DefinitionList $list, TypedPlainText $plain, array &$entries, array &$keys): void
    {
        $terms = [];
        $facts = [null, null];
        $open = false;
        foreach ($list->children as $item) {
            if ($item instanceof DefinitionTerm) {
                $terms = $open ? [] : $terms;
                $open = false;
                $terms[] = trim($plain->of($item->children));
                $facts = $this->authorYear($item);

                continue;
            }
            if (!$item instanceof DefinitionDescription) {
                continue;
            }
            $open = true;
            foreach ($terms as $key) {
                if ($key !== '') {
                    $entries[$key] = new CitationEntry($item->children, ...$facts);
                    $keys[] = $key;
                }
            }
        }
    }

    /**
     * The `author` and `year` attributes the author-date mode reads, on the term or on a span around the key:
     * `:: [doe]{author="Doe" year="2020"}`.
     *
     * @return array{string|null, string|null}
     */
    private function authorYear(DefinitionTerm $term): array
    {
        $span = null;
        foreach ($term->children as $child) {
            if ($child instanceof Span) {
                $span = $child;

                break;
            }
        }
        $of = static fn (string $key): ?string => Apparatus::attributeOf($term->attrs, $key) ?? Apparatus::attributeOf($span?->attrs, $key);

        return [$of('author'), $of('year')];
    }
}
