<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-A-175: which small caps of a list give their place to their content, and the blanks at a line end that go with them.
 * The write trims a blank before a break beside it without a report. So one that ends small caps is reported here, and
 * small caps between a blank of other text and the end of its line stay for the write to report it (C2-W-117).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SmallCapsContent
{
    /**
     * @var array<int|string, true> The small caps that give way, by their place in the list.
     */
    private array $replaceable = [];

    /**
     * @var array<int|string, true> The small caps without a written character since the last blank.
     */
    private array $behindBlank = [];

    /**
     * Whether the content so far ends with a blank, and the path of its text where that is in small caps.
     */
    private bool $blank = false;

    private ?string $blankPath = null;

    private bool $hasContent = false;

    /**
     * @var list<string>
     */
    private array $trimmed = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<DecodedValue> $nodes
     * @param string $path The path of the list.
     */
    public function __construct(private readonly NodeRead $read, array $nodes, string $path)
    {
        foreach ($nodes as $at => $node) {
            if ($node instanceof SmallCaps && $node->children !== []) {
                $this->replaceable[$at] = true;
            }
        }
        if ($this->replaceable === []) {
            return;
        }
        foreach ($nodes as $at => $node) {
            if ($node instanceof SmallCaps) {
                $this->behindBlank[$at] = true;
                $this->smallCaps($node, $path . '/' . $at);
            } elseif ($node instanceof Node) {
                $this->leaf($node, null);
            }
        }
        $this->endLine(null);
        if (!$this->hasContent) {
            $this->replaceable = [];
        }
    }

    public function givesWay(string|int $at): bool
    {
        return isset($this->replaceable[$at]);
    }

    /**
     * The paths of the texts in replaced small caps whose blank ends a line.
     *
     * @return list<string>
     */
    public function trimmed(): array
    {
        return $this->replaceable === [] ? [] : $this->trimmed;
    }

    private function smallCaps(SmallCaps $node, string $path): void
    {
        foreach ($this->read->childList($node) as $at => $child) {
            $below = $path . '/children/' . $at;
            if ($child instanceof SmallCaps) {
                $this->smallCaps($child, $below);
            } else {
                $this->leaf($child, $below);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string|null $path Its path where it is in small caps.
     */
    private function leaf(Node $node, ?string $path): void
    {
        if ($node instanceof SoftBreak || $node instanceof HardBreak) {
            $this->endLine($path);
        } elseif (!$node instanceof Text) {
            $this->blank = false;
            $this->hasContent = true;
        } elseif ($node->value !== '' && (!$this->blank || trim($node->value) !== '')) {
            // The write reports a CR at a line end too, and spells what stands before it by it (C2-W-117).
            $return = $node->value[-1] === "\r";
            $this->blank = $return || in_array($node->value[-1], [' ', "\t"], true);
            $this->blankPath = $return ? null : $path;
            $this->behindBlank = $return && $path !== null ? array_slice($this->behindBlank, -1, null, true) : [];
            $this->hasContent = $this->hasContent || trim($node->value) !== '';
        }
    }

    /**
     * @param string|null $path The path of the break where it is in small caps.
     */
    private function endLine(?string $path): void
    {
        if ($this->blank && $this->blankPath !== null) {
            if ($path === null || dirname($path) !== dirname($this->blankPath)) {
                $this->trimmed[] = $this->blankPath;
            }
        } elseif ($this->blank) {
            $this->replaceable = array_diff_key($this->replaceable, $this->behindBlank);
        }
        $this->blank = false;
    }
}
