<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-117: the attributes and the language of each paragraph whose attribute line stands above no line of its text, and
 * of each paragraph in a caption, which has no such line. A line comment in front of the text reads back as a block, so it
 * is lost too. The read-back is not compared there where another loss stands beside it.
 *
 * @internal
 */
final class OrphanedFields
{
    /**
     * The fields that the attribute line of a paragraph spells.
     *
     * @var array<string>
     */
    private const LINE_FIELDS = ['attrs', 'lang'];

    /**
     * The paths of the losses the write has, true for a lost node.
     *
     * @var array<string, bool>
     */
    private array $lost = [];

    private readonly State $losses;

    public function __construct(private readonly NodeRead $read)
    {
        $this->losses = new State([], false, false);
    }

    /**
     * `$written`, the write of `$tree`, with the losses that it lacks. A write without a loss has none of these.
     */
    public function with(Node $tree, WriteResult $written): WriteResult
    {
        if ($written->diagnostics === []) {
            return $written;
        }
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            $this->lost[$path] = ($this->lost[$path] ?? false) || $entry->code->value === 'structure-unspellable';
        }
        $this->blocks($this->read->childList($tree), '', false);

        return $this->losses->losses === [] ? $written
            : new WriteResult($written->source, [...$written->diagnostics, ...$this->losses->losses]);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     * @param string $path The path of their parent.
     * @param bool $onMarkerLine Whether the first written block starts on the line of a marker.
     */
    private function blocks(array $blocks, string $path, bool $onMarkerLine): void
    {
        foreach ($blocks as $at => $block) {
            $here = $path . '/children/' . $at;
            if (!($this->lost[$here] ?? false) || $this->holdsWrittenBlocks($block)) {
                $this->block($block, $here, $onMarkerLine);
                $onMarkerLine = false;
            } elseif ($onMarkerLine) {
                $onMarkerLine = $this->isLeftOut($block);
            }
        }
    }

    /**
     * Whether the blocks in `$block` are written where it is lost. Those of an item can be lost with its marker.
     */
    private function holdsWrittenBlocks(Node $block): bool
    {
        return !$block instanceof ListItem && !$block instanceof DefinitionDescription
            && !$this->read->holdsInlines($this->read->kind($block));
    }

    /**
     * Whether the writer writes nothing for `$block`, which is lost.
     */
    private function isLeftOut(Node $block): bool
    {
        if (!$this->read->holdsInlines($this->read->kind($block))) {
            return false;
        }
        foreach ($this->written($this->read->childList($block), '') as $inline) {
            if (!$this->isEmptyText($inline)) {
                return false;
            }
        }

        return true;
    }

    private function block(Node $block, string $path, bool $onMarkerLine): void
    {
        // These write their source.
        if ($block instanceof BlockExtension || $block instanceof IncludeNode) {
            return;
        }
        if ($block instanceof Paragraph) {
            $this->paragraph($block, $path, $onMarkerLine);
        } elseif (!$this->read->holdsInlines($this->read->kind($block))) {
            $this->blocks(
                $this->read->childList($block),
                $path,
                $block instanceof ListItem || $block instanceof DefinitionDescription,
            );
        }
        $caption = $this->read->node($block, 'caption');
        if ($caption instanceof Caption && !($this->lost[$path . '/caption'] ?? false)) {
            $this->caption($caption, $path . '/caption');
        }
    }

    private function caption(Caption $caption, string $path): void
    {
        foreach ($caption->children as $at => $block) {
            $here = $path . '/children/' . $at;
            if ($block instanceof Paragraph && !($this->lost[$here] ?? false)) {
                $this->loseFields($block, $here);
            }
        }
    }

    private function paragraph(Paragraph $paragraph, string $path, bool $onMarkerLine): void
    {
        $lead = new ParagraphLead($onMarkerLine);
        $isFirst = true;
        $behindText = false;
        foreach ($this->written($this->read->childList($paragraph), $path) as $at => $inline) {
            if ($this->isEmptyText($inline)) {
                $behindText = true;

                continue;
            }
            $isComment = $inline instanceof Comment && $inline->form === CommentForm::Line;
            if ($isComment && $isFirst && $behindText && $this->isOneLine($paragraph)) {
                // The writer escapes such a comment, so the line is text.
                return;
            }
            $isFirst = false;
            if ($isComment && $lead->startsComment()) {
                $this->loseNode($inline, $at);
            } else {
                $lead->add($lead->inComment() ? $this->spelled($inline) : $this->start($inline));
            }
            if ($lead->hasText()) {
                break;
            }
        }
        if ($lead->isCutOff()) {
            $this->loseFields($paragraph, $path);
        }
    }

    private function isEmptyText(Node $inline): bool
    {
        return $inline instanceof Text && $inline->value === '';
    }

    private function isOneLine(Paragraph $paragraph): bool
    {
        foreach ($this->read->childList($paragraph) as $inline) {
            if (str_contains($this->spelled($inline), "\n")) {
                return false;
            }
        }

        return true;
    }

    /**
     * What `$inline` writes where only the blanks and the line feeds count, as `x` for a mark.
     */
    private function start(Node $inline): string
    {
        return match (true) {
            $inline instanceof Text => $inline->value,
            $inline instanceof SoftBreak => "\n",
            $inline instanceof HardBreak => "x\n",
            default => 'x',
        };
    }

    /**
     * `start()` with what `$inline` holds, which can end a comment in front of it.
     */
    private function spelled(Node $inline): string
    {
        $start = $this->start($inline);
        if ($start !== 'x') {
            return $start;
        }
        $children = array_map($this->spelled(...), $this->read->childList($inline));

        return 'x' . ($this->read->string($inline, 'value') ?? '') . implode('', $children) . 'x';
    }

    /**
     * The inline nodes that write something and the empty texts, by path. Small caps and an extension without a source
     * write what they hold.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $inlines
     * @param string $path The path of their parent.
     * @param string $field
     *
     * @return iterable<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function written(array $inlines, string $path, string $field = 'children'): iterable
    {
        foreach ($inlines as $at => $inline) {
            $here = $path . '/' . $field . '/' . $at;
            if ($inline instanceof SmallCaps) {
                yield from $this->written($this->read->childList($inline), $here);
            } elseif ($inline instanceof InlineExtension && !$this->read->spellsExtension($inline)) {
                yield from $this->written($this->read->writtenFallback($inline), $here, 'fallback');
            } elseif ($this->isEmptyText($inline) || !$this->read->writesNothing($inline)) {
                yield $here => $inline;
            }
        }
    }

    private function loseFields(Paragraph $paragraph, string $path): void
    {
        foreach (self::LINE_FIELDS as $field) {
            if ($this->read->has($paragraph, $field) && !isset($this->lost[$path . '/' . $field])) {
                $this->losses->lose($path, Kinds::name($paragraph), $field);
            }
        }
    }

    private function loseNode(Node $inline, string $path): void
    {
        if (!isset($this->lost[$path]) && !isset($this->lost[$path . '/value'])) {
            $this->losses->lose($path, Kinds::name($inline), null);
        }
    }
}
