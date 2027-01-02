<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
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
     * @var \WeakMap<object, \MarkupCarve\Carve\Ast\Node\IncludeNode|\MarkupCarve\Carve\Ast\Node\Document>
     */
    private WeakMap $files;

    /**
     * The include node of the view for each authored include the expansion rebuilt.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\IncludeNode, \MarkupCarve\Carve\Ast\Node\IncludeNode>
     */
    private WeakMap $placed;

    public function __construct(private readonly Document $doc)
    {
        $this->files = new WeakMap();
        $this->placed = new WeakMap();
    }

    /**
     * @param object $copy A copied reference node.
     * @param \MarkupCarve\Carve\Ast\Node\IncludeNode|null $include The innermost expanded include around the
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

    /**
     * The file of a copied reference, its include node as the view holds it or the document; null for any other node.
     */
    public function fileOf(object $node): IncludeNode|Document|null
    {
        $file = $this->files[$node] ?? null;

        return $file instanceof IncludeNode ? $this->placed($file) : $file;
    }

    /**
     * The include node of the view for an authored one.
     */
    public function placed(IncludeNode $file): IncludeNode
    {
        // The expansion rebuilds an include, and the resolution may rebuild it again.
        while (isset($this->placed[$file])) {
            $file = $this->placed[$file];
        }

        return $file;
    }
}
