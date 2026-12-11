<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Writer\Kinds;
use MarkupCarve\Carve\Writer\NodeRead;

/**
 * The importer temporarily keeps caption paragraph roles for their exact writer loss paths.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class CaptionRoles
{
    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $losses = [];

    private NodeRead $read;

    public function __construct(private readonly bool $active)
    {
        $this->read = new NodeRead();
    }

    /**
     * Drops the roles from `$node` and gives their losses. Only the arrays on the way to a role are copied, so a copy of
     * a long tree passed here keeps sharing the rest with the original.
     *
     * @param array<array-key, DecodedValue> $node
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function take(array &$node): array
    {
        if ($this->active) {
            $node = $this->visit($node, '') ?? $node;
        }

        return $this->losses;
    }

    /**
     * The tree without the roles `take()` drops, sharing every node off the way to one.
     */
    public function stripped(Document $tree): Document
    {
        if (!$this->active) {
            return $tree;
        }
        $stripped = $this->strippedNode($tree);

        return $stripped instanceof Document ? $stripped : $tree;
    }

    /**
     * @param array<array-key, DecodedValue> $node
     * @param string $path
     *
     * @return array<array-key, DecodedValue>|null The changed node, null where nothing changed.
     */
    private function visit(array $node, string $path): ?array
    {
        $changed = false;
        $caption = $node['caption'] ?? null;
        if (is_array($caption) && is_array($caption['children'] ?? null)) {
            $children = $this->captionChildren($caption['children'], $path);
            if ($children !== null) {
                $caption['children'] = $children;
                $node['caption'] = $caption;
                $changed = true;
            }
        }
        $children = $node['children'] ?? null;
        if (is_array($children)) {
            $any = false;
            foreach ($children as $index => $child) {
                $visited = is_array($child) ? $this->visit($child, $path . '/children/' . $index) : null;
                if ($visited !== null) {
                    $children[$index] = $visited;
                    $any = true;
                }
            }
            if ($any) {
                $node['children'] = $children;
                $changed = true;
            }
        }

        return $changed ? $node : null;
    }

    /**
     * @param array<array-key, DecodedValue> $children
     * @param string $path
     *
     * @return array<array-key, DecodedValue>|null
     */
    private function captionChildren(array $children, string $path): ?array
    {
        $changed = false;
        foreach ($children as $index => $child) {
            if (!is_array($child)) {
                continue;
            }
            $childPath = $path . '/caption/children/' . $index;
            $own = Kinds::name($child) === 'paragraph' && !isset($child['caption']) && isset($child['role']);
            if ($own) {
                $this->roleLoss($child, $childPath);
                unset($child['role']);
            }
            $visited = $this->visit($child, $childPath);
            if ($own || $visited !== null) {
                $children[$index] = $visited ?? $child;
                $changed = true;
            }
        }

        return $changed ? $children : null;
    }

    /**
     * @param array<array-key, DecodedValue> $paragraph
     * @param string $path
     */
    private function roleLoss(array $paragraph, string $path): void
    {
        $children = $paragraph['children'] ?? null;
        $imageOnly = is_array($children) && count($children) === 1 && Kinds::name($children[0] ?? null) === 'image';
        if (!$imageOnly) {
            $this->losses[] = new Diagnostic(
                new RecordCode(
                    'field-unspellable',
                ),
                Severity::Warning,
                Channel::RenderLoss,
                'Carve source cannot spell the role field of a paragraph node here',
                $path . '/role',
            );
        }
    }

    /**
     * The readonly form of `visit()`, without the losses.
     */
    private function strippedNode(Node $node): ?Node
    {
        $fields = [];
        $caption = $node->caption ?? null;
        if ($caption instanceof Caption) {
            $stripped = $this->strippedCaption($caption);
            if ($stripped !== null) {
                $fields['caption'] = $stripped;
            }
        }
        $children = $this->read->children($node);
        if ($children !== null) {
            $stripped = $this->strippedList($children, false);
            if ($stripped !== null) {
                $fields['children'] = $stripped;
            }
        }

        return $fields === [] ? null : $this->read->with($node, $fields);
    }

    private function strippedCaption(Caption $caption): ?Node
    {
        $children = $this->strippedList($this->read->childList($caption), true);

        return $children === null ? null : $this->read->withChildren($caption, $children);
    }

    /**
     * @param array<array-key, \MarkupCarve\Carve\Ast\Node> $children
     * @param bool $roles Whether the list is a caption's, whose paragraphs drop their role.
     *
     * @return array<array-key, \MarkupCarve\Carve\Ast\Node>|null
     */
    private function strippedList(array $children, bool $roles): ?array
    {
        $any = false;
        foreach ($children as $index => $child) {
            $next = $roles && $child instanceof Paragraph && $child->caption === null && $child->role !== null
                ? $this->read->with($child, ['role' => null]) : $child;
            $next = $this->strippedNode($next) ?? $next;
            if ($next !== $child) {
                $children[$index] = $next;
                $any = true;
            }
        }

        return $any ? $children : null;
    }
}
