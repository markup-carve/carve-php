<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use WeakMap;

/**
 * C2-N-092: the file whose definitions each reference in a snippet copy resolves against, the file that holds the
 * snippet definition, whatever file the copy is placed in.
 *
 * @internal
 */
final class TypedCopyFiles
{
    /**
     * The expanded include around the definition, or the document for a definition in the top-level file.
     *
     * @var \WeakMap<object, \MarkupCarve\Carve\Ast\Generated\IncludeNode|\MarkupCarve\Carve\Ast\Generated\Document>
     */
    private WeakMap $files;

    /**
     * The include node of the view for each authored include the expansion rebuilt.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\IncludeNode, \MarkupCarve\Carve\Ast\Generated\IncludeNode>
     */
    private WeakMap $placed;

    public function __construct(private readonly Document $doc)
    {
        $this->files = new WeakMap();
        $this->placed = new WeakMap();
    }

    /**
     * @param object $copy A copied reference node.
     * @param \MarkupCarve\Carve\Ast\Generated\IncludeNode|null $include The innermost expanded include around the
     *   definition, null in the top-level file.
     */
    public function set(object $copy, ?IncludeNode $include): void
    {
        $this->files[$copy] = $include ?? $this->doc;
    }

    /**
     * A node rebuilt from a recorded one keeps its file.
     */
    public function carry(object $from, object $to): void
    {
        if (isset($this->files[$from])) {
            $this->files[$to] = $this->files[$from];
        }
    }

    public function rebuilt(IncludeNode $authored, IncludeNode $view): void
    {
        $this->placed[$authored] = $view;
    }

    public function has(object $node): bool
    {
        return isset($this->files[$node]);
    }

    /**
     * The view's include node of a copy's file, or null for the top-level file.
     */
    public function include(object $node): ?IncludeNode
    {
        $file = $this->files[$node] ?? null;
        if (!$file instanceof IncludeNode) {
            return null;
        }

        return $this->placed[$file] ?? $file;
    }
}
