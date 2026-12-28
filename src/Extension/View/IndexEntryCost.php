<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Html\AttributeText;
use MarkupCarve\Carve\Html\AttrValuePolicy;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedViewScope;
use MarkupCarve\Carve\Html\UrlPolicy;
use function is_string;
use function strlen;

/**
 * What an index entry writes beside its text, which each index that shows it repeats.
 *
 * @internal
 */
final class IndexEntryCost
{
    /**
     * @param \MarkupCarve\Carve\Html\Typed\TypedViewScope $file The definitions of the file that the index stands in.
     * @param \MarkupCarve\Carve\Extension\View\IndexHeadings $headings The headings of the whole view.
     * @param \MarkupCarve\Carve\EngineOptions $options The options of the render that writes the index.
     */
    public function __construct(
        private readonly TypedViewScope $file,
        private readonly IndexHeadings $headings,
        private readonly EngineOptions $options,
    ) {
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
            $target = $this->target($node);
            $anchor = !$node instanceof Image && $target?->url !== null && $target->certain;
            // C2-H-081: a link inside link text writes no element. An unresolved reference is written there too.
            if (!$inLink || !$anchor) {
                $written = $this->ofNode($node, $target);
                $bytes += ($target->certain ?? true ? $written : max($written, $this->literal($node))) + $this->silent($node);
            }
            // A note stands outside the link that its mark is in.
            $below = !$node instanceof InlineFootnote && ($inLink || ($node instanceof Link && $anchor));
            foreach ((new NodeWalker($node))->children($node) as $child) {
                $pending[] = [$child, $below];
            }
        }

        return $bytes;
    }

    /**
     * What a link, an image or a cross-reference resolves to in the file of the index.
     */
    private function target(Node $node): ?IndexTarget
    {
        if ($node instanceof Autolink || $node instanceof Xref) {
            return new IndexTarget($node->href);
        }
        if (!$node instanceof Link && !$node instanceof Image) {
            return null;
        }
        $url = $node instanceof Link ? $node->href : $node->src;
        if ($node->key === null) {
            return new IndexTarget($url, $node->tooltip);
        }
        $definition = $this->file->link($node->key);
        if ($definition !== null) {
            return new IndexTarget($definition->href, $definition->tooltip, $definition);
        }

        // C2-H-083, C2-I-081, C2-I-083: a heading comes last, and never for a shortcut reference or an image.
        $fallsBack = $node instanceof Link && $node->refForm !== RefForm::Shortcut;

        return ($fallsBack ? $this->headings->target($node->key) : null) ?? new IndexTarget(null);
    }

    /**
     * The bytes of what a node writes that gives no plain text.
     */
    private function silent(Node $node): int
    {
        return match (true) {
            $node instanceof RawInline => $this->raw($node),
            $node instanceof InlineFootnote => strlen(Escape::text((new TypedPlainText(false, null))->of($node->children))),
            $node instanceof Symbol => strlen($this->options->symbols[$node->name] ?? $node->name),
            default => 0,
        };
    }

    private function raw(RawInline $node): int
    {
        // C2-H-165: a profile without raw content writes the content of every format as text.
        $asText = !Profile::admitsInlineType($this->options->profile->value, NodeType::RawInline->value);
        if (!$asText && $node->format !== 'html') {
            return 0;
        }

        return strlen($this->options->rawHtml && !$asText ? $node->value : Escape::text($node->value));
    }

    private function ofNode(Node $node, ?IndexTarget $target): int
    {
        $undefined = $node instanceof FootnoteRef && $this->file->footnote($node->key) === null;
        if ($undefined || ($target !== null && $target->url === null)) {
            return $this->literal($node);
        }
        $definition = $target?->definition;
        $bytes = $this->carriers($node, $definition);
        $lists = [$node instanceof Attributed ? $node->attributes() : null, $definition?->attrs];
        $written = $this->fields($node, $target);
        foreach ($written as $name => $value) {
            $bytes += $this->pair($name, $value);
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
            $bytes += $this->pair($key, $policy->blanksValue($name, $value, $this->options) ? '' : $value);
        }

        return $bytes;
    }

    /**
     * The attributes that an element writes from the fields of its node, which replace an authored pair (C2-H-010).
     *
     * @return array<string, string>
     */
    private function fields(Node $node, ?IndexTarget $target): array
    {
        $fields = get_object_vars($node);
        // C2-I-029: the shorthand `{:xx}` is a field of the node.
        $lang = $fields['lang'] ?? ($this->namesLanguage($node) ? null : $target?->definition?->lang);
        $dir = $fields['dir'] ?? null;
        $written = ['lang' => is_string($lang) ? $lang : null, 'dir' => $dir instanceof Dir ? $dir->value : null];
        if ($target?->url !== null) {
            // C2-H-082: a denied destination is written empty.
            $written[$node instanceof Image ? 'src' : 'href'] = UrlPolicy::passes($target->url, $this->options) ? $target->url : '';
            $written['title'] = $target->tooltip;
        }

        return array_filter($written, static fn (?string $value): bool => $value !== null);
    }

    /**
     * What `roundtrip` adds to a reference (C2-H-139, C2-H-224).
     */
    private function carriers(Node $node, ?LinkReferenceDefinition $definition): int
    {
        if (!$this->options->roundtrip) {
            return 0;
        }
        if ($node instanceof FootnoteRef) {
            return $this->pair('data-carve-footnote-label', $node->key);
        }
        if ((!$node instanceof Link && !$node instanceof Image) || $node->key === null) {
            return 0;
        }
        $merged = $definition === null ? '' : $this->block($definition->attrs, $definition->lang);

        $form = match ($node->refForm) {
            RefForm::Collapsed => strlen(' data-carve-ref-collapsed'),
            RefForm::Shortcut => strlen(' data-carve-ref-shortcut'),
            default => 0,
        };

        return $this->pair('data-carve-ref', $node->key) + $form + ($merged === '' ? 0 : $this->pair('data-carve-ref-attrs', $merged));
    }

    /**
     * Attributes and a language as one attribute block (C2-H-139).
     */
    private function block(?Attributes $attributes, ?string $lang): string
    {
        $attrs = new Attrs();
        $attrs->id = $attributes?->id;
        $attrs->classes = $attributes->classes ?? [];
        $attrs->pairs = $attributes->keyValues ?? [];

        return AttributeText::of($attrs, $lang);
    }

    private function pair(string $name, string $value): int
    {
        return strlen($name) + strlen(Escape::attr($value)) + 4;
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

    /**
     * C2-H-085, C2-H-086: an unresolved reference writes its attribute block as text, and its key unless it is collapsed.
     */
    private function literal(Node $node): int
    {
        $attrs = $node instanceof Attributed ? $node->attributes() : null;
        $lang = get_object_vars($node)['lang'] ?? null;
        $bytes = strlen(Escape::text($this->block($attrs, is_string($lang) ? $lang : null))) + 4;
        $isFull = $node instanceof Xref || $node instanceof FootnoteRef
            || (($node instanceof Link || $node instanceof Image) && $node->refForm === RefForm::Full);

        return $bytes + ($isFull ? strlen(Escape::text($node->key ?? '')) : 0);
    }
}
