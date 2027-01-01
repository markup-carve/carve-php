<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Div;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\Heading;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;
use Djot\Node\Block\Paragraph;
use Djot\Node\Block\RawBlock;
use Djot\Node\Document;
use Djot\Node\Inline\FootnoteRef;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\RawInline;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Span;
use Djot\Node\Inline\Superscript;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Renderer\HtmlRenderer;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Import\Elements;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\ReferenceKeys;
use MarkupCarve\Carve\Import\Whitespace;

/**
 * The library renderer without its URL blanking: the HTML importer's URL policy (C2-M-051) decides and reports every destination.
 * An image with an undefined reference is `<img>` with only its own attributes, `alt` and `src` included, as djot.js
 * renders it.
 * Raw content and headings are written here rather than by render listeners: with any listener the library builds an
 * event for every node.
 *
 * @internal
 */
final class DjotHtmlRenderer extends HtmlRenderer
{
    /**
     * @var list<string> The end of a span that can be math without content; the importer below decides whether it is.
     */
    private const MAYBE_EMPTY_MATH = ['>\(\)</span>', '>\[\]</span>'];

    /**
     * HTML keeps the first spelling and value of a repeated name; classes remain additive.
     *
     * @param array<string, string> $attrs
     *
     * @return array<string, string>
     */
    protected function foldAttributeNames(array $attrs): array
    {
        $first = [];
        $out = [];
        foreach ($attrs as $name => $value) {
            $folded = strtolower($name);
            if (!isset($first[$folded])) {
                $first[$folded] = $name;
                $out[$name] = $value;
            } elseif (str_starts_with($folded, 'data-carve-') && $name === $folded) {
                // Generated carriers use the canonical name and win over authored case variants.
                $out[$first[$folded]] = $value;
            } elseif ($folded === 'class') {
                $out[$first[$folded]] = trim($out[$first[$folded]] . ' ' . $value);
            }
        }

        return $out;
    }

    private int $topBlock = 0;

    /**
     * Source ordinals of top-level blocks the HTML reader drops.
     *
     * @var list<int>
     */
    private array $droppedTopBlocks = [];

    /**
     * The HTML reader's answer for repeated textless blocks that need a probe.
     *
     * @var array<string, bool>
     */
    private array $emptyFlowCache = [];

    /**
     * A dropped textless block that opens a comment range its own block does not close.
     */
    private ?string $openRange = null;

    private ?DjotBlockParser $parser = null;

    private ?Sink $sink = null;

    private ?DjotNestedLinks $nestedLinks = null;

    private ?DjotShadowedReferences $shadowed = null;

    public function readReferencesOf(DjotBlockParser $parser): self
    {
        $this->parser = $parser;

        return $this;
    }

    public function nestLinksWith(DjotNestedLinks $nestedLinks): self
    {
        $this->nestedLinks = $nestedLinks;

        return $this;
    }

    public function shadowWith(DjotShadowedReferences $shadowed): self
    {
        $this->shadowed = $shadowed;

        return $this;
    }

    public function writeRawTo(Sink $sink): self
    {
        $this->sink = $sink;

        return $this;
    }

    protected function renderNode(Node $node): string
    {
        $top = $node->getParent() instanceof Document ? $this->topBlock++ : null;
        if ($node instanceof RawInline) {
            return Sink::rawInline($node->getFormat(), $node->getContent());
        }
        if ($node instanceof RawBlock && $this->sink !== null) {
            return $this->rawBlock($node, $this->sink);
        }
        // Carve generates its own section ids, so only an authored id is written.
        $html = $node instanceof Heading ? $this->renderAuthoredHeading($node) : parent::renderNode($node);
        if ($top !== null && $this->parser?->notePositions !== [] && $this->emptyFlowBlock($html)) {
            $this->droppedTopBlocks[] = $top;
        }

        return $html;
    }

    /**
     * A raw block with attributes stands in a `<pre>`, so they are read as those of a code block.
     */
    private function rawBlock(RawBlock $node, Sink $sink): string
    {
        $title = $node->getAttribute('title');
        $attrs = $this->renderAttributesExcluding($node, ['title']);
        if ($attrs === '' && $title === null) {
            return $sink->rawBlock($node->getFormat(), $node->getContent()) . "\n";
        }
        $placeholder = $sink->rawBlock($node->getFormat(), $node->getContent(), $title === null ? null : (string)$title);

        return '<pre' . $attrs . '><code>' . $this->escape($placeholder) . "\n</code></pre>\n";
    }

