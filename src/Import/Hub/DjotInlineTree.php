<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Footnote;
use Djot\Node\Inline\Code;
use Djot\Node\Inline\EscapedText;
use Djot\Node\Inline\FootnoteRef;
use Djot\Node\Inline\HardBreak;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\InlineNode;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Math;
use Djot\Node\Inline\RawInline;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Span;
use Djot\Node\Inline\Symbol;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use LogicException;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportInputReason;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Option\ImportFormat;

/**
 * Builds the library's nodes from the inline events of `DjotInlineMatcher`, as the djot.js handlers do.
 *
 * @internal
 */
final class DjotInlineTree
{
    /**
     * @var non-empty-list<\MarkupCarve\Carve\Import\Hub\DjotInlineFrame>
     */
    private array $frames;

    /**
     * @var array<\MarkupCarve\Carve\Import\Hub\DjotInlineReference>
     */
    public array $references = [];

    /**
     * @param \Djot\Node\Node $parent
     * @param string $text
     * @param \MarkupCarve\Carve\Import\Hub\DjotReferenceText $referenceText
     * @param \MarkupCarve\Carve\Import\Hub\DjotBlockParser $blockParser
     * @param \MarkupCarve\Carve\Import\Hub\DjotInlineParser $parser
     */
    public function __construct(
        Node $parent,
        private readonly string $text,
        private readonly DjotReferenceText $referenceText,
        private readonly DjotBlockParser $blockParser,
        private readonly DjotInlineParser $parser,
    ) {
        $opensNote = $parent->getParent() instanceof Footnote && $parent->getParent()->getChildren()[0] === $parent;
        $this->frames = [new DjotInlineFrame($parent, 0, false, false, opensLine: $opensNote)];
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Import\Hub\DjotInlineMatch> $matches
     */
    public function build(array $matches): void
    {
        for ($index = 0, $count = count($matches); $index < $count; $index++) {
            $match = $matches[$index];
            if ($match->close > 0 && $match->event !== DjotInlineEvent::Text) {
                $this->closeLink($match, $matches[$match->close]);
                $index = $match->close;

                continue;
            }
            $this->read($match);
        }
        $this->flush($this->top());
    }

    private function top(): DjotInlineFrame
    {
        return $this->frames[array_key_last($this->frames)];
    }

    private function read(DjotInlineMatch $match): void
    {
        $top = $this->top();
        switch ($match->event) {
            case DjotInlineEvent::Text:
                if ($match->end >= $match->start) {
                    $top->addText(substr($this->text, $match->start, $match->end - $match->start + 1), $match->escaped);
                }

                break;
            case DjotInlineEvent::Attributes:
                $this->attach($top, $match);

                break;
            case DjotInlineEvent::PairOpen:
            case DjotInlineEvent::SpanOpen:
            case DjotInlineEvent::LinkOpen:
            case DjotInlineEvent::ImageOpen:
                $this->open($match);

                break;
            case DjotInlineEvent::PairClose:
            case DjotInlineEvent::SpanClose:
                $this->close($match);

                break;
            case DjotInlineEvent::OpenMarker:
            case DjotInlineEvent::ImageMarker:
            case DjotInlineEvent::LabelClose:
                break;
            default:
                $this->leaf($match);
        }
    }

    private function leaf(DjotInlineMatch $match): void
    {
        if ($match->event === DjotInlineEvent::SoftBreak || $match->event === DjotInlineEvent::HardBreak) {
            $this->add($match->event === DjotInlineEvent::SoftBreak ? new SoftBreak() : new HardBreak(), DjotInlineTip::Inert);
            $this->top()->opensLine = true;

            return;
        }
        $glyph = $match->event->glyph();
        if ($glyph !== null) {
            $this->addGlyph($glyph, $match->event->source());

            return;
        }
        $source = substr($this->text, $match->start, $match->end - $match->start + 1);
        switch ($match->event) {
            case DjotInlineEvent::NonBreakingSpace:
                $space = new EscapedText("\u{A0}");
                $this->referenceText->set($space, '');
                $this->add($space, DjotInlineTip::Inert);

                break;
            case DjotInlineEvent::Symbol:
                $this->add(new Symbol(substr($source, 1, -1)), DjotInlineTip::Inert);

                break;
            case DjotInlineEvent::NoteReference:
                $this->add(new FootnoteRef(DjotInlineParser::normalizeLabel(substr($source, 2, -1))));

                break;
            case DjotInlineEvent::Autolink:
                $this->add(self::autolink($match->value));

                break;
            case DjotInlineEvent::RawInline:
                $this->add(new RawInline($match->value, $match->format));

                break;
            case DjotInlineEvent::InlineMath:
            case DjotInlineEvent::DisplayMath:
                $this->add(new Math($match->value, $match->event === DjotInlineEvent::DisplayMath));

                break;
            default:
                $rawAttempt = substr_compare($this->text, '{=', min($match->end + 1, strlen($this->text)), 2) === 0;
                $this->add(new Code($this->top()->inImage || $rawAttempt ? $match->value : DjotCodeBoundary::join($match->value)));
        }
    }

    /**
     * carve#7213: djot.js#162 prefixes `mailto:` to an address that already has a scheme.
     */
    private static function autolink(string $address): Link
    {
        $email = preg_match('/[^:]@/', $address) === 1;
        $scheme = $email && preg_match('/\A[A-Za-z][A-Za-z0-9+.-]*:/', $address) === 1;
        $link = new Link(($email && !$scheme ? 'mailto:' : '') . $address);
        $link->setAutolink(true);
        if ($scheme && Scanner::isUrl($address)) {
            $link->setAttribute('data-carve-autolink', '');
        }
        $link->appendChild(new Text($address));

        return $link;
    }

    private function add(InlineNode $node, DjotInlineTip $tip = DjotInlineTip::Node, ?DjotInlineReference $reference = null): void
    {
        $top = $this->top();
        $this->flush($top);
        $top->node->appendChild($node);
        $top->setTip($tip, $node, $reference);
    }

    private function addGlyph(string $glyph, string $source): void
    {
        $node = new Text($glyph);
        $this->referenceText->set($node, $source);
        $this->add($node, DjotInlineTip::Inert);
    }

    private function flush(DjotInlineFrame $frame): void
    {
        if ($frame->text !== '') {
            $frame->node->appendChild(new Text($frame->text));
            $frame->text = '';
        }
        $frame->escapes = [];
        $frame->wordFloor = 0;
    }

    private function open(DjotInlineMatch $match): void
    {
        $top = $this->top();
        $node = match ($match->event) {
            DjotInlineEvent::SpanOpen => new Span(),
            DjotInlineEvent::PairOpen => $match->delimiter?->container(),
            default => new Link(),
        };
        if ($node === null) {
            $this->addGlyph($match->delimiter === DjotDelimiter::SingleQuote ? "\u{2018}" : "\u{201C}", '');
            $top->setTip(DjotInlineTip::None);

            return;
        }
        // The label of an image ends as flat text.
        if (!$top->inImage && count($this->frames) > Tables::INLINE_DEPTH) {
            throw new ImportInputError(
                ImportFormat::Djot,
                ImportInputReason::TooDeep,
                'The input exceeds the nesting limits of a tree (C2-A-171)',
            );
        }
        $this->flush($top);
        $this->frames[] = new DjotInlineFrame(
            $node,
            $match->end + 1,
            $top->inLink || $match->event === DjotInlineEvent::LinkOpen,
            $top->inImage || $match->event === DjotInlineEvent::ImageOpen,
            $match->event === DjotInlineEvent::ImageOpen,
        );
    }

    private function close(DjotInlineMatch $match): void
    {
        if ($match->delimiter === DjotDelimiter::SingleQuote || $match->delimiter === DjotDelimiter::DoubleQuote) {
            $this->addGlyph($match->delimiter === DjotDelimiter::SingleQuote ? "\u{2019}" : "\u{201D}", '');

            return;
        }
        $node = $this->pop()->node;
        if ($node instanceof InlineNode) {
            $this->add($node);
        }
    }

    private function pop(): DjotInlineFrame
    {
        if (count($this->frames) < 2) {
            throw new LogicException('An inline closer has no opener.');
        }
        $frame = array_pop($this->frames);
        $this->flush($frame);

        return $frame;
    }

    private function closeLink(DjotInlineMatch $target, DjotInlineMatch $close): void
    {
        $frame = $this->pop();
        $link = $frame->node;
        if (!$link instanceof Link) {
            throw new LogicException('A link target has no link.');
        }
        $source = substr($this->text, $target->end + 1, $close->start - $target->end - 1);
        $label = substr($this->text, $frame->start, $target->start - 1 - $frame->start);
        $node = $link;
        $isDestination = $target->event === DjotInlineEvent::DestinationOpen;
        $text = $frame->isImage || ($source === '' && !$isDestination) ? $this->referenceText->of($link) : '';
        if ($frame->isImage) {
            $node = $this->image($link, $text);
            $this->blockParser->holdImageChildren($node, $link->getChildren());
            $this->parser->moveAttributeIds($link, $this->top()->node);
        }
        if ($isDestination) {
            $destination = str_replace(["\r", "\n"], '', self::unescape($source));
            $node instanceof Image ? $node->setSource($destination) : $node->setDestination($destination);
            $this->add($node);

            return;
        }
        $key = $source === '' ? $text : self::unescape($source);
        $key = DjotInlineParser::normalizeLabel($key);
        $node->setReferenceLabel($source === '' ? '' : $key);
        if ($source === '' && $node instanceof Link) {
            $this->blockParser->setCollapsedKey($node, Chars::fold($label));
        }
        $reference = new DjotInlineReference($node, $key, $frame->start - 1, $target->start - 1, $close->end + 1);
        $this->references[] = $reference;
        $this->add($node, reference: $reference);
    }

    /**
     * The image of a closed label.
     */
    private function image(Link $label, string $text): Image
    {
        $alt = $this->referenceText->of($label, true);
        $text = $text === $alt ? $alt : $text;
        $this->referenceText->releaseImages($label);
        if ($this->top()->inImage) {
            $image = new Image();
            $this->referenceText->setInner($image, $text, $alt);
        } else {
            $image = new Image('', $alt);
            $this->referenceText->set($image, $text);
        }

        return $image;
    }

    /**
     * A backslash before a line break goes with the break.
     */
    private static function unescape(string $source): string
    {
        return str_contains($source, '\\')
            ? preg_replace('/\\\\([!-\/:-@\[-`{-~ ]|[ \t]*\r?\n)/', '$1', $source) ?? $source : $source;
    }

    private function attach(DjotInlineFrame $top, DjotInlineMatch $match): void
    {
        $attributes = $match->group->attributes ?? [];
        if ($attributes === []) {
            if ($match->end === $match->start + 1) {
                $top->wordFloor = strlen($top->text);
            }

            return;
        }
        if (($attributes['id'] ?? '') !== '') {
            $this->parser->reserveId($top->node, $attributes['id']);
        }
        if ($top->tip === DjotInlineTip::Text && !$this->splitWord($top)) {
            return;
        }
        if ($top->tip !== DjotInlineTip::Node || $top->last === null) {
            return;
        }
        foreach ($attributes as $key => $value) {
            $earlier = $key === 'class' ? (string)$top->last->getAttribute('class') : '';
            $top->last->setAttribute($key, $earlier !== '' ? $earlier . ' ' . $value : $value);
        }
        if ($top->reference !== null) {
            $top->reference->end = $match->end + 1;
        }
    }

    /**
     * Puts the last word of the plain text into a span.
     */
    private function splitWord(DjotInlineFrame $frame): bool
    {
        $start = (new DjotWordAttributes($frame->text, $frame->escapes, $frame->inLink))->start();
        if ($start === null) {
            return false;
        }
        if ($frame->wordFloor < strlen($frame->text)) {
            $start = max($start, $frame->wordFloor);
        }
        $word = substr($frame->text, $start);
        $frame->text = substr($frame->text, 0, $start);
        $span = new Span();
        $span->appendChild(new Text($word));
        $this->add($span);

        return true;
    }
}
