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

/**
 * C2-I-024: where the source of an inline node ends a line, and with it an open line comment.
 *
 * @internal
 */
final readonly class InlineLineEnds
{
    /**
     * @var list<string>
     */
    private const KEPT_LINE_FEEDS = ['value', 'alt', 'href', 'src'];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, bool> $lost The loss paths and their ancestors, true for a lost node.
     */
    public function __construct(private NodeRead $read, private array $lost)
    {
    }

    /**
     * C2-I-024: whether a line comment takes the closer of the node, null where its content has no line comment or break.
     */
    public function inComment(Node $node, string $path, bool $inCell): ?bool
    {
        foreach (array_reverse($this->written($node, $path), true) as $at => $child) {
            $ends = match (true) {
                $child instanceof Comment && $this->read->string($child, 'form') === 'line' => true,
                $child instanceof SoftBreak, $child instanceof HardBreak, $this->hasLineFeed($child) => $inCell ? null : false,
                $child instanceof Text => null,
                default => $this->inComment($child, $path . $at, $inCell),
            };
            if ($ends !== null) {
                return $ends;
            }
        }

        return null;
    }

    /**
     * Whether a field of the node is written with a line feed. In a tooltip and an attribute it becomes a blank.
     */
    public function hasLineFeed(Node $node): bool
    {
        foreach (self::KEPT_LINE_FEEDS as $field) {
            if (str_contains($this->read->string($node, $field) ?? '', "\n")) {
                return true;
            }
        }

        return $node instanceof InlineExtension && str_contains($this->read->inlineSourceText($node) ?? '', "\n");
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Ast\Node> What is written inside the node, by its path below it.
     */
    private function written(Node $node, string $path): array
    {
        $slots = ['/children/' => $this->read->childList($node)];
        if ($node instanceof Ruby) {
            $slots = [];
            foreach ($node->pairs as $at => $pair) {
                foreach (['base', 'annotation'] as $slot) {
                    $slots["/pairs/$at/$slot/"] = $this->read->nodes($pair, $slot) ?? [];
                }
            }
        } elseif ($node instanceof InlineExtension && ($this->lost[$path] ?? false)) {
            $fallback = $this->read->nodes($node, 'fallback');
            $slots = $fallback === null ? $slots : ['/fallback/' => $fallback];
        }
        $written = [];
        foreach ($slots as $slot => $nodes) {
            foreach ($nodes as $at => $child) {
                $written[$slot . $at] = $child;
            }
        }

        return $written;
    }
}