    /**
     * Translate a Djot source-block boundary to the blocks that survive HTML import.
     *
     * @param array<array{key: string, before: int}> $positions
     *
     * @return array<array{key: string, before: int}>
     */
    public function importedNotePositions(array $positions): array
    {
        foreach ($positions as $index => $position) {
            $positions[$index]['before'] = $position['before'] - $this->droppedBefore($position['before']);
        }

        return $positions;
    }

    private function droppedBefore(int $before): int
    {
        $low = 0;
        $high = count($this->droppedTopBlocks);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($this->droppedTopBlocks[$middle] < $before) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    private function emptyFlowBlock(string $html): bool
    {
        $open = $this->openRange;
        $this->openRange = null;
        if (preg_match('/^<(?:p|h[1-6])(?:\s[^>]*)?>/i', $html) !== 1) {
            return false;
        }
        $text = strip_tags(str_replace(self::MAYBE_EMPTY_MATH, '></span>', rtrim($html, "\n"), $maybeMath));
        $void = preg_match('/<(?:img|br|hr|input|svg|math)\b/i', $html) === 1;
        // Whitespace alone is checked by the importer below, unless a void element holds the block.
        if ($text !== '' && ($void || trim($text) !== '')) {
            return false;
        }
        // Attribute-free, textless HTML without a void element has no block the reader can retain.
        if ($text === '' && $maybeMath === 0 && !$void && !str_contains($html, '=')) {
            return true;
        }

        // A range end is read with the dropped block that opened its range, as the importer pairs them.
        $read = $open !== null && str_contains($html, 'comment-end') ? $open . $html : $html;
        if (isset($this->emptyFlowCache[$read])) {
            $dropped = $this->emptyFlowCache[$read];
        } else {
            $dropped = HtmlImporter::import($read)->tree->children === [];
            if (count($this->emptyFlowCache) < 64) {
                $this->emptyFlowCache[$read] = $dropped;
            }
        }
        if ($dropped && str_contains($html, 'comment-start')) {
            $this->openRange = $html;
        }

        return $dropped;
    }

    /**
     * C2-M-027, carve#7542: djot.js moves the attributes of a top-level heading with an authored id to its section.
     */
    private function renderAuthoredHeading(Heading $node): string
    {
        $tag = 'h' . $node->getLevel();
        $body = $this->renderChildren($node);
        if ($body === '' && $node->getParent() instanceof Document) {
            // As in djot.js output, the empty heading opens a section, so the tree keeps it and the writer reports it.
            return '<section><' . $tag . $this->renderAttributesExcluding($node, []) . '></' . $tag . "></section>\n";
        }
        $content = $body . '</' . $tag . '>';
        if (!$node->getParent() instanceof Document) {
            return '<' . $tag . $this->renderAttributesExcluding($node, []) . '>' . $content . "\n";
        }
        $attributes = $this->foldAttributeNames($node->getAttributes());
        // djot.js knows the lowercase name only; an empty id in any case is none to the HTML importer.
        if ((string)($attributes['id'] ?? '') !== '' && count($attributes) > 1) {
            return '<section' . $this->renderAttributesExcluding($node, []) . '><' . $tag . '>' . $content . "</section>\n";
        }
        $emptyId = (array_change_key_case($attributes)['id'] ?? null) === '';

        $heading = '<' . $tag . $this->renderAttributesExcluding($node, $emptyId ? ['id'] : []) . '>' . $content;

        // Empty spans, of math too, may leave no content; the section keeps the heading in the tree, as above.
        $text = strip_tags(str_replace(self::MAYBE_EMPTY_MATH, '></span>', $body));

        return (trim($text) === '' ? '<section>' . $heading . '</section>' : $heading) . "\n";
    }

    /**
     * The characters of JavaScript `\s`, for a PCRE class.
     *
     * @var string
     */
    public const JS_SPACE = Whitespace::JS_SPACE;

    /**
     * The characters the 0.1 importer percent-encoded in a destination; Carve cannot spell whitespace there (C2-I-067).
     *
     * @var string
     */
    private const UNSPELLED_DESTINATION = '/[' . self::JS_SPACE . '"<>`]/u';

    private function encodeDestination(string $destination): string
    {
        return preg_replace_callback(
            self::UNSPELLED_DESTINATION,
            static fn (array $match): string => rawurlencode($match[0]),
            $destination,
        ) ?? $destination;
    }

    protected function renderLink(Link $node): string
    {
        return $this->nestedLinks === null || $node->isAutolink()
            ? $this->renderOwnLink($node)
            : $this->nestedLinks->render($node, fn (): string => $this->renderOwnLink($node));
    }

    private function renderOwnLink(Link $node): string
    {
        $suffix = $this->parser === null ? null : $this->textReference($node, $this->parser);
        if ($suffix !== null) {
            return '[' . $this->renderChildren($node) . $this->escape($suffix);
        }
        $destination = $node->getDestination();
        if ($destination !== null && !$node->isAutolink() && $this->parser?->namesGeneratedHeading($node) !== true) {
            $node->setDestination($this->encodeDestination($destination));
        }

        return parent::renderLink($node);
    }

    /**
     * What stands behind the label of a reference that stays text; a reference that stays a link gets its carriers.
     */
    private function textReference(Link $node, DjotBlockParser $parser): ?string
    {
        if ($parser->hasUndefinedReference($node)) {
            $this->reportLoss('An unresolved Djot reference loses its link element.');
            $suffix = $parser->emptyReferenceSource($node);
            if ($suffix !== null) {
                return $suffix;
            }
        }
        $reference = $parser->unresolvedReference($node);
        if ($reference === null) {
            return null;
        }
        [$key, $collapsed] = $reference;
        if ($this->shadowed?->shadows($collapsed ? (string)$parser->referenceKey($node) : $key) === true) {
            return $parser->referenceSource($node);
        }
        if ($collapsed ? ReferenceKeys::holdsComment($key) : ReferenceKeys::unspellable($key)) {
            return DjotShadowedReferences::suffix($node, $collapsed ? '' : $key);
        }
        $node->setAttribute('data-carve-ref', $key);
        if ($collapsed) {
            $node->setAttribute('data-carve-ref-collapsed', '');
        }

        return null;
    }

    /**
     * carve#7214: a `)` delimiter is part of the list kind (C2-B-037, C2-H-031); `(1)` has none in Carve, so it is
     * written as `.` and reported (carve-js#6958).
     * carve#7472: a tight list carries its spacing, since its attributed paragraphs are written in `<p>`.
     */
    protected function renderList(ListBlock $node): string
    {
        if ($node->getListType() === ListBlock::TYPE_ORDERED && $node->getMarker() === ')') {
            $node->setAttribute('data-delim', ')');
        }
        if ($node->getListType() === ListBlock::TYPE_ORDERED && $node->getMarker() === '()') {
            $style = $node->getStyle() ?? '1';
            $this->reportLoss("Djot list delimiter ({$style}) has no counterpart in Carve", 'import-element-mapped');
        }
        if ($node->isTight()) {
            $node->setAttribute('data-carve-tight', '');
        }

        return parent::renderList($node);
    }

    private bool $tightItem = false;

    protected function renderListItem(ListItem $node, bool $tight = true): string
    {
        $previous = $this->tightItem;
        $this->tightItem = $tight;
        try {
            return parent::renderListItem($node, $tight);
        } finally {
            $this->tightItem = $previous;
        }
    }

    protected function renderParagraph(Paragraph $node): string
    {
        if (
            $this->tightItem && $node->getParent() instanceof Div
            && array_diff_key($node->getAttributes(), ['data-source-line' => true]) === []
            && !$this->isImageRun($node)
        ) {
            return rtrim($this->renderChildren($node), " \t") . "\n";
        }
        // Raw spans alone in a tight item would read as blocks. The line feed keeps the library from taking the `<p>` off.
        $lead = $this->tightItem && $node->getParent() instanceof ListItem && $this->isRawRun($node) ? "\n" : '';

        return $lead . parent::renderParagraph($node);
    }

    /**
     * Whether `$node` holds raw spans with a format Carve can name, and nothing else but blanks.
     */
    private function isRawRun(Paragraph $node): bool
    {
        $holdsRaw = false;
        foreach ($node->getChildren() as $child) {
            if ($child instanceof RawInline && Elements::isRawFormat($child->getFormat())) {
                $holdsRaw = true;
            } elseif (!$child instanceof SoftBreak && !($child instanceof Text && trim($child->getContent(), " \t\n\f\r") === '')) {
                return false;
            }
        }

        return $holdsRaw;
    }

    private function isImageRun(Paragraph $node): bool
    {
        $children = $node->getChildren();
        if (count($children) < 2) {
            return false;
        }
        foreach ($children as $child) {
            if (!$child instanceof Image) {
                return false;
            }
        }

        return true;
    }

    protected function renderFootnote(Footnote $node): string
    {
        $result = parent::renderFootnote($node);
        $context = $this->getRenderContext();
        $label = $node->getLabel();
        if (!isset($context->footnoteNumbers[$label])) {
            $context->footnoteNumbers[$label] = ++$context->footnoteCounter;
        }

        return $result;
    }

    protected function renderImage(Image $node): string
    {
        $this->carryAuthoredAlt($node);
        if ($this->parser?->hasUndefinedReference($node) !== true) {
            $this->reportImageChildren($node);
            if ($this->parser?->namesGeneratedHeading($node) !== true) {
                $node->setSource($this->encodeDestination($node->getSource()));
            }

            return parent::renderImage($node);
        }

        $suffix = $this->parser->emptyReferenceSource($node);
        if ($suffix !== null) {
            $this->reportLoss('An unresolved Djot image reference loses its image element.');
            $this->reportImageChildren($node);

            return '![' . $this->escape($node->getAlt()) . $this->escape($suffix);
        }
        $reference = $this->parser->unresolvedReference($node);
        if ($this->parser->referenceKey($node) !== '') {
            $this->reportLoss('An unresolved Djot image reference loses its image element.');
        }
        $this->reportImageChildren($node);
        if ($reference !== null) {
            [$key, $collapsed] = $reference;
            if (!$collapsed && ReferenceKeys::unspellable($key)) {
                return '![' . $this->escape($node->getAlt()) . $this->escape(DjotShadowedReferences::suffix($node, $key));
            }
            $node->setAttribute('data-carve-ref', $key);
            if ($collapsed) {
                $node->setAttribute('data-carve-ref-collapsed', '');
            }
        }

        return '<img alt="' . $this->escapeAttribute($node->getAlt()) . '"' . $this->renderAttributesExcluding($node, ['alt'])
            . ($this->xhtml ? ' />' : '>');
    }

    private function reportImageChildren(Image $node): void
    {
        for ($losses = $this->parser?->unresolvedImageLinks($node) ?? 0; $losses > 0; $losses--) {
            $this->reportLoss('An unresolved Djot reference loses its link element.');
        }
    }

    /**
     * carve#7232, carve-js#6958: a Djot construct that keeps its text but loses its element or its marker.
     */
    private function reportLoss(string $message, string $code = 'structure-unspellable'): void
    {
        if ($this->sink !== null) {
            $this->sink->losses[] = new Diagnostic(
                new RecordCode($code),
                Severity::Warning,
                Channel::RenderLoss,
                $message,
                foreignType: 'djot',
            );
        }
    }

    private function carryAuthoredAlt(Image $node): void
    {
        $attributes = $node->getAttributes();
        if (!array_key_exists('alt', $attributes) || $this->sink?->djotAltCarrier === null) {
            return;
        }
        foreach (array_keys($attributes) as $key) {
            $node->removeAttribute($key);
        }
        $carrier = $this->sink->djotAltCarrier;
        $mapped = [];
        foreach ($attributes as $key => $value) {
            $mapped[$key === 'alt' ? $carrier : $key] = $value;
        }
        $node->setAttributes($mapped);
    }

    /**
     * The HTML importer drops event handlers and reports them, as it does for HTML input.
     *
     * @param array<string, string> $attrs
     *
     * @return array<string, string>
     */
    protected function sanitizeAttributes(array $attrs): array
    {
        if ($this->sink !== null && !$this->sink->djotNoteLikeMarkup) {
            foreach ($attrs as $name => $value) {
                if (preg_match('/footnote|doc-/i', $name . ' ' . $value) === 1) {
                    $this->sink->djotNoteLikeMarkup = true;

                    break;
                }
            }
        }

        return $attrs;
    }

    protected function renderSuperscript(Superscript $node): string
    {
        $html = parent::renderSuperscript($node);
        if ($this->sink !== null && str_contains($html, 'role="doc-noteref"')) {
            $this->sink->djotNoteLikeMarkup = true;
        }

        return $html;
    }

    /**
     * The library with U+E000 as text; it writes an escaped space with that character.
     */
    protected function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
    }

