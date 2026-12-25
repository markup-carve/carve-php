<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use function count;
use function is_string;
use function strlen;

/**
 * What the inline pass knows from the block pass (C2-I-001, C2-I-125): the keys of the link
 * definitions, the footnote labels and the abbreviation definitions of the whole document.
 *
 * Without a closer it makes the plain texts and line breaks of a content as builders.
 *
 * @internal
 * @implements \MarkupCarve\Carve\Inline\InlineLeaves<\MarkupCarve\Carve\Inline\InlineBuilder>
 */
final class InlineContext implements InlineLeaves
{
    /**
     * Folded link definition keys (C2-I-079).
     *
     * @var array<string, true>
     */
    public array $linkKeys = [];

    /**
     * The length of the longest link key, and how many keys it was taken from.
     */
    private int $longestLinkKey = 0;

    private int $measuredLinkKeys = 0;

    /**
     * Folded footnote definition keys.
     *
     * @var array<string, true>
     */
    public array $footnoteKeys = [];

    /**
     * Abbreviation key to expansion (C2-I-098).
     *
     * @var array<string, string>
     */
    public array $abbreviations = [];

    /**
     * Whether every content is that of a table cell, which reads an escaped pipe as a pipe (C2-B-224).
     */
    public bool $inCell = false;

    /**
     * Whether the inline pass read a snippet use (C2-I-128).
     */
    public bool $snippetUse = false;

    /**
     * Whether the inline pass read an abbreviation (C2-I-098).
     */
    public bool $abbreviation = false;

    /**
     * One blank node per kind for this parse. The inline pass clones them, which costs less than a constructor call
     * that derives the kind each node carries.
     *
     * @var array<string, \MarkupCarve\Carve\Inline\InlineBuilder>
     */
    public array $blanks = [];

    /**
     * The blank text node, cloned on the hottest path without a lookup.
     */
    public readonly InlineBuilder $textBlank;

    public function __construct()
    {
        $this->textBlank = new InlineBuilder(NodeType::Text, 'text');
    }

    public function node(NodeType $kind, int $start, int $end): InlineBuilder
    {
        $node = clone ($this->blanks[$kind->value] ??= new InlineBuilder($kind, $kind->value));
        $node->start = $start;
        $node->end = $end;

        return $node;
    }

    /**
     * The text of a one-span content that is a single run of plain text, starting at `$start`; null for any other
     * content, and always without abbreviations, which expand inside plain words.
     */
    public function plainRun(string $s, int $start, int $end): ?string
    {
        if ($this->abbreviations !== []) {
            return null;
        }
        $length = max(0, $end - $start);
        if (strcspn($s, InlineSyntax::SPECIALS, $start, $length) !== $length) {
            return null;
        }
        $value = substr($s, $start, $length);
        $last = $value === '' ? ' ' : $value[-1];
        if ($last === ' ' || $last === "\t") {
            $value = Content::trimEnd($value);
        }
        if ($value === '' || strcspn($value, Tables::SMART_TRIGGERS) === strlen($value) || !Finisher::replaces($value)) {
            return $value;
        }

        return null;
    }

    public function lineBreak(bool $hard, int $start, int $end): InlineBuilder
    {
        return $this->node($hard ? NodeType::HardBreak : NodeType::SoftBreak, $start, $end);
    }

    public function text(string $value, int $start, int $end): InlineBuilder
    {
        $node = clone $this->textBlank;
        $node->value = $value;
        $node->start = $start;
        $node->end = $end;

        return $node;
    }

    /**
     * Collects the definitions of the whole document before the inline pass (C2-B-088, C2-I-125).
     *
     * @param \MarkupCarve\Carve\Node $doc
     * @param string $s
     *
     * @return self
     */
    public static function collect(Node $doc, string $s): self
    {
        $ctx = new self();
        $stack = [$doc];
        while ($stack !== []) {
            $node = array_pop($stack);
            $key = $node->f['key'] ?? null;
            if (is_string($key)) {
                $ctx->define($node, Chars::fold($key));
            }
            foreach ($node->children ?? [] as $child) {
                if ($child->lines === null || $child->children !== null) {
                    $stack[] = $child;
                }
            }
        }

        return $ctx;
    }

