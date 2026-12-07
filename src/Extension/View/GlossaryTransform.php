<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Extension\Glossary;
use MarkupCarve\Carve\Extension\ViewTransform;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Resolve\Slug;
use Normalizer;

/**
 * `Glossary::bundle()`: each `::: glossary` description list becomes `carve.glossary` with ids on its terms, and each
 * `carve.term` use links to the first entry of its text.
 *
 * @internal
 */
final readonly class GlossaryTransform implements ViewTransform
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    private ViewApparatus $apparatus;

    private TypedPlainText $plain;

    private ViewEdit $edit;

    public function __construct()
    {
        $this->edit = new ViewEdit();
        $this->apparatus = new ViewApparatus();
        $this->plain = new TypedPlainText(false, null);
    }

    public function transform(Document $view): Document
    {
        $entries = $this->entries($view);
        $view = $this->apparatus->walk($view, function (Node $node) use ($entries): ?Node {
            if (!$node instanceof InlineExtension || $node->name !== Glossary::TERM) {
                return null;
            }
            $target = $entries->target($this->key($this->plain->of($this->edit->inlines($node->slots->items['text'] ?? []))));

            $props = $target === null ? null : new JsonValue((string)json_encode(['href' => '#' . $target], self::JSON));

            return $props === null ? null : $node->withProps($props);
        });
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
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Generated\Directive $node
     */
    private function isGlossary(Node $node): bool
    {
        return $node instanceof Directive && $node->kind === 'glossary';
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
    private function entries(Document $view): GlossaryEntries
    {
        $entries = new GlossaryEntries($this->apparatus->ids($view));
        $this->apparatus->walk($view, function (Node $node) use ($entries): null {
            if (!$this->isGlossary($node)) {
                return null;
            }
            foreach ($node->children as $list) {
                foreach ($list instanceof DefinitionList ? $list->children : [] as $term) {
                    if ($term instanceof DefinitionTerm) {
                        $text = $this->plain->of($term->children);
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
