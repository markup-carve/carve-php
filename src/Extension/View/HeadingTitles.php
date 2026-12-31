<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use Closure;
use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Enum\XrefDisplay;
use MarkupCarve\Carve\Ast\Enum\XrefNamespace;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use SplObjectStorage;
use function count;

/**
 * The heading texts one navigation transform reads before it edits the headings, and the references it freezes so
 * that the render, which resolves them again from the edited text, still finds the same targets.
 *
 * @internal
 */
final class HeadingTitles
{
    /**
     * @var string
     */
    private const HEADING_REFERENCE = 'heading-reference';

    /**
     * What stands before the heading's id in the data of a cross-reference that copied its title.
     *
     * @var string
     */
    public const COPY = 'heading-xref:';

    /**
     * The display text of each heading id, read before the transform edits the headings.
     *
     * @var array<string, list<\MarkupCarve\Carve\Ast\InlineContent>>
     */
    private array $texts = [];

    /**
     * The heading each text was read from.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Heading>
     */
    private array $sources = [];

    /**
     * The first copy of a title per cache key; later uses get copies of it.
     *
     * @var array<string, list<\MarkupCarve\Carve\Ast\InlineContent>>
     */
    private array $made = [];

    private ViewEdit $edit;

    public function __construct(
        private readonly string $owner,
        private readonly ?IncludeScope $scope = null,
        private readonly ViewTypography $typography = new ViewTypography(),
        private readonly CoreFallback $fallback = new CoreFallback(),
    ) {
        $this->edit = new ViewEdit();
    }

    /**
     * Reads the heading texts of the view, the first heading of each id winning.
     */
    public function read(Document $view): void
    {
        ViewRewrite::visit($view, function (Node $node): void {
            if (!$node instanceof Heading) {
                return;
            }
            $id = $this->edit->headingId($node);
            if ($id !== null && !isset($this->texts[$id])) {
                $this->texts[$id] = $this->derivedInlines($node->children);
                $this->sources[$id] = $node;
            }
        }, false);
    }

    public function has(string $id): bool
    {
        return isset($this->texts[$id]);
    }

    /**
     * The title of a heading, taken from the heading texts when they were read from this heading.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function titleOf(Heading $heading, string $id): array
    {
        if (($this->sources[$id] ?? null) === $heading) {
            return $this->texts[$id];
        }

        return $this->derivedInlines($heading->children);
    }

    /**
     * The display text a transform derives from a heading: a copy of its inlines without inserted chrome, notes and
     * ids.
     *
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function derivedInlines(array $children): array
    {
        $kept = array_values(array_filter($children, fn (object $n): bool => !$n instanceof Node || !$this->edit->isChrome($n)));
        $copy = ViewRewrite::inlines($this->edit->copies($kept), function (Node $node): ?array {
            if ($this->edit->isChrome($node) || $node instanceof FootnoteRef || $node instanceof InlineFootnote) {
                return [];
            }
            if (!$node instanceof Attributed) {
                return null;
            }
            $attrs = $node->attributes();
            if ($attrs === null || $attrs->id === null) {
                return null;
            }

            return [$node->withAttrs($this->edit->attributes(null, $attrs->classes ?? [], $attrs->keyValues ?? []))];
        });
        $last = count($copy) - 1;
        if ($copy !== [] && $copy[0] instanceof Text) {
            $copy[0] = $copy[0]->withValue(ltrim($copy[0]->value));
        }
        if ($last >= 0 && $copy[$last] instanceof Text) {
            $copy[$last] = $copy[$last]->withValue(rtrim($copy[$last]->value));
        }

        return array_values(array_filter($copy, static fn (object $n): bool => !$n instanceof Text || $n->value !== ''));
    }

    /**
     * The render resolves a reference against the heading text again, so a transform that edits that text first turns
     * each reference a heading resolved into a direct link to the same id.
     */
    public function freezeReferences(Document $view): Document
    {
        $frozen = new SplObjectStorage();
        foreach ($this->headingReferences($view) as $link) {
            if ($link->key !== null) {
                $frozen[$link] = true;
            }
        }
        if ($frozen->count() === 0) {
            return $view;
        }

        return ViewRewrite::document($view, function (Node $node) use ($frozen): ?array {
            if (!$node instanceof Link || !$frozen->offsetExists($node) || $node->key === null) {
                return null;
            }
            $form = match ($node->refForm) {
                RefForm::Collapsed => 'c', RefForm::Shortcut => 's', default => 'f',
            };
            $link = new Link(
                $node->children,
                $node->href,
                $node->tooltip,
                $node->targetKind,
                attrs: $node->attrs,
                data: $node->data,
                pos: $node->pos,
                segments: $node->segments,
                metadata: $node->metadata,
                dir: $node->dir,
                lang: $node->lang,
            );

            return [$this->edit->withDataString($link, $this->owner, self::HEADING_REFERENCE . ':' . $form . $node->key)];
        }, true);
    }

