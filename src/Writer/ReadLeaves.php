<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * The leaves of a read-back in source order, read once from front to back.
 *
 * @internal
 */
final class ReadLeaves
{
    /**
     * Inline nodes whose spelling is not that of their children.
     *
     * @var list<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const ATOMS = [
        NodeType::CitationGroup, NodeType::CriticComment, NodeType::InlineExtension, NodeType::IncludeNode,
        NodeType::Abbreviation, NodeType::Image,
    ];

    /**
     * @var int
     */
    private const TEXT = 0;

    /**
     * @var int
     */
    private const COMMENT = 1;

    /**
     * @var int
     */
    private const BREAK = 2;

    /**
     * @var int
     */
    private const ATOM = 3;

    /**
     * @var int
     */
    private const EDGE = 4;

    /**
     * The edge at the start of an inline node, the last kind.
     *
     * @var int
     */
    private const OPEN = 5;

    /**
     * The bytes behind the cursor searched for another place of a text, so that a long leaf is not read once per text.
     *
     * @var int
     */
    private const WINDOW = 4096;

    /**
     * @var list<array{int, string}>
     */
    private array $leaves = [];

    private int $leaf = 0;

    private int $offset = 0;

    /**
     * False once a search has found no comment behind the cursor.
     */
    private bool $commentsAhead = true;

    /**
     * False once a search has not found its text, so that many absent texts are not each searched for to the end.
     */
    private bool $textsAhead = true;

    /**
     * Whether the cursor stands where the last supplied leaf ended. Otherwise the next leaf is searched for.
     */
    public bool $exact = true;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    public function __construct(private readonly NodeRead $read, array $nodes)
    {
        $this->collect($nodes);
    }