    public function escapeAttribute(string $text): string
    {
        return htmlspecialchars($text, ENT_COMPAT | ENT_HTML5, 'UTF-8');
    }

    protected function sanitizeUrlBaseline(string $url): string
    {
        return $url;
    }

    protected function renderFootnoteRef(FootnoteRef $node): string
    {
        $html = parent::renderFootnoteRef($node);
        $end = strpos($html, '>');
        if ($end === false) {
            return $html;
        }

        $label = $this->escapeAttribute(NoteKeys::djot($node->getLabel()));
        $html = substr_replace($html, ' data-carve-footnote-label="' . $label . '"' . $this->noteCallAttributes($node), $end, 0);
        // An authored id replaces the generated one, which would otherwise win as the first of two.
        $id = array_change_key_case($this->foldAttributeNames($node->getAttributes()))['id'] ?? null;

        return $id === null ? $html
            : (string)preg_replace_callback('/ id="[^"]*"/', fn (): string => ' id="' . $this->escapeAttribute($id) . '"', $html, 1);
    }

    /**
     * The names the render writes itself stand under the prefix of the sink, which the importer takes off again.
     */
    private function noteCallAttributes(FootnoteRef $node): string
    {
        $prefix = $this->sink?->djotNoteCarrier;
        $authored = $node->getAttributes();
        $written = $prefix === null ? [] : array_intersect_key($authored, ['href' => true, 'role' => true, 'data-footnote-ref' => true]);
        $own = $this->renderableNoteAttributes($written);
        $other = $this->renderableNoteAttributes(array_diff_key($authored, $written));
        $attributes = [];
        foreach (array_keys($authored) as $name) {
            if (isset($own[$name])) {
                $attributes[$prefix . '-' . $name] = $own[$name];
            } elseif (isset($other[$name])) {
                $attributes[$name] = $other[$name];
            }
        }

        return $this->renderAttributeArray($attributes);
    }

