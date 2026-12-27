<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Xref;

/**
 * Which nodes the reports of a write stand for beside the ones that they name (C2-W-117, C2-W-124).
 *
 * @internal
 */
final class LossCover
{
    /**
     * The fields whose report stands for their node.
     *
     * @var array<string>
     */
    private const OWN_FIELDS = ['value', 'key', ...WrittenLeaves::NAMING_FIELDS];

    /**
     * @var array<string, true> The paths whose report covers all below but a target, which would be gone without a word.
     */
    private array $reported = [];

    /**
     * @var array<string, true> The paths whose report covers all below: a field that is left out, or an extension.
     */
    private array $whole = [];

    /**
     * @var array<string, true> The nodes with a report for one of their own fields.
     */
    private array $named = [];

    /**
     * @var array<string, true> The nodes around a reported one whose blank line ends the paragraph for all of them.
     */
    private array $split = [];

    private readonly NodeRead $read;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param bool $isSplit Whether a paragraph of the tree reads back as several.
     */
    public function __construct(private readonly Document $tree, array $diagnostics, private readonly bool $isSplit)
    {
        $this->read = new NodeRead();
        foreach ($diagnostics as $entry) {
            $this->add((string)$entry->path);
        }
    }

    /**
     * Whether no new report is needed for the lost node at `$path`.
     */
    public function has(string $path): bool
    {
        $node = $this->read->at($this->tree, $path);
        // A break reads back by the lines around it, and the writer reports those that do not.
        if ($node === null || $node instanceof SoftBreak || $node instanceof HardBreak) {
            return true;
        }
        if (isset($this->named[$path]) || isset($this->split[$path])) {
            return true;
        }

        return $this->isBelow($path, $this->hasTarget($node) && !$this->splits($node) ? $this->whole : $this->reported);
    }

    private function add(string $path): void
    {
        $node = $this->read->at($this->tree, $path);
        if ($node === $this->tree) {
            return;
        }
        $this->reported[$path] = true;
        if ($node === null) {
            $this->whole[$path] = true;
            $field = (int)strrpos($path, '/') + 1;
            if (in_array(substr($path, $field), self::OWN_FIELDS, true)) {
                $this->named[substr($path, 0, $field - 1)] = true;
            }
        } elseif ($node instanceof InlineExtension || $node instanceof BlockExtension) {
            $this->whole[$path] = true;
        } elseif ($this->splits($node)) {
            for ($at = $path; $at !== '' && !isset($this->split[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $this->split[$at] = true;
            }
        }
    }

    private function hasTarget(Node $node): bool
    {
        return $node instanceof Link || $node instanceof Image || $node instanceof Autolink || $node instanceof Xref
            || $node instanceof FootnoteRef || $node instanceof LinkReferenceDefinition || $node instanceof Footnote;
    }

    /**
     * Whether a blank line in `$node` ends the paragraph. The writer folds that of a code span.
     */
    private function splits(Node $node): bool
    {
        if (!$this->isSplit || $node instanceof Code) {
            return false;
        }
        $text = $node instanceof Image ? (string)$node->alt : $this->read->value($node);

        return preg_match('/\n[ \t]*\n/', $text) === 1;
    }

    /**
     * Whether one of `$paths` leads to a place above `$path`.
     *
     * @param string $path
     * @param array<string, true> $paths
     */
    private function isBelow(string $path, array $paths): bool
    {
        while ($paths !== [] && $path !== '') {
            $path = substr($path, 0, (int)strrpos($path, '/'));
            if (isset($paths[$path])) {
                return true;
            }
        }

        return false;
    }
}
