<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-124: the nodes of a line block that its read-back lacks, where a mark over the end of a line keeps the lines from
 * being compared one by one (carve-js `findUnread`, write-line-marks.ts).
 *
 * @internal
 */
final class UnreadLineNodes
{
    /**
     * @var array<string, true>
     */
    private array $reported = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics The losses reported so far.
     */
    public function __construct(private readonly NodeRead $read, array $diagnostics)
    {
        foreach ($diagnostics as $entry) {
            $this->reported[(string)preg_replace('~/[a-z]\w*$~iD', '', (string)$entry->path)] = true;
        }
    }

    /**
     * The outermost nodes of `$block` that `$back` holds fewer of, by path.
     *
     * @param \MarkupCarve\Carve\Ast\Node\LineBlock $block
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node\LineBlock $back
     * @param array<string, string> $crossed The lost nodes with a line end in them, by path.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    public function in(LineBlock $block, string $path, LineBlock $back, array $crossed): array
    {
        $nodes = array_diff_key($this->below($block, $path), $crossed);
        $left = [];
        foreach ($this->below($back, '') as $node) {
            $left[$node::class] = ($left[$node::class] ?? 0) + 1;
        }
        foreach ($nodes as $node) {
            $left[$node::class] = ($left[$node::class] ?? 0) - 1;
        }
        $fewer = array_filter($nodes, static fn (Node $node): bool => $left[$node::class] < 0);
        $unread = array_diff_key((new SurvivingNodes($this->read, $back))->missing($block, $fewer), $this->reported);

        return array_filter($unread, fn (string $at): bool => !$this->isCovered($at, $path, $unread), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether a node above `$at` in the block at `$root` has the loss.
     *
     * @param string $at
     * @param string $root
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $unread
     */
    private function isCovered(string $at, string $root, array $unread): bool
    {
        while (($at = substr($at, 0, (int)strrpos($at, '/'))) !== $root) {
            if (isset($unread[$at]) || isset($this->reported[$at])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The nodes below `$root` that can be lost for themselves, by path.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function below(Node $root, string $path): array
    {
        $found = [];
        $pending = [[$root, $path]];
        while (($next = array_pop($pending)) !== null) {
            [$node, $at] = $next;
            foreach ($this->read->fieldValues($node) as $field => $value) {
                foreach ($value instanceof Node ? ['' => $value] : $value as $index => $child) {
                    if (!$child instanceof Node) {
                        continue;
                    }
                    $under = $at . '/' . $field . ($index === '' ? '' : '/' . $index);
                    $pending[] = [$child, $under];
                    if (
                        !$child instanceof Line && !$child instanceof Text && !$child instanceof SoftBreak
                        && !$child instanceof HardBreak && !$child instanceof Comment
                    ) {
                        $found[$under] = $child;
                    }
                }
            }
        }

        return $found;
    }
}
