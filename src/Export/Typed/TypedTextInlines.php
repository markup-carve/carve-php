<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\AnsiText;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Export\ExportText;
use MarkupCarve\Carve\Html\AttributeText;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedXrefs;
use MarkupCarve\Carve\Html\UrlPolicy;

/**
 * Inline readonly nodes as plain text or ANSI, the output and the losses of Text's inline writers.
 *
 * @internal
 */
final class TypedTextInlines implements TypedXrefText
{
    /**
     * Exporter::nested(): blocks and inline lists nest this deep at most.
     */
    public int $depth = 0;

    public int $linkDepth = 0;

    public ?TypedExportProfile $profile = null;

    public readonly bool $ansi;

    /**
     * The (term, expansion) pairs this run wrote beside an abbreviation.
     *
     * @var array<string, true>
     */
    public array $expanded = [];

    private int $level = 0;

    /**
     * Above 0 inside a span with an authored `abbr`, whose value is written instead of nested expansions.
     */
    private int $abbrDepth = 0;

    private int $derivedLeft = ExportText::DERIVED_TEXT_BYTES;

    private bool $derivedReported = false;

    private ?TypedXrefs $xrefs = null;

    /**
     * C2-N-098: the labels of the notes, where the document holds an included file.
     */
    public ?TypedNoteLabels $notes = null;

    /**
     * The document cross-references read their targets from, where snippet copies or extensions change it.
     */
    public ?TypedMarkdownTargets $targets = null;

    /**
     * The first definition of each abbreviation key among the document's blocks.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\AbbreviationDef>
     */
    public array $abbreviationDefs = [];

    private ?TypedPlainText $glyphs = null;

    /**
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param \MarkupCarve\Carve\Export\ExportTarget $target
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     * @param array<string, true> $footnotes The keys of the footnote definitions.
     * @param \MarkupCarve\Carve\Export\Typed\TypedExportLosses $losses
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownNodes $nodes
     * @param \MarkupCarve\Carve\Export\Typed\TypedExporters $exporters
     */
    public function __construct(
        private Options $o,
        public readonly ExportTarget $target,
        private Document $document,
        private array $footnotes,
        public readonly TypedExportLosses $losses,
        public readonly TypedMarkdownNodes $nodes,
        private TypedExporters $exporters,
    ) {
        $this->ansi = $target === ExportTarget::Ansi;
    }

    public function style(string $text, string $codes): string
    {
        if (!$this->ansi) {
            return $text;
        }
        // A reset inside the text ends this style too, so the text behind it takes the codes again.
        if (str_contains($text, AnsiText::RESET)) {
            $active = '(?:\x1b\[[1-9][0-9]*m)*?' . preg_quote($codes, '/');
            $text = (string)preg_replace('/(?:\x1b\[0m)++(?!$|' . $active . ')/D', AnsiText::RESET . $codes, $text);
        }

        return $codes . $text . AnsiText::RESET;
    }

    /**
     * Text::clean(): the control characters the target cannot show are dropped.
     */
    public function clean(string $text): string
    {
        $ansi = $this->ansi;
        if (!$ansi && strpbrk($text, "\r\x7f\xc2") === false) {
            return $text;
        }

        return $ansi
            ? (string)preg_replace('/[\x00-\x08\x0b-\x1f\x{7f}-\x{9f}]/u', '', $text)
            : (string)preg_replace('/[\r\x{7f}-\x{9f}]/u', '', $text);
    }

    /**
     * Blocks on one line: their breaks fold into spaces.
     */
    public function oneLine(string $text): string
    {
        return (string)preg_replace('/[ \t\r]*(?:\n[ \t\r]*)+/', ' ', AnsiText::trim(str_replace(AnsiText::BLANK_HOLD, '', $text)));
    }

    /**
     * Text of a degraded construct as the profile's HTML holds it: Profile::textOf() escaped, which drops what
     * HTML cannot hold, and Text::decodeHtml() reads it back.
     */
    public function htmlText(string $text): string
    {
        return AnsiText::decodeHtml(Escape::text($text));
    }

    /**
     * Exporter::nested(): a supplied tree nested past the bound is refused.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function enter(): void
    {
        if ($this->depth >= ExportText::MAX_DEPTH) {
            throw new CarveOptionError('document', 'nested deeper than ' . ExportText::MAX_DEPTH . ' levels');
        }
        $this->depth++;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     */
    public function inlines(array $list): string
    {
        $this->enter();
        $inside = $this->level > 0;
        $this->level++;
        $out = '';
        foreach ($list as $at => $node) {
            if (($node instanceof SoftBreak || $node instanceof HardBreak) && $this->nodes->skippedBreak($list, $at, $inside)) {
                continue;
            }
            $out .= $this->inline($node);
        }
        $this->level--;
        $this->depth--;

        return $out;
    }

