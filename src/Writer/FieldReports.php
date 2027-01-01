<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-X-023, C2-W-117: the reports of the fields of a node, in one order, and none for an extension that is itself lost,
 * whose report covers them.
 *
 * @internal
 */
final readonly class FieldReports
{
    /**
     * @var string
     */
    private const FIELD = '~/(attrs|lang|dir|metadata|data|attrs/keyValues/\d+/1)$~D';

    /**
     * @var array<string, int>
     */
    private const ORDER = ['attrs' => 0, 'lang' => 1, 'dir' => 2, 'metadata' => 3, 'data' => 4];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     */
    public function __construct(private NodeRead $read)
    {
    }

    public function settled(Document $tree, WriteResult $written): WriteResult
    {
        if (count($written->diagnostics) < 2) {
            return $written;
        }
        $lost = [];
        $fields = [];
        foreach ($written->diagnostics as $at => $entry) {
            $path = (string)$entry->path;
            if ($entry->code->value === 'structure-unspellable') {
                $lost[$path] = true;
            } elseif (preg_match(self::FIELD, $path, $field) === 1) {
                $fields[substr($path, 0, -strlen($field[0]))][$at] = self::ORDER[$field[1]] ?? count(self::ORDER);
            }
        }
        $entries = $written->diagnostics;
        foreach ($fields as $path => $ranks) {
            if (isset($lost[$path]) && $this->coversFields($tree, $path)) {
                foreach ($ranks as $at => $rank) {
                    unset($entries[$at]);
                }
            } elseif (count($ranks) > 1) {
                $places = array_keys($ranks);
                asort($ranks);
                foreach (array_keys($ranks) as $nth => $at) {
                    $entries[$places[$nth]] = $written->diagnostics[$at];
                }
            }
        }

        return $entries === $written->diagnostics ? $written : new WriteResult($written->source, array_values($entries));
    }

    /**
     * Whether the report of the lost node at `$path` stands for its fields too: an extension and a break (C2-W-124).
     */
    private function coversFields(Document $tree, string $path): bool
    {
        $node = $tree;
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $slots = $node instanceof Node && $step === 'slots' ? $this->read->slots($node) : null;
            $node = $slots ?? $this->read->step($node, str_replace(['~1', '~0'], ['/', '~'], $step));
            if ($node === null) {
                return false;
            }
        }

        return $node instanceof BlockExtension || $node instanceof SoftBreak || $node instanceof HardBreak
            || ($node instanceof InlineExtension && str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR));
    }
}
