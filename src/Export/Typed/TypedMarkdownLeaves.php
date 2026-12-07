<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Export\Exporter;
use MarkupCarve\Carve\Export\Markdown;
use MarkupCarve\Carve\Html\InlineRenderer;
use MarkupCarve\Carve\Html\Social;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedXrefs;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Options;

/**
 * The readonly inlines whose Markdown does not depend on the inline list around them: destinations, references,
 * notes and derived text.
 *
 * @internal
 */
final class TypedMarkdownLeaves
{
    /**
     * The GFM slug of each heading by the id the document gave it.
     *
     * @var array<string, string>
     */
    public array $slugs = [];

    /**
     * The first link definition of each key among the blocks of the document, or of the expanded include being written.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition>
     */
    public array $linkDefs = [];

    /**
     * The first abbreviation definition of each key among the blocks of the document, then of each expanded include
     * being written over those around it.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\AbbreviationDef>
     */
    public array $abbreviationDefs = [];

    /**
     * Above 0 inside an expanded include, whose references the resolve matched in the included file.
     */
    public int $includeDepth = 0;

    /**
     * The keys of resolved link and image references, whose definitions write no line.
     *
     * @var array<string, true>
     */
    public array $referenced = [];

    /**
     * The keys of the footnote definitions.
     *
     * @var array<string, true>
     */
    public array $footnotes = [];

    private ?TypedXrefs $xrefs = null;

    /**
     * The document the cross-reference targets are read from where it is not the exported one: the expanded document
     * without its snippet definitions.
     */
    public ?TypedMarkdownTargets $targets = null;

    private ?TypedPlainText $glyphs = null;

    /**
     * Whether `social` gives any URL source, so an export without it skips the lookup.
     */
    private bool $social;

    /**
     * Whether the profile admits `link`, so a mention or a tag may link.
     */
    public bool $links = true;

    public function __construct(private Options $o, private TypedMarkdownRun $run, private Document $document)
    {
        $this->social = $o->resolveMention !== null || $o->resolveTag !== null || $o->mentionUrl !== null || $o->tagUrl !== null;
    }

    /**
     * Exporter::smartText(): the source while smart typography is off, else the glyph of the quotes.
     */
    public function smartText(SmartPunctuation $node): string
    {
        if (!$this->o->smartTypography) {
            return $node->source;
        }
        $quotes = $this->o->textQuotes();
        if ($quotes === null) {
            return $node->glyph;
        }
        $this->glyphs ??= new TypedPlainText(false, $quotes);

        return $this->glyphs->of([$node]);
    }

    /**
     * Exporter::socialUrl(): the URL `social` gives for a mention or a tag, or null.
     */
    public function socialUrl(bool $mention, string $name): ?string
    {
        return $this->social && $this->links ? Social::url($this->o, $mention, $name) : null;
    }

    /**
     * Exporter::allowedDestination(): the destination of a link or an image, empty where the URL policy denies its scheme.
     */
    public function allowed(string $url, Node $node): string
    {
        if (UrlPolicy::passes($url, $this->o)) {
            return $url;
        }
        $message = $node instanceof Image ? 'Blanked a denied image source' : 'Blanked a denied destination scheme';
        $this->run->losses->record($node, 'destination-denied', $message, 'error');

        return '';
    }

    public function linkDestination(string $href, Node $node): string
    {
        $allowed = $this->allowed(Exporter::stripBidi(Markdown::clean($href)), $node);
        if (str_starts_with($allowed, '#')) {
            $slug = $this->slugs[Markdown::safeDecode(substr($allowed, 1))] ?? null;
            if ($slug !== null) {
                return '#' . $slug;
            }
        }

        return Markdown::destinationText($allowed);
    }

    /**
     * Markdown::linkTitle(): the tooltip, the `title` attribute, or that of the definition. A reference in an include
     * that its own file does not define is left to the engine path, which kept the definition the resolve found.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function linkTitle(?string $tooltip, ?Attributes $attrs, ?string $key): ?string
    {
        $definition = $key === null ? null : $this->linkDefs[$key] ?? null;
        if ($key !== null && $definition === null && $this->includeDepth > 0) {
            throw new UnsupportedNode();
        }

        return $tooltip ?? $definition->tooltip ?? $this->run->nodes->attrs($attrs)?->exact('title')
            ?? $this->run->nodes->attrs($definition?->attrs)?->exact('title');
    }

    /**
     * Exporter::referenceLabel(): the label of an unresolved reference with its attributes as text.
     */
    public function referenceLabel(?string $refForm, string $key, ?Attributes $attrs, ?string $lang): string
    {
        $label = match ($refForm) {
            'collapsed' => '[]',
            'shortcut' => '',
            default => '[' . $key . ']',
        };

        return $label . InlineRenderer::attributeText($this->run->nodes->attrs($attrs), $lang);
    }

