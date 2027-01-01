<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;

/**
 * C2-H-219: a diff fragment holds one block of a render view, so its references keep the targets of the whole view:
 * the resolve keeps the destination the view gave them, and a cross-reference writes the view's label.
 *
 * @internal
 */
final class DiffFragmentTargets
{
    private ?RenderState $state = null;

    /**
     * Whether the render is one block of the view, which writes no notes section and no template of a definition.
     */
    public bool $isBlock = false;

    /**
     * Whether the first `footnotes` directive of the block places the notes (C2-H-158); it writes `PLACE` for them.
     */
    public bool $placesNotes = false;

    /**
     * Whether the render starts the view, where frontmatter may have the bare opener (C2-W-052).
     */
    public bool $startsTree = true;

    /**
     * The notes section the last render of the view wrote, at no depth.
     */
    public string $section = '';

    /**
     * C2-H-156: a title id counts the titles of the whole document, so the old section takes those of this view.
     */
    public ?self $titlesOf = null;

    /**
     * The title ids in the notes section, in its order.
     *
     * @var list<string>
     */
    private array $titles = [];

    /**
     * The line in place of the notes section, which no rendered text holds: a NUL is written as U+FFFD.
     *
     * @var string
     */
    public const PLACE = "\0notes\0";

    /**
     * The whole view's numeric results in the fragment's pre-order walk.
     *
     * @var list<array{string, int|null, int|null}>
     */
    private array $numbers = [];

    public function __construct(private readonly Node $view)
    {
    }

    /**
     * @param string $id
     * @param string $display
     * @param \MarkupCarve\Carve\EngineOptions $options The fragment's render options; the labels read no option an
     *   old-only fragment changes.
     */
    public function xrefText(string $id, string $display, Options $options): ?string
    {
        if ($this->state === null) {
            $own = clone $options;
            $own->fragmentTargets = null;
            $this->state = new RenderState($this->view, $own);
        }

        return $this->state->xrefText($id, $display);
    }

    /**
     * Read the title ids of the notes section, or write those of the other view where both sections hold as many.
     */
    public function noteTitles(RenderState $state): void
    {
        if ($this->isBlock) {
            return;
        }
        $nodes = $state->placingDirective === null ? [] : [$state->placingDirective];
        foreach ($state->notes as $note) {
            array_push($nodes, ...$this->nodes($note));
        }
        $ids = [];
        foreach ($nodes as $node) {
            $id = $state->admonitionIds[spl_object_id($node)] ?? null;
            if ($id !== null) {
                $ids[spl_object_id($node)] = $id;
            }
        }
        $this->titles = array_values($ids);
        if ($this->titlesOf !== null && count($this->titlesOf->titles) === count($ids)) {
            $state->admonitionIds = array_combine(array_keys($ids), $this->titlesOf->titles) + $state->admonitionIds;
        }
    }

    /**
     * Save the numbers of a fragment before the local resolver clears them.
     */
    public function captureNumbers(Node $fragment): void
    {
        $this->numbers = [];
        foreach ($this->nodes($fragment) as $node) {
            $number = $node->f['number'] ?? null;
            $caption = $node->f['n'] ?? null;
            $this->numbers[] = [$node->type, is_int($number) ? $number : null, is_int($caption) ? $caption : null];
        }
    }

    /**
     * The local resolve validates the fragment and supplies its definitions. Its numbering is then replaced by the
     * whole view's numbering, which C2-H-222 assigns to every diff fragment.
     */
    public function restoreNumbers(Node $fragment): void
    {
        $nodes = $this->nodes($fragment);
        if (count($nodes) !== count($this->numbers)) {
            return;
        }
        foreach ($nodes as $at => $node) {
            if ($node->type !== $this->numbers[$at][0]) {
                return;
            }
        }
        foreach ($nodes as $at => $node) {
            [, $number, $caption] = $this->numbers[$at];
            if ($number !== null) {
                $node->f['number'] = $number;
            }
            if ($caption !== null) {
                $node->f['n'] = $caption;
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function nodes(Node $root): array
    {
        $nodes = [];
        $pending = [$root];
        while (($node = array_pop($pending)) !== null) {
            $nodes[] = $node;
            array_push($pending, ...array_reverse(Walk::allKids($node)));
        }

        return $nodes;
    }
}
