<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\ExportText;
use MarkupCarve\Carve\Export\MarkdownSyntax;
use MarkupCarve\Carve\Html\AttributeText;
use MarkupCarve\Carve\Html\Social;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedXrefs;
use MarkupCarve\Carve\Html\UrlPolicy;

/**
 * The readonly inlines whose Markdown does not depend on the inline list around them: destinations, references,
 * notes and derived text.
 *
 * @internal
 */
final class TypedMarkdownLeaves implements TypedXrefText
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
     * @var array<string, \MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition>
     */
    public array $linkDefs = [];

    /**
     * The first abbreviation definition of each key among the blocks of the document, then of each expanded include
     * being written over those around it.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\AbbreviationDef>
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
        $allowed = $this->allowed(ExportText::stripBidi(MarkdownSyntax::clean($href)), $node);
        if (str_starts_with($allowed, '#')) {
            $slug = $this->slugs[MarkdownSyntax::safeDecode(substr($allowed, 1))] ?? null;
            if ($slug !== null) {
                return '#' . $slug;
            }
        }

        return MarkdownSyntax::destinationText($allowed);
    }

    /**
     * The written text of a link. GFM reads `[^a]` as a note before it looks for a destination, so the caret is escaped.
     * The bidirectional controls in front of it are dropped from the output later.
     *
     * @param string $written
     *
     * @return string
     */
    public function linkText(string $written): string
    {
        return preg_match('/^[\x{202A}-\x{202E}\x{2066}-\x{2069}]*\^[^ \t\n]+$/Du', $written) === 1 ? '\\' . $written : $written;
    }

    /**
     * Markdown::linkTitle(): the tooltip, the `title` attribute, or that of the definition.
     */
    public function linkTitle(?string $tooltip, ?Attributes $attrs, ?string $key): ?string
    {
        $definition = $key === null ? null : $this->linkDefs[$key] ?? null;

        return $tooltip ?? $definition->tooltip ?? $this->run->nodes->attrs($attrs)?->exact('title')
            ?? $this->run->nodes->attrs($definition?->attrs)?->exact('title');
    }

    /**
     * A written destination and its title. CommonMark reads a title without a destination as the destination.
     */
    public function target(string $destination, ?string $title): string
    {
        if ($title === null) {
            return $destination;
        }

        return ($destination === '' ? '<>' : $destination) . ' "' . MarkdownSyntax::escapeTitle($title) . '"';
    }

    /**
     * Exporter::referenceLabel(): the label of an unresolved reference with its attributes as text.
     */
    public function referenceLabel(?RefForm $refForm, string $key, ?Attributes $attrs, ?string $lang): string
    {
        $label = match ($refForm) {
            RefForm::Collapsed => '[]',
            RefForm::Shortcut => '',
            default => '[' . $key . ']',
        };

        return $label . AttributeText::of($this->run->nodes->attrs($attrs), $lang);
    }

    public function image(Image $node): string
    {
        $alt = MarkdownSyntax::escapeText($node->alt ?? '', true);
        if ($node->key !== null && $node->src === null) {
            $label = $this->referenceLabel($node->refForm, $node->key, $node->attrs, $node->lang);

            return '![' . $alt . '\]' . MarkdownSyntax::escapeText($label);
        }
        $src = MarkdownSyntax::destinationText($this->allowed(ExportText::stripBidi(MarkdownSyntax::clean($node->src ?? '')), $node));
        $title = $this->linkTitle($node->tooltip, $node->attrs, $node->key);

        return '![' . $alt . '](' . $this->target($src, $title) . ')';
    }

    public function autolink(Autolink $node): string
    {
        $label = MarkdownSyntax::clean($node->text ?? $node->href);
        if ($this->run->linkDepth > 0) {
            return MarkdownSyntax::escapeText($label);
        }
        $allowed = $this->allowed(ExportText::stripBidi(MarkdownSyntax::clean($node->href)), $node);
        $title = $this->run->nodes->attrs($node->attrs)?->exact('title');
        if ($title !== null) {
            return '[' . $this->linkText(MarkdownSyntax::escapeText($label)) . ']('
                . $this->target(MarkdownSyntax::destinationText($allowed), $title) . ')';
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

        return '[' . $this->linkText(MarkdownSyntax::escapeText($label)) . '](' . MarkdownSyntax::destinationText($allowed) . ')';
    }

    /**
     * A math reader decodes no reference, so the value stays as it is. An empty TeX group writes nothing and
     * keeps a `<` from opening a tag. A line that would open a block joins the line above, as TeX reads a line break as
     * a space. After a `%`, which can start a comment, the line break stays. TeX allows no blank line in a formula, and
     * Markdown would end it there. A display formula that ends with a line break closes as a fence, whose opening line
     * holds no formula.
     */
    private function mathText(string $value, bool $display): string
    {
        $lines = (string)preg_replace('/\n[ \t]*+(?=\n)/', '', MarkdownSyntax::clean($value));
        $opener = '\n[ \t]*+(?=>|(?:[*+-]|#{1,6}|1[.)])[ \t\n]|[=-]++[ \t]*+\n|[*_-]{3}|```|~~~)';
        $patterns = ['/<(?=[A-Za-z!?\/])/', '/%[^%\n]*+' . $opener . '/', '/' . $opener . '/'];
        $texts = ['<{}', '$0{}', ' '];
        $last = $display ? strrpos($lines, "\n") : false;
        if ($last !== false && trim(substr($lines, $last)) === '') {
            $open = trim(substr($lines, 0, (int)strpos($lines, "\n"))) === '';
            $lines = ($open ? '' : "\n") . $lines;
            array_unshift($patterns, '/\A[ \t]*+' . $opener . '/');
            array_unshift($texts, '$0{}');
        }

        return (string)preg_replace($patterns, $texts, $lines);
    }

    public function math(Math $node): string
    {
        $value = $this->mathText($node->value, $node->display);
        $number = $node->display && $node->number !== null
            ? ' ' . MarkdownSyntax::escapeText($node->numberPrefix ?? '') . ' ' . $node->number : '';

        return ($node->display ? '$$' . $value . '$$' : '$' . $value . '$') . $number;
    }

    /**
     * Exporter::xrefText(): the target's text drawn from the derived-text budget, or the reference as typed.
     */
    public function xref(Xref $node): string
    {
        $text = $node->href === null ? null : $this->xrefText($node->key);
        if ($text === null) {
            $key = MarkdownSyntax::escapeHtml($node->key);

            return '</#' . ($this->run->linkDepth > 0 ? MarkdownSyntax::escapeLabelBrackets($key) : $key) . '>';
        }
        $text = $this->run->derive($node, $text) ? $text : $node->key;
        $slug = $this->slugs[MarkdownSyntax::safeDecode(substr($node->href ?? '', 1))] ?? null;
        if ($this->run->linkDepth > 0 || $slug === null) {
            return MarkdownSyntax::escapeText($text);
        }

        return '[' . $this->linkText(MarkdownSyntax::escapeText($text)) . '](#' . $slug . ')';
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
        $notes = $this->run->notes;
        $found = $node->number !== null || isset($this->footnotes[$node->key]);
        $label = $notes === null ? ($found ? $node->key : null) : $notes->of($node);
        if ($label === null) {
            return '\[^' . str_replace('\\', '\\\\', MarkdownSyntax::escapeHtml($node->key)) . '\]';
        }

        return '[^' . MarkdownSyntax::escapeHtml($this->run->gfmNoteLabels[$label] ?? $label) . ']';
    }

    public function abbreviation(Abbreviation $node, bool $insideAbbr): string
    {
        $term = MarkdownSyntax::escapeHtml($node->key);
        // The parse leaves an expansion out past its own budget; the export resolves it again from the definition.
        $expansion = $node->expansion ?? $this->abbreviationDefs[$node->key]->expansion ?? null;
        if ($expansion === null || $insideAbbr || !$this->run->derive($node, $expansion)) {
            return $term;
        }
        $this->run->expansions[$node->key][$expansion] = true;

        return '<abbr title="' . MarkdownSyntax::escapeAttribute($expansion) . '">' . $term . '</abbr>';
    }

    public function linkDefinition(LinkReferenceDefinition $node, bool $referenced): string
    {
        if ($referenced) {
            return '';
        }
        $allowed = $this->allowed(ExportText::stripBidi(MarkdownSyntax::clean($node->href)), $node);
        $href = $allowed === '' ? '<>' : MarkdownSyntax::destinationText($allowed);
        $title = $node->tooltip === null ? '' : ' "' . MarkdownSyntax::escapeTitle($node->tooltip) . '"';

        return '[' . preg_replace('/[\[\]\\\\]/', '\\\\$0', $node->key) . ']: ' . $href . $title . "\n\n";
    }
}
