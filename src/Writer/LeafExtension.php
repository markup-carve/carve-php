<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Node;

/**
 * C2-B-238, C2-W-160: a leaf extension written on one line, `::name[label]` and its glued attribute blocks.
 *
 * @internal
 */
final class LeafExtension
{
    // A character no spelling holds, which marks where the children of a node stand in its spelling.
    /**
     * @var string
     */
    private const HOLE = "\u{E000}";

    /**
     * @var array<array{0: string|null, 1: int}> Open label brackets: the text path, or null where no backslash can go.
     */
    private array $open = [];

    /**
     * @var array<array{0: string|null, 1: int}>
     */
    private array $unpaired = [];

    /**
     * @param \MarkupCarve\Carve\Writer\State $w
     * @param \MarkupCarve\Carve\Writer\Inline $inline
     * @param \Closure(array<int, \MarkupCarve\Carve\Ast\Node>): \MarkupCarve\Carve\Writer\Context $context
     */
    public function __construct(private State $w, private Inline $inline, private Closure $context)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string The line without its prefix.
     */
    public function line(AstNode $node, string $path): string
    {
        $name = $this->w->read->str($node, 'name');
        $children = $this->w->read->childList($node);
        $at = $path . '/children';
        $this->escapeLabelBackticks($children, $at);
        $this->escapeUnpaired($children, $at);
        $label = $this->label($children, $at);
        // Another escape rule can take one bracket of a pair, as in `[a](b)`; then every text bracket takes one.
        if (!self::closes($name, $label)) {
            $this->escapeTextBrackets($children, $at);
            $label = $this->label($children, $at);
        }
        if (str_contains($label, "\n")) {
            $this->w->lose($path, 'leaf_extension', 'field-unspellable', false);
        }

        return Shape::TERM . $name . Atom::OPEN . $label . Atom::CLOSE . BraceBlock::of($node);
    }

