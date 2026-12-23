<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Enum\DirectiveKind;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Extension\Glossary;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\Slug;
use Normalizer;
use function is_string;

/**
 * `Glossary::bundle()`: each `::: glossary` description list becomes `carve.glossary` with ids on its terms, and each
 * `carve.term` use links to the first entry of its text.
 *
 * @internal
 */
final readonly class GlossaryTransform implements ScopedViewTransform, BuildsFallbacks
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    private ViewApparatus $apparatus;

    private ViewEdit $edit;

    public function __construct(CoreFallback $fallback = new CoreFallback())
    {
        $this->edit = new ViewEdit();
        $this->apparatus = new ViewApparatus($fallback);
    }

    public function withFallback(CoreFallback $fallback): self
    {
        return new self($fallback);
    }

    public function transform(Document $view): Document
    {
        return $this->transformIn($view, null, new ViewTypography());
    }

    public function transformIn(Document $view, ?IncludeScope $scope, ViewTypography $typography): Document
    {
        $plain = $typography->plain();
        $entries = $this->entries($view, $plain);
        // The walk of `ViewApparatus::walk()`, with the walk itself to rewrite a term before it is replaced.
        $view = ViewRewrite::document($view, function (Node $node, int $depth, ViewRewrite $walk) use ($entries, $plain): ?Node {
            if ($node instanceof DefinitionTerm) {
                // A term keeps its generated id when a use inside it links and so copies it.
                $linked = $walk->descend($node);

                return $linked instanceof DefinitionTerm ? $entries->renamed($node, $linked) : null;
            }
            if (!$node instanceof InlineExtension || $node->name !== Glossary::TERM) {
                return null;
            }
            $target = $entries->target($this->key($plain->of($this->edit->inlines($node->slots->items['text'] ?? []))));

            $props = $target === null ? null : new JsonValue((string)json_encode(['href' => '#' . $target], self::JSON));

            return $props === null ? null : $node->withProps($props);
        }, false, false);
        $claimed = false;
        $view = $this->apparatus->walk($view, function (Node $node) use ($entries, &$claimed): ?Node {
            if (!$this->isGlossary($node)) {
                return null;
            }
            $claimed = true;

            return $this->apparatus->claimDirective(Glossary::GLOSSARY, $node, [$this->body($node, $entries)]);
        });

        return $claimed ? $this->apparatus->declared($view, Glossary::GLOSSARY) : $view;
    }

    /**
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Node\Directive $node
     */
    private function isGlossary(Node $node): bool
    {
        return $node instanceof Directive && $node->kind === DirectiveKind::Glossary;
    }

    /**
     * A use reaches an entry by its exact text after whitespace collapse and NFC, as in 0.1.
     */
    private function key(string $text): string
    {
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);

        return trim((string)preg_replace('/\s+/u', ' ', is_string($normalized) ? $normalized : $text));
    }

    /**
     * The entries of every glossary in document order.
     */
    private function entries(Document $view, TypedPlainText $plain): GlossaryEntries
    {
        $entries = new GlossaryEntries($this->apparatus->ids($view));
        $this->apparatus->walk($view, function (Node $node) use ($entries, $plain): null {
            if (!$this->isGlossary($node)) {
                return null;
            }
            foreach ($node->children as $list) {
                foreach ($list instanceof DefinitionList ? $list->children : [] as $term) {
                    if ($term instanceof DefinitionTerm) {
                        $text = $plain->of($term->children);
                        $entries->add($term, Slug::of($text, HeadingIds::KeepCase), $this->key($text));
                    }
                }
            }

            return null;
        });

        return $entries;
    }

    /**
     * The directive whose lists carry the class `glossary` and whose terms carry their generated ids.
     */
    private function body(Directive $node, GlossaryEntries $entries): Directive
    {
        $children = [];
        foreach ($node->children as $list) {
            if (!$list instanceof DefinitionList) {
                $children[] = $list;

                continue;
            }
            $items = [];
            foreach ($list->children as $term) {
                $id = $term instanceof DefinitionTerm ? $entries->generatedId($term) : null;
                $items[] = $id === null ? $term : $term->withAttrs(
                    $term->attrs === null ? new Attributes($id) : $term->attrs->withId($id),
                );
            }
            $attrs = $list->attrs;
            $classes = ['glossary', ...$attrs->classes ?? []];
            $children[] = $list->withChildren($items)->withAttrs(new Attributes($attrs?->id, $classes, $attrs?->keyValues));
        }

        return $node->withChildren($children);
    }
}