    /**
     * The links that are references a heading resolved (C2-H-083), before or after `freezeReferences()`.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node\Link>
     */
    public function headingReferences(Document $view): array
    {
        $definitions = [];
        $included = [];
        $inIncludes = new SplObjectStorage();
        $links = [];
        ViewRewrite::visit($view, function (Node $node) use (&$definitions, &$included, $inIncludes, &$links): void {
            if ($node instanceof IncludeNode) {
                foreach ($node->children ?? [] as $child) {
                    if ($child instanceof LinkReferenceDefinition) {
                        $inIncludes[$child] = true;
                        $included[$node->file ?? ''][$child->key] = true;
                    }
                }
            } elseif ($node instanceof LinkReferenceDefinition && !$inIncludes->offsetExists($node)) {
                $definitions[$node->key] = true;
            }
            if ($node instanceof Link && $this->isHeadingUse($node)) {
                $links[] = $node;
            }
        }, true);

        $decided = fn (Link $link): bool => $link->key === null || !$this->isDefined($link, $link->key, $definitions, $included);

        return array_values(array_filter($links, $decided));
    }

    /**
     * Whether a link definition decides the reference: one of its own file, else of a file further out (C2-N-054).
     *
     * @param \MarkupCarve\Carve\Ast\Node\Link $link
     * @param string $key
     * @param array<string, true> $definitions The keys of the document.
     * @param array<string, array<string, true>> $included The keys of each included file.
     *
     * @return bool
     */
    private function isDefined(Link $link, string $key, array $definitions, array $included): bool
    {
        foreach ($this->scope?->chain($link) ?? [] as $file) {
            if (isset($included[$file][$key])) {
                return true;
            }
        }

        return isset($definitions[$key]);
    }

    private function isHeadingUse(Link $link): bool
    {
        return $link->href !== null && str_starts_with($link->href, '#') && ($link->key !== null || $this->hasFrozenReference($link));
    }

    private function hasFrozenReference(Link $link): bool
    {
        foreach ($this->edit->dataStrings($link) as $value) {
            if (str_starts_with($value, self::HEADING_REFERENCE . ':')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A cross-reference writes the text of its heading (C2-I-096), which the render reads from the edited heading;
     * each one to a heading read here becomes a direct link with the text from before the edit. `$numbered` may
     * replace a cross-reference first, given its key.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param (\Closure(\MarkupCarve\Carve\Ast\Node\Xref, string): (\MarkupCarve\Carve\Ast\Node\Link|null))|null $numbered
     *
     * @return \MarkupCarve\Carve\Ast\Node\Document
     */
    public function freezeCrossReferences(Document $view, ?Closure $numbered = null): Document
    {
        $frozen = ViewRewrite::document($view, function (Node $node) use ($numbered): ?array {
            if (!$node instanceof Xref || !$this->isTitleXref($node)) {
                return null;
            }
            $replaced = $numbered === null ? null : $numbered($node, $node->key);
            if ($replaced !== null) {
                return [$replaced];
            }
            if (!isset($this->texts[$node->key])) {
                return null;
            }

            return [$this->crossReferenceLink($node, $this->title('t:' . $node->key, $this->texts[$node->key]))];
        }, true, false);

        // A title copied into a fallback brings its extension nodes along. Only a declared extension has a fallback.
        return $frozen === $view || ($view->extensions ?? []) === [] ? $frozen : $this->fallback->document($frozen);
    }

    /**
     * A copy of a heading title per use: the first use of a cache key gets the copy, each later one a copy of that.
     *
     * @param string $cacheKey
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $title
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function title(string $cacheKey, array $title): array
    {
        if (!isset($this->made[$cacheKey])) {
            return $this->made[$cacheKey] = $this->copiedTitle($title);
        }

        return $this->edit->copies($this->made[$cacheKey]);
    }

    /**
     * carve#6540: a copy of a heading title, in which a cross-reference stays a link to its target with the target's
     * plain title. It copies no title again, so the copies stay linear in the input and a title that cites itself ends.
     *
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $title
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function copiedTitle(array $title): array
    {
        $plain = $this->typography->plain();

        return ViewRewrite::inlines($this->edit->copies($title), function (Node $node) use ($plain): ?array {
            if (!$node instanceof Xref || !$this->isTitleXref($node) || !isset($this->texts[$node->key])) {
                return null;
            }

            return [$this->crossReferenceLink($node, [$this->edit->text($plain->of($this->texts[$node->key]))])];
        }, false);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Xref $xref
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @return \MarkupCarve\Carve\Ast\Node\Link
     */
    public function crossReferenceLink(Xref $xref, array $children): Link
    {
        $link = new Link($children, '#' . $xref->key, attrs: $xref->attrs, data: $xref->data);

        return $this->edit->withDataString($link, $this->owner, self::COPY . $xref->key);
    }

    /**
     * A heading cross-reference that writes the title of its target (no other display mode).
     */
    public function isTitleXref(Xref $node): bool
    {
        return $node->namespace === XrefNamespace::Heading && ($node->display === null || $node->display === XrefDisplay::Title);
    }
}