    /**
     * @param array<string, string> $attributes
     *
     * @return array<string, string>
     */
    private function renderableNoteAttributes(array $attributes): array
    {
        if ($attributes === []) {
            return [];
        }
        $holder = new Span();
        $holder->setAttributes($attributes);

        return $this->getRenderableAttributes($holder, ['id']);
    }

    /**
     * The importer drops backlinks, and one it never sees cannot be mistaken for a link the author wrote (carve#7561).
     * The library replaces every U+0000 of the input, so the marker is free.
     */
    protected function generateBacklinks(int $number, int $refCount): string
    {
        return "\0";
    }

    protected function renderFootnotesSection(): string
    {
        $html = str_replace(["<p>\0</p>\n", "\0"], '', parent::renderFootnotesSection());
        $context = $this->getRenderContext();
        $labels = [];
        foreach ($context->footnoteNumbers as $label => $number) {
            if (!isset($context->inlineFootnoteRenderers[$number])) {
                $labels[$number] ??= $label;
            }
        }

        return preg_replace_callback('/<li id="fn([0-9]+)"/', static function (array $match) use ($labels): string {
            $label = $labels[(int)$match[1]] ?? null;
            if ($label === null) {
                return $match[0];
            }

            $escaped = htmlspecialchars(NoteKeys::djot((string)$label), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            return $match[0] . ' data-carve-footnote-label="' . $escaped . '"';
        }, $html) ?? $html;
    }
}
