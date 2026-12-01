<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Footnote;
use Djot\Node\Block\Heading;
use Djot\Node\Document;
use Djot\Node\Inline\Code;
use Djot\Node\Inline\EscapedText;
use Djot\Node\Inline\FootnoteRef;
use Djot\Node\Inline\HardBreak;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Math;
use Djot\Node\Inline\RawInline;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use WeakMap;

/**
 * carve#7053: a heading in a note keeps the id djot.js 0.3.2 gives it. djot.js numbers heading ids in source order,
 * notes where they are defined; Carve generates note heading ids after the body's (C2-H-025).
 */
final class DjotNoteHeadingIds
{
    /**
     * djot.js `getUniqueIdentifier`: these characters and JavaScript `\s` separate words.
     *
     * @var string
     */
    private const SEPARATORS = '/[\]\[~!@#$%^&*(){}`,.<>\\\\|=+\/?' . DjotHtmlRenderer::JS_SPACE . ']+/u';

    /**
     * The library bakes smart punctuation into text; djot.js reads the source of a dash or ellipsis, nothing of a quote
     * pair and `'` of a lone closing single quote. Typographic characters authored as such read the same way.
     *
     * @var array<string, string>
     */
    private const SMART = [
        "\u{201C}" => '',
        "\u{201D}" => '',
        "\u{2013}" => '--',
        "\u{2014}" => '---',
        "\u{2026}" => '...',
    ];

    /**
     * @var array<string, true>
     */
    private array $identifiers = [];

    /**
     * @var array<string, int> The first suffix of each stem not tried yet.
     */
    private array $suffixes = [];

    private int $openSingles = 0;

    /**
     * @param \WeakMap<\Djot\Node\Node, array<array{0: int, 1: \Djot\Node\Block\Footnote, 2: int}>> $notes Each note by the container
     *   it is defined in and the number of blocks before it.
     * @param \WeakMap<\Djot\Node\Node, array<string>> $inlineIds
     */
    private function __construct(private WeakMap $notes, private WeakMap $inlineIds)
    {
    }

    /**
     * @param \Djot\Node\Document $document
     * @param \WeakMap<\Djot\Node\Node, array<array{0: int, 1: \Djot\Node\Block\Footnote, 2: int}>> $notes
     * @param \WeakMap<\Djot\Node\Node, array<string>> $inlineIds The ids of the inline attribute sets read in each container.
     */
    public static function apply(Document $document, WeakMap $notes, WeakMap $inlineIds): void
    {
        if (count($notes) === 0) {
            return;
        }
        (new self($notes, $inlineIds))->visit($document, false);
    }

    private function visit(Node $node, bool $inNote): void
    {
        $id = $node->getAttribute('id');
        if (is_string($id) && $id !== '') {
            $this->identifiers[$id] = true;
        }
        foreach ($this->inlineIds[$node] ?? [] as $inlineId) {
            $this->identifiers[$inlineId] = true;
        }
        $placed = $this->notes[$node] ?? [];
        $at = 0;
        foreach ($node->getChildren() as $index => $child) {
            if ($node instanceof Document && $child instanceof Footnote) {
                break;
            }
            $at = $this->visitNotes($placed, $at, $index);
            $this->visit($child, $inNote);
        }
        $this->visitNotes($placed, $at, PHP_INT_MAX);
        if ($node instanceof Heading && !is_string($id)) {
            $this->openSingles = 0;
            $unique = $this->unique($this->text($node));
            if ($inNote) {
                $node->setAttribute('id', $unique);
            }
        }
    }

    /**
     * @param array<array{0: int, 1: \Djot\Node\Block\Footnote, 2: int}> $placed
     * @param int $at The first note not visited yet.
     * @param int $before Visits the notes defined before this many blocks.
     */
    private function visitNotes(array $placed, int $at, int $before): int
    {
        while (isset($placed[$at]) && $placed[$at][0] <= $before) {
            $this->visit($placed[$at][1], true);
            $at++;
        }

        return $at;
    }

    private function unique(string $text): string
    {
        $base = str_replace(' ', '-', trim(preg_replace(self::SEPARATORS, ' ', $text) ?? $text, ' '));
        $ident = $base;
        if ($ident === '' || isset($this->identifiers[$ident])) {
            // Identifiers are never released, so the search for a free suffix resumes where it stopped.
            $stem = $base === '' ? 's' : $base;
            $i = $this->suffixes[$stem] ?? 1;
            while (isset($this->identifiers[$stem . '-' . $i])) {
                $i++;
            }
            $this->suffixes[$stem] = $i + 1;
            $ident = $stem . '-' . $i;
        }
        $this->identifiers[$ident] = true;

        return $ident;
    }

    private function singleQuotes(string $text): string
    {
        return preg_replace_callback('/[\x{2018}\x{2019}]/u', function (array $quote): string {
            if ($quote[0] === "\u{2018}") {
                $this->openSingles++;

                return '';
            }
            if ($this->openSingles > 0) {
                $this->openSingles--;

                return '';
            }

            return "'";
        }, $text) ?? $text;
    }

    /**
     * djot.js `getStringContent`.
     */
    private function text(Node $node): string
    {
        $text = match (true) {
            $node instanceof Text => $this->singleQuotes(strtr($node->getContent(), self::SMART)),
            $node instanceof EscapedText => $node->getContent(),
            $node instanceof Code, $node instanceof Math, $node instanceof RawInline => $node->getContent(),
            $node instanceof FootnoteRef => $node->getLabel(),
            $node instanceof SoftBreak, $node instanceof HardBreak => "\n",
            $node instanceof Image => $node->getAlt(),
            default => null,
        };
        if ($text !== null) {
            return $text;
        }
        $out = '';
        foreach ($node->getChildren() as $child) {
            $out .= $this->text($child);
        }

        return $out;
    }
}