    /**
     * The backticks that end a text before a code or raw span stay text while the label is scanned for its closing
     * bracket (carve-js `escapeLabelBackticks`, carve-js#6076).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     */
    private function escapeLabelBackticks(array $nodes, string $path): void
    {
        $read = $this->w->read;
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            if ($read->children($node) !== null) {
                $this->escapeLabelBackticks($read->childList($node), $here . '/children');
            }
            $next = $nodes[$at + 1] ?? null;
            if (!$read->is($node, NodeType::Text) || !$read->isAny($next, Position::RUN_START_KINDS)) {
                continue;
            }
            $value = $read->str($node, 'value');
            $end = strlen($value);
            for ($offset = $end - 1; $offset >= 0 && $value[$offset] === Atom::TICK; $offset--) {
                $this->w->labelEscapes[$here][$offset] = true;
            }
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     *
     * @return string
     */
    private function label(array $children, string $path): string
    {
        $context = ($this->context)($children);
        // C2-W-080: the bare line ending of a hard-break block is no spelling in a label.
        $context->bareBreaks = false;
        $label = $this->inline->content($children, $path, $context, Atom::CLOSE_CODE);
        // C2-I-102, C2-W-160: no line ending stands behind a hard break that ends the label.
        if (end($children) instanceof HardBreak && str_ends_with($label, "\\\n")) {
            $label = substr($label, 0, -1) . ' ';
        }

        return $label . $this->w->closerGap($label);
    }

    private static function closes(string $name, string $label): bool
    {
        $line = Shape::TERM . $name . Atom::OPEN . $label . Atom::CLOSE;

        return (LineShapes::leafExtension($line, 0, strlen($line))['labelEnd'] ?? -1) === strlen($line) - 1;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     *
     * @return void
     */
    private function escapeTextBrackets(array $nodes, string $path): void
    {
        $read = $this->w->read;
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            if ($node instanceof ReadonlyText) {
                $value = $read->str($node, 'value');
                $n = strlen($value);
                $brackets = Atom::OPEN . Atom::CLOSE;
                for ($i = strcspn($value, $brackets); $i < $n; $i += 1 + strcspn($value, $brackets, $i + 1)) {
                    $this->w->labelEscapes[$here][$i] = true;
                }
            } elseif ($read->children($node) !== null) {
                $this->escapeTextBrackets($read->childList($node), $here . '/children');
            }
        }
    }

    /**
     * C2-B-238: the line's label is found by raw bracket counting, also of the brackets inside a code span or a
     * destination, which take no backslash. A text bracket that would close the label early, or stay open at its end,
     * takes one.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     *
     * @return void
     */
    private function escapeUnpaired(array $children, string $path): void
    {
        $this->open = [];
        $this->unpaired = [];
        $mark = $this->w->markLosses();
        $plan = $this->w->plan;
        $this->w->plan = null;
        $state = $this->w->text->writeState();
        try {
            $this->w->labelProbe = [];
            $this->label($children, $path);
            $escaped = $this->w->labelProbe;
            $this->w->labelProbe = null;
            $this->visit($children, $path, $escaped);
        } finally {
            $this->w->labelProbe = null;
            $this->w->text->restoreWriteState($state);
            $this->w->plan = $plan;
            $this->w->rollBackLosses($mark);
        }
        foreach ([...$this->unpaired, ...$this->open] as [$text, $at]) {
            if ($text !== null) {
                $this->w->labelEscapes[$text][$at] = true;
            }
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param array<string, array<int, bool>> $escaped The escapes the writer places anyway, by text path.
     *
     * @return void
     */
    private function visit(array $nodes, string $path, array $escaped): void
    {
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            $type = $this->w->read->kind($node);
            if ($type === NodeType::Text) {
                $this->textBrackets($this->w->read->str($node, 'value'), $here, $escaped[$here] ?? []);
            } elseif ($type !== null && isset(Node::INLINE_PARENTS[$type->value]) && $this->w->read->children($node) !== null) {
                $spelling = $this->label([$this->w->read->withChildren($node, [$this->w->read->text(self::HOLE)])], $here);
                [$before, $after] = explode(self::HOLE, $spelling, 2) + ['', ''];
                $this->spelled($before);
                $this->visit($this->w->read->childList($node), $here . '/children', $escaped);
                $this->spelled($after);
            } else {
                $this->spelled($this->label([$node], $here));
            }
        }
    }

    /**
     * The offsets of `$value` that `$written` spells with a backslash; escaping adds only backslashes.
     *
     * @param string $value
     * @param string $written
     *
     * @return array<int, true>
     */
    public static function escapedOffsets(string $value, string $written): array
    {
        $escaped = [];
        $n = strlen($value);
        for ($i = 0, $j = 0; $i < $n; $i++, $j++) {
            if (($written[$j] ?? '') === Atom::ESCAPE && ($written[$j + 1] ?? '') === $value[$i]) {
                $escaped[$i] = true;
                $j++;
            }
        }

        return $escaped;
    }

    /**
     * @param string $value
     * @param string $path
     * @param array<int, bool> $escaped
     *
     * @return void
     */
    private function textBrackets(string $value, string $path, array $escaped): void
    {
        $n = strlen($value);
        $brackets = Atom::OPEN . Atom::CLOSE;
        for ($at = strcspn($value, $brackets); $at < $n; $at += 1 + strcspn($value, $brackets, $at + 1)) {
            if ($escaped[$at] ?? false) {
                continue;
            }
            $this->bracket($value[$at], $path, $at);
        }
    }

    private function spelled(string $text): void
    {
        $n = strlen($text);
        for ($at = 0; $at < $n; $at++) {
            $char = $text[$at];
            if ($char === Atom::ESCAPE) {
                $at++;
            } elseif ($char === Atom::OPEN || $char === Atom::CLOSE) {
                $this->bracket($char, null, $at);
            }
        }
    }

    private function bracket(string $char, ?string $path, int $at): void
    {
        if ($char === Atom::OPEN) {
            $this->open[] = [$path, $at];
        } elseif (array_pop($this->open) === null) {
            $this->unpaired[] = [$path, $at];
        }
    }
}