    public function image(Image $node): string
    {
        $alt = Markdown::escapeText($node->alt ?? '', true);
        if ($node->key !== null && $node->src === null) {
            return '![' . $alt . '\]' . Markdown::escapeText($this->referenceLabel($node->refForm, $node->key, $node->attrs, $node->lang));
        }
        $src = Markdown::destinationText($this->allowed(Exporter::stripBidi(Markdown::clean($node->src ?? '')), $node));
        $title = $this->linkTitle($node->tooltip, $node->attrs, $node->key);

        return '![' . $alt . '](' . $src . ($title === null ? '' : ' "' . Markdown::escapeTitle($title) . '"') . ')';
    }

    public function autolink(Autolink $node): string
    {
        $label = Markdown::clean($node->text ?? $node->href);
        if ($this->run->linkDepth > 0) {
            return Markdown::escapeText($label);
        }
        $allowed = $this->allowed(Exporter::stripBidi(Markdown::clean($node->href)), $node);
        $title = $this->run->nodes->attrs($node->attrs)?->exact('title');
        if ($title !== null) {
            return '[' . Markdown::escapeText($label) . '](' . Markdown::destinationText($allowed)
                . ' "' . Markdown::escapeTitle($title) . '")';
        }
        if ($allowed === $label && preg_match('/^[A-Za-z][A-Za-z0-9+.-]{1,31}:[^<>\s\\\\]+$/u', $label) === 1) {
            return '<' . $label . '>';
        }
        if (
            $allowed === 'mailto:' . $label
            && preg_match('/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/', $label) === 1
        ) {
            return '<' . $label . '>';
        }

        return '[' . Markdown::escapeText($label) . '](' . Markdown::destinationText($allowed) . ')';
    }

    public function math(Math $node): string
    {
        $value = Markdown::escapeHtml($node->value);
        $number = $node->display && $node->number !== null
            ? ' ' . Markdown::escapeText($node->numberPrefix ?? '') . ' ' . $node->number : '';

        return ($node->display ? '$$' . $value . '$$' : '$' . $value . '$') . $number;
    }

    /**
     * Exporter::xrefText(): the target's text drawn from the derived-text budget, or the reference as typed.
     */
    public function xref(Xref $node): string
    {
        $text = $node->href === null ? null : $this->xrefText($node->key);
        if ($text === null) {
            $key = Markdown::escapeHtml($node->key);

            return '</#' . ($this->run->linkDepth > 0 ? Markdown::escapeLabelBrackets($key) : $key) . '>';
        }
        $text = $this->run->derive($node, $text) ? $text : $node->key;
        $slug = $this->slugs[Markdown::safeDecode(substr($node->href ?? '', 1))] ?? null;
        if ($this->run->linkDepth > 0 || $slug === null) {
            return Markdown::escapeText($text);
        }

        return '[' . Markdown::escapeText($text) . '](#' . $slug . ')';
    }

    /**
     * The plain text of a cross-reference target, or null where the key has none.
     */
    public function xrefText(string $key): ?string
    {
        if ($this->xrefs === null) {
            $written = new TypedPlainText(!$this->o->smartTypography, $this->o->textQuotes());
            $this->xrefs = new TypedXrefs($this->targets?->document() ?? $this->document, $this->o, $written);
        }

        return $this->xrefs->plain($key);
    }

    public function footnoteRef(FootnoteRef $node): string
    {
        $key = Markdown::escapeHtml($node->key);
        if ($node->number === null && !isset($this->footnotes[$node->key])) {
            return '\[^' . str_replace('\\', '\\\\', $key) . '\]';
        }

        return '[^' . $key . ']';
    }

    public function abbreviation(Abbreviation $node, bool $insideAbbr): string
    {
        $term = Markdown::escapeHtml($node->key);
        // The parse leaves an expansion out past its own budget; the export resolves it again from the definition.
        $expansion = $node->expansion ?? $this->abbreviationDefs[$node->key]->expansion ?? null;
        if ($expansion === null || $insideAbbr || !$this->run->derive($node, $expansion)) {
            return $term;
        }

        return '<abbr title="' . Markdown::escapeAttribute($expansion) . '">' . $term . '</abbr>';
    }

    public function linkDefinition(LinkReferenceDefinition $node, bool $referenced): string
    {
        if ($referenced) {
            return '';
        }
        $allowed = $this->allowed(Exporter::stripBidi(Markdown::clean($node->href)), $node);
        $href = $allowed === '' ? '<>' : Markdown::destinationText($allowed);
        $title = $node->tooltip === null ? '' : ' "' . Markdown::escapeTitle($node->tooltip) . '"';

        return '[' . preg_replace('/[\[\]\\\\]/', '\\\\$0', $node->key) . ']: ' . $href . $title . "\n\n";
    }
}