    /**
     * Text::unwrapStrong(): ANSI writes a bold title line with no strong of its own inside, whose reset would end the
     * title's styling early.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function withoutStrong(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $children = $node instanceof InlineExtension ? $node->children : $this->nodes->children($node);
            if ($node instanceof Strong) {
                array_push($out, ...$this->withoutStrong($node->children));
            } elseif ($children !== null && method_exists($node, 'withChildren')) {
                /** @var \MarkupCarve\Carve\Ast\InlineContent $copy */
                $copy = $node->withChildren($this->withoutStrong($children));
                $out[] = $copy;
            } else {
                $out[] = $node;
            }
        }

        return $out;
    }

    private function inline(InlineContent $node): string
    {
        if ($this->profile !== null && $node instanceof Node && !$this->profile->allowsInline($node)) {
            $this->profile->degraded($node);

            return $this->clean($this->htmlText($this->profile->inlineText($node)));
        }

        return match (true) {
            $node instanceof Text => $this->clean($node->value),
            $node instanceof SoftBreak => ' ',
            $node instanceof HardBreak => "\n",
            $node instanceof Emphasis => $this->style($this->inlines($node->children), AnsiText::ITALIC),
            $node instanceof Strong => $this->strong($node),
            $node instanceof Code => $this->style($this->clean($node->value), AnsiText::FG_BRIGHT_YELLOW),
            $node instanceof Link => $this->link($node),
            $node instanceof SmartPunctuation => $this->smart($node),
            $node instanceof FootnoteRef, $node instanceof InlineFootnote => $this->noteRef($node),
            $node instanceof Comment => '',
            default => $this->decorated($node),
        };
    }

    private function decorated(InlineContent $node): string
    {
        return match (true) {
            $node instanceof Underline => $this->style($this->inlines($node->children), AnsiText::UNDERLINE),
            $node instanceof Strike => $this->style($this->inlines($node->children), AnsiText::STRIKE),
            $node instanceof Highlight => $this->style($this->inlines($node->children), AnsiText::REVERSE . AnsiText::FG_YELLOW),
            $node instanceof Insert => $this->style($this->inlines($node->children), AnsiText::FG_GREEN . AnsiText::UNDERLINE),
            $node instanceof Delete => $this->ansi
                ? $this->style($this->inlines($node->children), AnsiText::STRIKE . AnsiText::FG_RED)
                : '~' . $this->inlines($node->children) . '~',
            $node instanceof Subscript => $this->ansi
                ? AnsiText::mapOutsideSgr($this->inlines($node->children), AnsiText::SUBSCRIPT) : $this->inlines($node->children),
            $node instanceof Superscript => $this->ansi
                ? AnsiText::mapOutsideSgr($this->inlines($node->children), AnsiText::SUPERSCRIPT) : $this->inlines($node->children),
            $node instanceof SmallCaps => $this->inlines($node->children),
            $node instanceof Span => $this->span($node),
            default => $this->leaf($node),
        };
    }

    private function leaf(InlineContent $node): string
    {
        return match (true) {
            $node instanceof Image => $this->image($node),
            $node instanceof Autolink => $this->autolink($node),
            $node instanceof Xref => $this->xref($node),
            $node instanceof LiteralInline => $this->clean($node->value),
            $node instanceof Math => $this->math($node),
            $node instanceof Symbol => ':' . $this->clean($node->name) . ':',
            $node instanceof Mention => $this->clean($node->label ?? '@' . $node->target),
            $node instanceof Tag => '#' . $this->clean($node->name),
            $node instanceof CaptionNumber => $node->n === null ? '#' : (string)$node->n,
            $node instanceof NonBreakingSpace => AnsiText::NBSP_HOLD,
            default => $this->rare($node),
        };
    }

    private function rare(InlineContent $node): string
    {
        return match (true) {
            $node instanceof Abbreviation => $this->abbreviation($node),
            $node instanceof CitationGroup => $this->clean($node->raw),
            $node instanceof InlineExtension => $this->exporters->output(
                $node,
                fn (): string => $this->inlines($this->nodes->extensionContent($node)),
            ),
            $node instanceof Ruby => $this->ruby($node),
            $node instanceof RawInline => $this->rawInline($node),
            $node instanceof CriticComment => $this->criticComment($node),
            // Any kind Text has no writer for writes nothing.
            default => '',
        };
    }

    private function strong(Strong $node): string
    {
        $only = count($node->children) === 1 ? $node->children[0] : null;
        if ($this->ansi && $only instanceof Emphasis) {
            return $this->style($this->inlines($only->children), AnsiText::BOLD . AnsiText::ITALIC);
        }

        return $this->style($this->inlines($node->children), AnsiText::BOLD);
    }

    /**
     * Exporter::smartText(): the source while smart typography is off, else the glyph of the quotes.
     */
    private function smart(SmartPunctuation $node): string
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

    private function link(Link $node): string
    {
        if ($node->key !== null && $node->href === null) {
            $label = $this->referenceLabel($node->refForm, $node->key, $node->attrs, $node->lang);

            return '[' . $this->inlines($node->children) . ']' . $this->clean($label);
        }
        if ($this->linkDepth > 0) {
            return $this->inlines($node->children);
        }
        if ($this->ansi && $this->profile?->refuses($node) === true) {
            $this->destination($node->href ?? '', $node);

            return $this->clean($this->htmlText($this->profile->inlineText($node)));
        }
        $this->linkDepth++;
        $label = $this->inlines($node->children);
        $this->linkDepth--;
        if (!$this->ansi) {
            return $label;
        }
        $authored = ExportText::stripBidi($this->clean($node->href ?? ''));
        $out = $this->style($label, AnsiText::UNDERLINE . AnsiText::FG_BLUE);
        if ($authored !== '' && !str_starts_with($authored, '#') && $authored !== AnsiText::stripAnsi($label)) {
            $out .= $this->style(' (' . $this->destination($authored, $node) . ')', AnsiText::DIM);
        }

        return $out;
    }

    /**
     * Exporter::allowedDestination(): a denied destination is blanked and recorded.
     */
    public function destination(string $url, Node $node): string
    {
        if (UrlPolicy::passes($url, $this->o)) {
            return $url;
        }
        $message = $node instanceof Image ? 'Blanked a denied image source' : 'Blanked a denied destination scheme';
        $this->losses->record($node, 'destination-denied', $message, 'error');

        return '';
    }

    /**
     * Exporter::referenceLabel(): the label of an unresolved reference with its attributes as text.
     */
    private function referenceLabel(?RefForm $refForm, string $key, ?Attributes $attributes, ?string $lang): string
    {
        $label = match ($refForm) {
            RefForm::Collapsed => '[]',
            RefForm::Shortcut => '',
            default => '[' . $key . ']',
        };

        return $label . AttributeText::of($this->nodes->attrs($attributes), $lang);
    }

    private function image(Image $node): string
    {
        $alt = $this->clean($node->alt ?? '');
        if ($node->key !== null && $node->src === null) {
            return '![' . $alt . ']' . $this->clean($this->referenceLabel($node->refForm, $node->key, $node->attrs, $node->lang));
        }
        if (!$this->ansi) {
            return $alt;
        }

        return $this->style('[img:', AnsiText::FG_MAGENTA) . ($alt === '' ? '' : ' ' . $alt) . $this->style(']', AnsiText::FG_MAGENTA);
    }

    private function noteRef(FootnoteRef|InlineFootnote $node): string
    {
        if ($node instanceof InlineFootnote) {
            $depth = $this->linkDepth;
            $this->linkDepth = 0;
            $out = '(' . $this->inlines($node->children) . ')';
            $this->linkDepth = $depth;

            return $out;
        }
        $found = $node->number !== null || isset($this->footnotes[$node->key]);
        $label = $this->notes === null ? ($found ? $node->key : null) : $this->notes->of($node);
        // An unresolved reference stays as typed and unstyled: the construct did not form.
        if ($label === null) {
            $key = $this->clean($node->key);
            $attrs = $node->attrs;
            if (
                $attrs !== null && $attrs->id === null && count($attrs->classes ?? []) === 1 && $attrs->keyValues === null
                && $node->lang === null
            ) {
                return '[^' . $key . ']{.' . $this->clean(($attrs->classes ?? [])[0]) . '}';
            }

            return '[^' . $key . ']' . $this->clean(AttributeText::of($this->nodes->attrs($attrs), $node->lang));
        }

        return $this->style('[' . $this->clean($label) . ']', AnsiText::FG_CYAN . AnsiText::BOLD);
    }

    private function math(Math $node): string
    {
        $number = $node->display && $node->number !== null
            ? ' ' . $this->clean($node->numberPrefix ?? '') . ' ' . $node->number : '';

        return $this->style($this->clean($node->value), AnsiText::FG_BRIGHT_MAGENTA) . $number;
    }

    private function autolink(Autolink $node): string
    {
        $text = $this->clean($node->text ?? $node->href);
        if ($this->ansi && $this->linkDepth === 0 && $this->profile?->refuses($node) === true) {
            $this->destination($node->href, $node);

            return $text;
        }

        return $this->linkDepth > 0 ? $text : $this->style($text, AnsiText::UNDERLINE . AnsiText::FG_BLUE);
    }

    public function xrefText(string $key): ?string
    {
        if ($this->xrefs === null) {
            $written = new TypedPlainText(!$this->o->smartTypography, $this->o->textQuotes());
            $this->xrefs = new TypedXrefs($this->targets?->document() ?? $this->document, $this->o, $written);
        }

        return $this->xrefs->plain($key);
    }

    /**
     * Exporter::xrefText(): the target's text drawn from the derived-text budget, its key past the budget, or the
     * reference as typed where it found no target.
     */
    private function xref(Xref $node): string
    {
        $text = $node->href === null ? null : $this->xrefText($node->key);
        if ($text === null) {
            return $this->clean('</#' . $node->key . '>');
        }
        $text = $this->clean($this->derive($node, $text) ? $text : $node->key);

        return $this->linkDepth === 0 ? $this->style($text, AnsiText::UNDERLINE . AnsiText::FG_BLUE) : $text;
    }

    private function abbreviation(Abbreviation $node): string
    {
        $term = $this->clean($node->key);
        // The parse leaves an expansion out past its own budget; the export resolves it again from the definition.
        $expansion = $node->expansion ?? $this->abbreviationDefs[$node->key]->expansion ?? null;
        if ($this->abbrDepth > 0 || $expansion === null || !$this->derive($node, $expansion)) {
            return $term;
        }
        $this->expanded[$node->key . "\0" . $expansion] = true;

        return $term . $this->style(' (' . $this->clean($expansion) . ')', AnsiText::DIM);
    }

    private function ruby(Ruby $node): string
    {
        $this->losses->record($node, 'ruby-flattened', 'Flattened ruby annotation while rendering ' . $this->target->value);
        $out = '';
        foreach ($node->pairs as $pair) {
            $out .= $this->inlines($pair->base) . '(' . $this->inlines($pair->annotation) . ')';
        }

        return $out;
    }

    private function rawInline(RawInline $node): string
    {
        $this->rawDropped($node, $node->format, false);

        return '';
    }

    /**
     * Exporter::rawDropped().
     */
    public function rawDropped(Node $node, string $format, bool $block): void
    {
        $this->losses->record($node, 'raw-format-dropped', 'Dropped ' . ($block ? 'block' : 'inline') . ' raw format "'
            . $format . '" while rendering ' . $this->target->value);
    }

    private function criticComment(CriticComment $node): string
    {
        $this->losses->record(
            $node,
            'editorial-comment-flattened',
            'Flattened an editorial comment while rendering ' . $this->target->value,
        );

        return $this->clean($node->value);
    }

    /**
     * Text::span(): a span with an authored `abbr` writes its value after the content, and no expansion nested in it.
     */
    private function span(Span $node): string
    {
        $abbr = $this->nodes->attrs($node->attrs)?->exact('abbr');
        if ($abbr === null) {
            return $this->inlines($node->children);
        }
        $this->abbrDepth++;
        $inner = $this->inlines($node->children);
        $this->abbrDepth--;
        if ($abbr === '' || !$this->derive(null, $abbr)) {
            return $inner;
        }

        return $inner . $this->style(' (' . $this->clean($abbr) . ')', AnsiText::DIM);
    }

    /**
     * Exporter::drawDerived(): takes `$text` from the budget of derived text; past it the caller writes the plain
     * form, and the first such occurrence is recorded.
     */
    private function derive(?Node $node, string $text): bool
    {
        $cost = strlen($text);
        if ($cost <= $this->derivedLeft) {
            $this->derivedLeft -= $cost;

            return true;
        }
        if (!$this->derivedReported) {
            $this->derivedReported = true;
            $this->losses->record($node, 'derived-text-budget', 'Wrote an abbreviation or a cross-reference in its plain form: '
                . 'the derived text of this render reached its budget of ' . ExportText::DERIVED_TEXT_BYTES . ' bytes');
        }

        return false;
    }
}
