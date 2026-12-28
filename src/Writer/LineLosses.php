<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * The losses of a tree that its line ends cause: a text with one or with a blank behind one, a break that makes a blank line,
 * the fields of a break, and each inline node that a blank line ends. A write that names only the
 * paragraph or the document for them leaves the place open (C2-W-117).
 *
 * @internal
 */
final class LineLosses
{
    /**
     * @var array<string, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>>
     */
    private array $losses = [];

    private readonly NodeRead $read;

    private readonly BlankLineNodes $blank;

    private readonly LossEntry $entries;

    public function __construct()
    {
        $this->read = new NodeRead();
        $this->blank = new BlankLineNodes();
        $this->entries = new LossEntry();
    }

    /**
     * @return array<string, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>> The reports for each node by its path.
     */
    public function in(Document $tree): array
    {
        $this->losses = [];
        $this->block($tree, '');

        return $this->losses;
    }

    private function block(Node $node, string $path): void
    {
        if ($node instanceof Paragraph || $node instanceof Heading) {
            $this->inlines($this->read->childList($node), "$path/children");

            return;
        }
        // An include is written as its path, and an extension can stand as its source.
        if ($node instanceof IncludeNode || $node instanceof BlockExtension) {
            return;
        }
        foreach ($this->read->walkedValues($node) as $field => $value) {
            foreach (is_array($value) ? $value : ['' => $value] as $index => $child) {
                if ($child instanceof Node) {
                    $this->block($child, $path . '/' . $field . ($index === '' ? '' : '/' . $index));
                }
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     *
     * @return bool Whether one of them ends the paragraph.
     */
    private function inlines(array $nodes, string $path): bool
    {
        $isSplit = false;
        $before = null;
        foreach ($nodes as $index => $node) {
            $isSplit = $this->inline($node, $before, "$path/$index") || $isSplit;
            $before = $node;
        }

        return $isSplit;
    }

    private function isBlankLine(Node $node, ?Node $before): bool
    {
        if (!$before instanceof SoftBreak && !$before instanceof HardBreak) {
            return false;
        }

        return $node instanceof SoftBreak || ($node instanceof Text && preg_match('/^[ \t]*+\r?\n/', $node->value) === 1);
    }

    /**
     * A break has no attribute block (C2-I-036).
     */
    private function breakFields(Node $break, string $path): void
    {
        foreach ($this->read->setFields($break, UnhostedFields::TEXT_FIELDS) as $field) {
            $this->losses[$path][] = $this->entries->field($break, $path, $field);
        }
    }

    /**
     * Whether `$text` is content behind a blank at the start of a line, which the reader drops.
     */
    private function isIndented(Text $text, ?Node $before): bool
    {
        $isLineStart = $before instanceof SoftBreak || $before instanceof HardBreak
            || ($before instanceof Text && str_ends_with(rtrim($before->value, " \t"), "\n"));

        return $isLineStart && preg_match('/^[ \t]++[^ \t]/', $text->value) === 1
            && !$this->read->hasAny($text, LineEndBlanks::KEEPING_FIELDS);
    }

    private function inline(Node $node, ?Node $before, string $path): bool
    {
        if ($node instanceof Text) {
            if (str_contains($node->value, "\n") || $this->isIndented($node, $before)) {
                $this->losses[$path] = [$this->entries->field($node, $path, 'value')];
            }

            return $this->blank->holdsBlankLine($node) || $this->isBlankLine($node, $before);
        }
        // An extension with a source is written as that, not by its content.
        if ($node instanceof InlineExtension && $node->source !== null) {
            return false;
        }
        $isSplit = $this->isBlankLine($node, $before) || $this->blank->holdsBlankLine($node)
            || $this->inlines($this->read->childList($node), "$path/children");
        if ($isSplit) {
            $this->losses[$path] = [$this->entries->node($node, $path)];
        } elseif ($node instanceof SoftBreak || $node instanceof HardBreak) {
            $this->breakFields($node, $path);
        }

        return $isSplit;
    }
}