    /**
     * Whether the node has a spelling of its own. That of an extension with a plain name is its children in brackets.
     */
    public function isAtom(Node $node): bool
    {
        if (!in_array($node->type(), self::ATOMS, true)) {
            return $this->read->childList($node) === [];
        }

        return !$node instanceof InlineExtension || str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR)
            || $this->read->childList($node) === [];
    }

    /**
     * Moves behind the next occurrence of `$core`, the trimmed `$line`.
     *
     * @return string|null The text before it in the same leaf, null where it is absent.
     */
    public function text(string $core, string $line): ?string
    {
        if (!$this->exact && !$this->textsAhead) {
            return null;
        }
        if ($this->exact) {
            $this->skipBlanks();
        } else {
            $this->skipToUnchanged($core, $line);
        }
        for ($at = $this->leaf; isset($this->leaves[$at]); $at++) {
            [$kind, $value] = $this->leaves[$at];
            $from = $at === $this->leaf ? $this->offset : 0;
            $found = $kind === self::TEXT ? strpos($value, $core, $from) : false;
            if ($found !== false && !$this->exact) {
                $found = $this->unchanged($value, $from, $core, $line) ?? $found;
            }
            if ($found !== false && (!$this->exact || strspn($value, " \t\r", $from) >= $found - $from)) {
                $this->leaf = $at;
                $this->offset = $found + strlen($core);
                // A second occurrence can be the text, and this one the spelling of a lost node.
                $this->exact = $this->exact || !str_contains(substr($value, $this->offset, self::WINDOW), $core);

                return substr($value, $from, $found - $from);
            }
            if ($this->exact) {
                break;
            }
        }

        $this->textsAhead = $this->textsAhead && $this->exact;

        return null;
    }

    /**
     * Moves to the leaf of the line that holds the text with its blanks, if there is one.
     */
    private function skipToUnchanged(string $core, string $line): void
    {
        foreach ([$line, substr($line, 0, (int)strpos($line, $core) + strlen($core))] as $spelled) {
            for ($at = $this->leaf; ($this->leaves[$at][0] ?? self::BREAK) !== self::BREAK; $at++) {
                [$kind, $value] = $this->leaves[$at];
                $from = $at === $this->leaf ? $this->offset : 0;
                if ($kind === self::TEXT && str_contains(substr($value, $from, self::WINDOW + strlen($spelled)), $spelled)) {
                    $this->leaf = $at;
                    $this->offset = $from;

                    return;
                }
            }
        }
    }

    /**
     * The place of `$core` where the text at an unknown place holds it with its blanks. The spelling of a lost node
     * before it can hold the same characters.
     */
    private function unchanged(string $value, int $from, string $core, string $line): ?int
    {
        $lead = (int)strpos($line, $core);
        foreach ([$line, substr($line, 0, $lead + strlen($core))] as $spelled) {
            $at = strpos(substr($value, $from, self::WINDOW + strlen($spelled)), $spelled);
            if ($at !== false) {
                return $from + $at + $lead;
            }
        }

        return null;
    }

    /**
     * The byte ranges of `$blanks`, text of only blanks, that the text at the cursor lacks. The cursor moves behind it.
     *
     * @return list<array{int, int}>
     */
    public function blanks(string $blanks): array
    {
        while ($this->atEnd()) {
            // The text in the next inline node is not that before it.
            if (($this->leaves[$this->leaf][0] ?? null) === self::OPEN) {
                return [[0, strlen($blanks)]];
            }
            $this->next();
        }
        $shared = $this->shared($blanks);
        if ($shared > 0) {
            return [[$shared, strlen($blanks)]];
        }
        // The start of a line drops its first blanks alone.
        $lead = strspn($blanks, " \t");

        return [[0, $lead], [$lead + $this->shared(substr($blanks, $lead)), strlen($blanks)]];
    }

    /**
     * The bytes `$text` shares with the text at the cursor, which moves behind them.
     */
    public function shared(string $text): int
    {
        [$kind, $value] = $this->leaves[$this->leaf] ?? [self::EDGE, ''];
        if ($kind !== self::TEXT) {
            return 0;
        }
        $rest = substr($value, $this->offset, strlen($text));
        $shared = strspn($rest ^ $text, "\0");
        $this->offset += $shared;

        return $shared;
    }

    /**
     * The value of the next comment, null where the cursor meets something else first.
     */
    public function comment(): ?string
    {
        if ($this->exact) {
            $this->skipBlanks();
        }
        for ($at = $this->leaf; $this->commentsAhead && isset($this->leaves[$at]); $at++) {
            if ($this->leaves[$at][0] === self::COMMENT) {
                $this->leaf = $at;
                $this->next();
                $this->exact = true;

                return $this->leaves[$at][1];
            }
            if ($this->exact) {
                break;
            }
        }
        $this->commentsAhead = $this->commentsAhead && $this->exact;
        $this->exact = false;

        return null;
    }

    /**
     * Moves into the inline node at the cursor.
     */
    public function enter(): void
    {
        while ($this->exact && $this->atEnd()) {
            $open = ($this->leaves[$this->leaf][0] ?? null) === self::OPEN;
            $this->next();
            if ($open) {
                return;
            }
        }
    }

    public function lineBreak(): void
    {
        $this->skipEnd();
        if (($this->leaves[$this->leaf][0] ?? null) === self::BREAK) {
            $this->next();
        }
    }

    /**
     * Moves behind the leaf of `$type` at the cursor. Where another one stands there the place is unknown.
     */
    public function atom(NodeType $type): void
    {
        if (!$this->exact) {
            return;
        }
        $this->skipEnd();
        $this->exact = ($this->leaves[$this->leaf] ?? null) === [self::ATOM, $type->value];
        if ($this->exact) {
            $this->next();
        }
    }

    /**
     * Moves past the edges behind the text the cursor has read to its end.
     */
    private function skipEnd(): void
    {
        while (isset($this->leaves[$this->leaf])) {
            [$kind, $value] = $this->leaves[$this->leaf];
            $blank = $kind === self::TEXT && strspn($value, " \t", $this->offset) === strlen($value) - $this->offset;
            if (!$blank && $kind < self::EDGE) {
                return;
            }
            $this->next();
        }
    }

    /**
     * Moves to the next leaf that holds content.
     */
    private function skipBlanks(): void
    {
        while (isset($this->leaves[$this->leaf])) {
            [$kind, $value] = $this->leaves[$this->leaf];
            $blank = $kind === self::TEXT && strspn($value, " \t", $this->offset) === strlen($value) - $this->offset;
            if (!$blank && $kind < self::EDGE && $kind !== self::BREAK) {
                return;
            }
            $this->next();
        }
    }

    /**
     * Whether the cursor stands at an edge or behind the text of its leaf.
     */
    private function atEnd(): bool
    {
        [$kind, $value] = $this->leaves[$this->leaf] ?? [self::BREAK, ''];

        return $kind >= self::EDGE || ($kind === self::TEXT && $this->offset === strlen($value));
    }

    private function next(): void
    {
        $this->leaf++;
        $this->offset = 0;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function collect(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Text) {
                $this->leaves[] = [self::TEXT, $node->value];
            } elseif ($node instanceof Comment) {
                $this->leaves[] = [self::COMMENT, $node->value];
            } elseif ($node instanceof SoftBreak || $node instanceof HardBreak) {
                $this->leaves[] = [self::BREAK, ''];
            } else {
                $this->collectInside($node);
            }
        }
    }

    private function collectInside(Node $node): void
    {
        $inline = in_array($node->type(), NodeType::INLINE, true);
        $edge = [$inline ? self::EDGE : self::BREAK, ''];
        $open = [$inline ? self::OPEN : self::BREAK, ''];
        if ($node instanceof Ruby) {
            foreach ($node->pairs as $pair) {
                $this->leaves[] = $open;
                $this->collect($this->read->nodes($pair, 'base') ?? []);
                $this->leaves[] = $open;
                $this->collect($this->read->nodes($pair, 'annotation') ?? []);
            }
            $this->leaves[] = $edge;

            return;
        }
        $children = $this->read->childList($node);
        if ($this->isAtom($node)) {
            $this->leaves[] = [self::ATOM, $node->type()->value];

            return;
        }
        if ($inline || $this->leaves !== []) {
            $this->leaves[] = $open;
        }
        $this->collect($children);
        $this->leaves[] = $edge;
    }
}
