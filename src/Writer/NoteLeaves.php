<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Node as TreeNode;

/**
 * The leaf blocks of a written source, which a trial of another spelling decides one by one.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final readonly class NoteLeaves
{
    /**
     * @param \MarkupCarve\Carve\Writer\CompareSession $compare
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, DecodedValue> $options
     */
    public function __construct(private CompareSession $compare, private NodeRead $read, private array $options)
    {
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function of(Node $node): array
    {
        $leaves = [];
        $caption = $this->read->node($node, 'caption');
        foreach ([...$this->read->childList($node), ...($caption === null ? [] : [$caption])] as $child) {
            if ($child instanceof Table && ($this->options['alignTables'] ?? false) === true) {
                // The columns are padded for the escapes that stand.
                continue;
            }
            if (isset(TreeNode::INLINE_PARENTS[$this->read->kind($child)->value ?? ''])) {
                $leaves[] = $child;
            } else {
                array_push($leaves, ...$this->of($child));
            }
        }

        return $leaves;
    }

    /**
     * The leaf blocks a trial of the source reads as.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function read(string $source): array
    {
        return $this->of($this->compare->unpositioned($source, $this->options));
    }

    public function fingerprint(Node $leaf): string
    {
        return TreeEquality::fingerprint($this->compare->form($leaf));
    }

    /**
     * Whether two sources read as the same document, since a leaf may define what another one refers to.
     */
    public function same(string $source, Document $tree): bool
    {
        return $this->compare->print($this->compare->unpositioned($source, $this->options)) === $this->compare->print($tree);
    }
}
