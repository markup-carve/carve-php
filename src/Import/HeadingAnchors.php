<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Resolve\GfmAnchors;

/**
 * The Carve id of each heading by the anchor GitHub gives it (carve#8811). The tags of a raw HTML heading may lie in
 * several nodes; it has no Carve id and still takes its number.
 *
 * @internal
 */
final class HeadingAnchors
{
    /**
     * The texts and ids of the headings of the body, in the order GitHub numbers them.
     *
     * @var list<array{text: string, id: string|null}>
     */
    private array $body = [];

    /**
     * The headings of each note by its key.
     *
     * @var array<string, list<array{text: string, id: string|null}>>
     */
    private array $notes = [];

    /**
     * The number of each note by its key.
     *
     * @var array<string, int>
     */
    private array $numbers = [];

    /**
     * The key of the note that is read.
     */
    private ?string $note = null;

    /**
     * Whether a note refers to another: the tree no longer says where GitHub counts that one.
     */
    private bool $chained = false;

    /**
     * The text of the open heading so far, or null outside a heading.
     */
    private ?string $text = null;

    private ?string $id = null;

    private int $heading = 0;

    private readonly NodeWalker $walker;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $document The imported document, its note references numbered.
     * @param array<string|null> $generated The generated id of each heading in tree order, where the nodes do not hold it.
     */
    public function __construct(private readonly Document $document, private readonly array $generated = [])
    {
        $this->walker = new NodeWalker($document);
    }

    /**
     * @return array<string, string>
     */
    public function ids(): array
    {
        $this->read($this->document->children);
        $this->close();
        $anchors = new GfmAnchors();
        $ids = $composed = [];
        foreach ($this->headings() as ['text' => $text, 'id' => $id]) {
            $anchor = $anchors->next($anchors->of($text));
            if ($anchor !== '' && $id !== null && $id !== '') {
                $ids[$anchor] = $id;
                // An anchor may compose only once its punctuation is gone, and then equals that of another heading.
                $composed[$anchors->normal($anchor)] ??= $id;
            }
        }

        return $ids + $composed;
    }

    /**
     * GitHub writes the notes behind the body, in the order of their first use.
     *
     * @return list<array{text: string, id: string|null}>
     */
    private function headings(): array
    {
        $headings = $this->body;
        if ($this->notes !== [] && !$this->chained) {
            asort($this->numbers);
            foreach (array_keys($this->numbers) as $key) {
                array_push($headings, ...$this->notes[$key] ?? []);
            }
        }

        return $headings;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function read(array $nodes): void
    {
        foreach ($nodes as $node) {
            match (true) {
                $node instanceof Text => $this->add($node->value),
                $node instanceof Heading => $this->heading($node),
                $node instanceof RawBlock, $node instanceof RawInline => $this->raw($node),
                $node instanceof Footnote => $this->note($node),
                $node instanceof FootnoteRef => $this->reference($node),
                $node instanceof Image, $node instanceof SoftBreak, $node instanceof HardBreak,
                $node instanceof InlineFootnote => null,
                $node instanceof Paragraph, $node instanceof Link, $node instanceof Emphasis,
                $node instanceof Strong => $this->read($node->children),
                $node instanceof Node => $this->other($node),
                default => null,
            };
        }
    }

    private function other(Node $node): void
    {
        $children = $this->walker->children($node);
        if ($children !== []) {
            $this->read($children);
        } elseif ($this->text !== null) {
            $this->add($this->ownText($node));
        }
    }

    private function ownText(Node $node): string
    {
        return match (true) {
            $node instanceof Code, $node instanceof CodeBlock, $node instanceof Math,
            $node instanceof LiteralInline => $node->value,
            $node instanceof Symbol, $node instanceof Tag => $node->name,
            $node instanceof Mention => $node->target,
            $node instanceof Abbreviation => $node->key,
            $node instanceof Autolink => $node->text ?? $node->href,
            default => '',
        };
    }

    private function add(string $text): void
    {
        if ($this->text !== null) {
            $this->text .= $text;
        }
    }

    private function heading(Heading $node): void
    {
        $generated = $this->generated[$this->heading++] ?? $node->generatedId;
        $this->open($node->attrs->id ?? $generated);
        $this->read($node->children);
        $this->close();
    }

    private function open(?string $id): void
    {
        $this->close();
        $this->text = '';
        $this->id = $id;
    }

    private function close(): void
    {
        if ($this->text === null) {
            return;
        }
        $heading = ['text' => $this->text, 'id' => $this->id];
        if ($this->note === null) {
            $this->body[] = $heading;
        } else {
            $this->notes[$this->note][] = $heading;
        }
        $this->text = null;
    }

    /**
     * A note is read on its own: a heading that is open around it goes on behind it.
     */
    private function note(Footnote $node): void
    {
        [$note, $text, $id] = [$this->note, $this->text, $this->id];
        [$this->note, $this->text] = [$node->key, null];
        $this->read($node->children);
        $this->close();
        [$this->note, $this->text, $this->id] = [$note, $text, $id];
    }

    private function reference(FootnoteRef $node): void
    {
        $this->chained = $this->chained || $this->note !== null;
        if ($node->number !== null) {
            $this->numbers[$node->key] = $node->number;
        }
    }

    /**
     * A scan without a tree, so neither the depth of the HTML nor a heading split over nodes matters.
     */
    private function raw(RawBlock|RawInline $node): void
    {
        if ($node->format !== 'html') {
            return;
        }
        $html = $node->value;
        if ($this->text === null && preg_match('/<h[1-6]/i', $html) !== 1) {
            return;
        }
        $at = 0;
        while (($tag = strpos($html, '<', $at)) !== false) {
            $this->html(substr($html, $at, $tag - $at));
            $at = $this->markupEnd($html, $tag);
            if ($at === null) {
                return;
            }
            if (preg_match('~\G<(/?)h[1-6][\t\n\f\r />]~i', $html, $match, 0, $tag) === 1) {
                $match[1] === '' ? $this->open(null) : $this->close();
            }
        }
        $this->html(substr($html, $at));
    }

    private function html(string $text): void
    {
        if ($this->text !== null) {
            // PHP leaves a reference to a control character as written, and its digits would enter the anchor.
            $text = preg_replace('/&#(?:0*(?:[12]?\d|3[01]|12[7-9]|1[345]\d)|x0*(?:[01]?[\da-f]|7f|[89][\da-f]));/i', '', $text) ?? $text;
            $this->text .= html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }

    /**
     * The offset behind the comment or tag at the `<` at `$start`, or behind a `<` that is text; null where the markup
     * never ends.
     */
    private function markupEnd(string $html, int $start): ?int
    {
        if (substr_compare($html, '<!--', $start, 4) === 0) {
            $end = strpos($html, '-->', $start + 4);

            return $end === false ? null : $end + 3;
        }
        if (preg_match('~\G<[a-z/]~i', $html, $match, 0, $start) !== 1) {
            return $start + 1;
        }
        $at = $start;
        while (true) {
            $at += strcspn($html, '>"\'', $at);
            $char = $html[$at] ?? '';
            if ($char === '>') {
                return $at + 1;
            }
            $close = $char === '' ? false : strpos($html, $char, $at + 1);
            if ($close === false) {
                return null;
            }
            $at = $close + 1;
        }
    }
}