    /**
     * Read definitions from closed readonly blocks before inline pairing begins.
     *
     * @internal
     */
    public static function collectTyped(Document $doc): self
    {
        $ctx = new self();
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof LinkReferenceDefinition) {
                $ctx->linkKeys[Chars::fold($node->key)] = true;
            } elseif ($node instanceof Footnote) {
                $ctx->footnoteKeys[Chars::fold($node->key)] = true;
            } elseif ($node instanceof AbbreviationDef) {
                $ctx->abbreviations[Chars::fold($node->key)] ??= $node->expansion;
            }
        }

        return $ctx;
    }

    /**
     * The link keys and abbreviations of an outer document in place of those the source defines itself.
     *
     * @param array<string, true> $linkKeys
     * @param array<string, string> $abbreviations
     *
     * @return void
     */
    public function scope(array $linkKeys, array $abbreviations): void
    {
        $this->linkKeys = [];
        $this->measuredLinkKeys = -1;
        foreach (array_keys($linkKeys) as $key) {
            $this->linkKeys[Chars::fold((string)$key)] = true;
        }
        $this->abbreviations = [];
        foreach ($abbreviations as $key => $expansion) {
            $this->abbreviations[Chars::fold((string)$key)] ??= $expansion;
        }
    }

    /**
     * Install a scope whose keys were folded when the document writer was prepared.
     *
     * @param array<string, true> $linkKeys
     * @param array<string, string> $abbreviations
     */
    public function scopeFolded(array $linkKeys, array $abbreviations): void
    {
        $this->linkKeys = $linkKeys;
        $this->measuredLinkKeys = -1;
        $this->abbreviations = $abbreviations;
    }

    /**
     * C2-I-074: what the scans of a content share about its `%%`, or null for one that holds none.
     */
    public function altImages(string $text): ?AltImages
    {
        return str_contains($text, '%%') ? new AltImages($text, $this->linkKeys !== []) : null;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param string $key
     *
     * @return void
     */
    private function define(Node $node, string $key): void
    {
        if ($node->kind === NodeType::LinkReferenceDefinition) {
            $this->linkKeys[$key] = true;
        } elseif ($node->kind === NodeType::Footnote) {
            $this->footnoteKeys[$key] = true;
        } elseif ($node->kind === NodeType::AbbreviationDef) {
            $expansion = $node->f['expansion'] ?? '';
            // C2-B-084: the first definition of a term counts.
            if (!isset($this->abbreviations[$key])) {
                $this->abbreviations[$key] = is_string($expansion) ? $expansion : '';
            }
        }
    }

    /**
     * Whether the text between two offsets may be a defined link key, by its length alone. Folding changes only white
     * space (C2-I-079), and an escaped pipe of a cell takes two bytes (C2-B-224).
     */
    public function mayHoldLinkKey(string $text, int $start, int $end): bool
    {
        if ($end - $start <= 64) {
            return $this->linkKeys !== [];
        }
        $count = count($this->linkKeys);
        if ($count !== $this->measuredLinkKeys) {
            $this->measuredLinkKeys = $count;
            $lengths = array_map(static fn (int|string $key): int => strlen((string)$key), array_keys($this->linkKeys));
            $this->longestLinkKey = max([0, ...$lengths]);
        }
        $most = 2 * $this->longestLinkKey;
        $length = 2 * $most + 64;
        if ($end - $start <= $length) {
            return true;
        }
        $blanks = substr_count($text, ' ', $start, $length) + substr_count($text, "\n", $start, $length)
            + substr_count($text, "\t", $start, $length);

        return $length - $blanks <= $most;
    }
}
