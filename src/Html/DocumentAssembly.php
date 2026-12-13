<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * Output and pending runs while a document is rendered from top to bottom.
 *
 * @internal
 */
final class DocumentAssembly
{
    /**
     * @var list<string>
     */
    public array $out = [];

    /**
     * @var list<int>
     */
    public array $open = [];

    /**
     * @var list<\MarkupCarve\Carve\Html\Node>
     */
    public array $abbreviations = [];

    /**
     * @var list<\MarkupCarve\Carve\Html\Node>
     */
    public array $snippets = [];

    public function depth(): int
    {
        return count($this->open);
    }
}
