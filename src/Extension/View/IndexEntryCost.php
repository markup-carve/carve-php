<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Html\AttrValuePolicy;
use MarkupCarve\Carve\Html\Escape;
use function is_string;
use function strlen;

/**
 * What an index entry writes beside its text, which each index that shows it repeats (C2-X-052).
 *
 * @internal
 */
final class IndexEntryCost
{
    /**
     * The first link definition of each key.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition>
     */
    private array $definitions = [];

    public function define(LinkReferenceDefinition $definition): void
    {
        $this->definitions[$definition->key] ??= $definition;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $display
     */
    public function of(array $display): int
    {
        $bytes = 0;
        $pending = [];
        foreach ($display as $node) {
            if ($node instanceof Node) {
                $pending[] = [$node, false];
            }
        }
        while ($pending !== []) {
            [$node, $inLink] = array_pop($pending);
            $anchor = ($node instanceof Link || $node instanceof Autolink || $node instanceof Xref) && $node->href !== null;
            // C2-H-081: a link inside link text writes no element. An unresolved reference is written there too.
            if (!$inLink || !$anchor) {
                $bytes += $this->ofNode($node);
            }
            $below = $inLink || ($node instanceof Link && $node->href !== null);
            foreach ((new NodeWalker($node))->children($node) as $child) {
                $pending[] = [$child, $below];
            }
        }

        return $bytes;
    }

    private function ofNode(Node $node): int
    {
        if ($this->isUnresolved($node)) {
            return $this->literal($node);
        }
        $bytes = 0;
        $definition = $this->definition($node);
        $lists = [$node instanceof Attributed ? $node->attributes() : null, $definition?->attrs];
        $written = $this->fields($node, $definition);
        foreach ($written as $name => $value) {
            $bytes += strlen($name) + strlen(Escape::attr($value)) + 4;
        }
        // Counted with the text of the entry, or as derived text.
        if ($node instanceof Image && $node->alt !== null) {
            $written['alt'] = '';
        } elseif ($node instanceof Abbreviation) {
            $written['title'] = '';
        }
        $classes = [];
        foreach ($lists as $attrs) {
            array_push($classes, ...$attrs->classes ?? []);
            $bytes += $this->pairs($attrs->keyValues ?? [], $written);
        }
        foreach (array_unique($classes) as $class) {
            $bytes += strlen(Escape::attr($class)) + 1;
        }
        // A copy of the term drops its own id, never that of the definition.
        $id = $definition?->attrs?->id;
        $bytes += $id === null ? 0 : strlen(Escape::attr($id)) + 6;

        return $bytes;
    }

    /**
     * @param array<array{0: string, 1: string}> $pairs
     * @param array<string, string> $written The attributes that the element has already, by name (C2-H-010).
     */
    private function pairs(array $pairs, array &$written): int
    {
        $bytes = 0;
        $policy = new AttrValuePolicy();
        foreach ($pairs as [$key, $value]) {
            $name = strtolower($key);
            if ($policy->omitsName($name) || isset($written[$name])) {
                continue;
            }
            $written[$name] = $value;
            $bytes += strlen($key) + strlen(Escape::attr($policy->blanksValue($name, $value) ? '' : $value)) + 4;
        }

        return $bytes;
    }

    /**
     * The attributes that an element writes from the fields of its node, which replace an authored pair (C2-H-010).
     *
     * @return array<string, string>
     */
    private function fields(Node $node, ?LinkReferenceDefinition $definition): array
    {
        $fields = get_object_vars($node);
        // C2-I-029: the shorthand `{:xx}` is a field of the node.
        $lang = $fields['lang'] ?? ($this->namesLanguage($node) ? null : $definition?->lang);
        $dir = $fields['dir'] ?? null;
        $written = ['lang' => is_string($lang) ? $lang : null, 'dir' => $dir instanceof Dir ? $dir->value : null];
        if ($node instanceof Link || $node instanceof Autolink || $node instanceof Xref) {
            $written['href'] = $this->destination('href', $node->href);
        }
        if ($node instanceof Image) {
            $written['src'] = $this->destination('src', $node->src);
        }
        if (($node instanceof Link && $node->href !== null) || ($node instanceof Image && $node->src !== null)) {
            $written['title'] = $node->tooltip;
        }

        return array_filter($written, static fn (?string $value): bool => $value !== null);
    }

    /**
     * C2-H-082: a denied destination is written empty.
     */
    private function destination(string $name, ?string $value): ?string
    {
        return $value !== null && (new AttrValuePolicy())->blanksValue($name, $value) ? '' : $value;
    }

    /**
     * The definition of a resolved reference, whose attributes the element takes too (C2-I-085).
     */
    private function definition(Node $node): ?LinkReferenceDefinition
    {
        $resolved = ($node instanceof Link && $node->href !== null) || ($node instanceof Image && $node->src !== null);

        return $resolved && $node->key !== null ? $this->definitions[$node->key] ?? null : null;
    }

    /**
     * A reference with its own `lang` pair does not take the language of its definition.
     */
    private function namesLanguage(Node $node): bool
    {
        foreach (($node instanceof Attributed ? $node->attributes() : null)->keyValues ?? [] as [$key]) {
            if (strcasecmp($key, 'lang') === 0) {
                return true;
            }
        }

        return false;
    }

    private function isUnresolved(Node $node): bool
    {
        return (($node instanceof Link || $node instanceof Xref) && $node->href === null)
            || ($node instanceof Image && $node->src === null);
    }

    /**
     * C2-H-085, C2-H-086: an unresolved reference writes its attribute block as text, and its key unless it is collapsed.
     */
    private function literal(Node $node): int
    {
        $attrs = $node instanceof Attributed ? $node->attributes() : null;
        $lang = get_object_vars($node)['lang'] ?? null;
        $bytes = (is_string($lang) ? strlen($lang) : 0) + 4;
        foreach ($attrs->classes ?? [] as $class) {
            $bytes += strlen(Escape::text($class)) + 2;
        }
        foreach ($attrs->keyValues ?? [] as [$key, $value]) {
            $bytes += strlen($key) + strlen(Escape::text($value)) + 4;
        }
        $isFull = $node instanceof Xref || (($node instanceof Link || $node instanceof Image) && $node->refForm === RefForm::Full);

        return $bytes + ($isFull ? strlen(Escape::text($node->key ?? '')) : 0);
    }
}
