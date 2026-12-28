<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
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

    /**
     * @var array<string, true> The same for a blank line of two breaks. It covers no target.
     */
    private array $broken = [];

    /**
     * @var array<string, true> The nodes around a text whose blank line ends the paragraph for all of them.
     */
    private array $ended = [];

    private readonly NodeRead $read;

    private readonly BlankLineNodes $blank;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param bool $isSplit Whether a paragraph of the tree reads back as several.
     */
    public function __construct(private readonly Document $tree, array $diagnostics, private readonly bool $isSplit)
    {
        $this->read = new NodeRead();
        $this->blank = new BlankLineNodes();
        foreach ($diagnostics as $entry) {
            $this->add((string)$entry->path);
        }
        // The content of an extension that a blank line ends stands in the source.
        $this->whole = array_diff_key($this->whole, $this->ended, $this->split, $this->broken);
    }

    /**
     * Whether no new report is needed for the lost node at `$path`.
     */
    public function has(string $path): bool
    {
        $node = $this->read->at($this->tree, $path);
        // A break reads back by the lines around it, and the writer reports those that do not.
        if ($node === null || $this->isBreak($node)) {
            return true;
        }
        if (isset($this->named[$path]) || isset($this->split[$path]) || (isset($this->broken[$path]) && !$this->hasTarget($node))) {
            return true;
        }
        $isSplit = $this->isSplit && $this->blank->endsParagraph($node);

        return $this->isBelow($path, $this->hasTarget($node) && !$isSplit ? $this->whole : $this->reported);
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
                $owner = substr($path, 0, $field - 1);
                $this->named[$owner] = true;
                $held = $this->isSplit ? $this->read->at($this->tree, $owner) : null;
                if ($held !== null && $this->blank->endsParagraph($held)) {
                    $this->addAbove($owner, $this->ended);
                }
            }
        } elseif ($node instanceof InlineExtension || $node instanceof BlockExtension) {
            $this->whole[$path] = true;
        } elseif ($this->isSplit && $this->blank->endsParagraph($node)) {
            $this->addAbove($path, $this->split);
        } elseif ($this->isSplit && $this->isBehindBreak($node, $path)) {
            $this->addAbove($path, $this->broken);
        }
    }

    /**
     * @param string $path
     * @param array<string, true> $paths Gets `$path` and each one above it.
     */
    private function addAbove(string $path, array &$paths): void
    {
        for ($at = $path; $at !== '' && !isset($paths[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
            $paths[$at] = true;
        }
    }

    /**
     * Whether `$node` is a break behind another one, which makes a blank line.
     */
    private function isBehindBreak(Node $node, string $path): bool
    {
        $at = (int)strrpos($path, '/') + 1;

        return $this->isBreak($node)
            && $this->isBreak($this->read->at($this->tree, substr($path, 0, $at) . ((int)substr($path, $at) - 1)));
    }

    private function isBreak(?Node $node): bool
    {
        return $node instanceof SoftBreak || $node instanceof HardBreak;
    }

    private function hasTarget(Node $node): bool
    {
        return $node instanceof Link || $node instanceof Image || $node instanceof Autolink || $node instanceof Xref
            || $node instanceof FootnoteRef || $node instanceof LinkReferenceDefinition || $node instanceof Footnote;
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
