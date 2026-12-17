<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\Writer;

/**
 * C2-H-226. Both renderers use the block writer, including its diagnostics for supplied trees.
 *
 * @internal
 */
final readonly class FrontmatterTemplate
{
    public function __construct(private RenderLog $log, private bool $xhtml)
    {
    }

    public function render(Frontmatter|Node $block, bool $first): string
    {
        if ($block instanceof Node) {
            $root = new Node(NodeType::Document->value, [$block]);
            $root->f['astVersion'] = AstVersion::CURRENT;
            $doc = TypedTree::fromInternal($root, null);
        } else {
            $doc = new Document([$block], astVersion: AstVersion::CURRENT);
        }
        $written = Writer::writeWithDiagnostics($doc);
        foreach ($written->diagnostics as $entry) {
            if ($block instanceof Node) {
                $this->log->loss($entry->code, 'warning', [], $block->file, node: $block);
            } else {
                $this->log->loss($entry->code, 'warning', [], $block->pos?->file, at: $block);
            }
            $this->log->lastMessage($entry->message);
        }
        $source = rtrim($written->source, "\n");
        // Only the first block of the original document may use the bare YAML opener.
        if (!$first && str_starts_with($source, "---\n")) {
            $source = '---yaml' . substr($source, 3);
        }

        return '<template data-carve-frontmatter' . ($this->xhtml ? '=""' : '') . '>'
            . Escape::carrierText($source) . '</template>';
    }
}
