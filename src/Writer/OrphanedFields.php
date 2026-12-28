<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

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
     * @var array<string>
     */
    private const TARGETS = ['href', 'src'];

    /**
     * The fields that an inline node writes with their line feeds. In a tooltip and an attribute one becomes a blank.
     *
     * @var array<string>
     */
    private const SPELLED_FIELDS = ['value', 'alt', 'key', 'target', 'format', 'name', ...self::TARGETS];

    /**
     * The fields with the nodes that an inline node writes.
     *
     * @var array<string>
     */
    private const SPELLED_LISTS = ['children', 'pairs', 'base', 'annotation'];

    /**
     * The paths of the losses the write has, true for a lost node.
     *
     * @var array<string, bool>
     */
    private array $lost = [];

    /**
     * @var array<string, true> The paths of the blocks that are taken out of the start of a body.
     */
    private array $leftOut = [];

    private readonly State $losses;

    private readonly BlankBlocks $blankBlocks;

    private string $source = '';

    /**
     * @var array<string, true>|null
     */
    private ?array $escapedLeads = null;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param bool $isSettled Whether `KeptNodes` wrote the source, with what small caps read back as in their place.
     */
    public function __construct(private readonly NodeRead $read, private readonly bool $isSettled)
    {
        $this->losses = new State([], false, false);
        $this->blankBlocks = new BlankBlocks($read);
    }

    /**
     * `$written`, the write of `$tree`, with the losses that it lacks. A write without a loss has none of these.
     */
    public function with(Node $tree, WriteResult $written): WriteResult
    {
        if ($written->diagnostics === []) {
            return $written;
        }
        $this->source = $written->source;
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            $this->lost[$path] = ($this->lost[$path] ?? false) || $entry->code->value === 'structure-unspellable';
        }
        $this->blocks($this->read->childList($tree), '', false);

        return $this->losses->losses === [] ? $written
            : new WriteResult($written->source, EntryOrder::sort($tree, [...$written->diagnostics, ...$this->losses->losses]));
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
            if (isset($this->leftOut[$here])) {
                continue;
            }
            if (!($this->lost[$here] ?? false) || $this->holdsWrittenBlocks($block)) {
                $this->block($block, $here, $onMarkerLine);
            }
            $onMarkerLine = false;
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

    private function block(Node $block, string $path, bool $onMarkerLine): void
    {
        // These write their source.
        if ($block instanceof BlockExtension || $block instanceof IncludeNode) {
            return;
        }
        if ($block instanceof Paragraph) {
            $this->paragraph($block, $path, $onMarkerLine);
        } elseif (!$this->read->holdsInlines($this->read->kind($block))) {
            $this->leaveOut($block, $path);
            $this->blocks(
                $this->read->childList($block),
                $path,
                $block instanceof ListItem || $block instanceof DefinitionDescription || $block instanceof Footnote
                    || ($onMarkerLine && $block instanceof Section),
            );
        }
        $caption = $this->read->node($block, 'caption');
        if ($caption instanceof Caption && !($this->lost[$path . '/caption'] ?? false)) {
            $this->caption($caption, $path . '/caption');
        }
    }

    /**
     * Records the paths of the blocks that `EmptyBodies` takes out of the start of the body `$node`.
     */
    private function leaveOut(Node $node, string $path): void
    {
        foreach ($this->blankBlocks->opening($node)->counts ?? [] as $count) {
            $path .= '/children/';
            for ($at = 0; $at < $count; $at++) {
                $this->leftOut[$path . $at] = true;
            }
            $path .= $count;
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
        $comments = [];
        $last = '';
        foreach ($this->codeRuns($this->written($this->read->childList($paragraph), $path)) as $at => $inline) {
            if ($this->isEmptyText($inline)) {
                $behindText = true;

                continue;
            }
            if ($last === '' && $this->isLeftOutBreak($inline, $at)) {
                continue;
            }
            if ($this->isUnwritten($inline)) {
                if (!$onMarkerLine || !($inline instanceof Ruby || $inline instanceof Link)) {
                    $lead->keepBlanks();
                }

                continue;
            }
            $isComment = $this->isLineComment($inline);
            if ($isComment && $behindText && !$lead->inComment() && $this->isEscaped($paragraph, $path, $isFirst)) {
                $lead->add('x');

                break;
            }
            $isFirst = false;
            if ($isComment && $lead->startsComment()) {
                $comments[$at] = $inline;
                $last = $at;
            } elseif ($lead->inComment()) {
                $spelled = $this->spelled($inline);
                if (trim(explode("\n", $spelled, 2)[0], " \t\r") !== '') {
                    // `JoinedTextLosses` reports the value of a comment that takes what stands behind it.
                    unset($comments[$last]);
                }
                $lead->add($spelled);
            } else {
                $lead->add($this->start($inline));
            }
            if ($lead->hasText()) {
                break;
            }
        }
        foreach ($comments as $at => $comment) {
            $this->loseNode($comment, $at);
        }
        if ($lead->isCutOff() || $this->blankBlocks->isBlankText($paragraph)) {
            $this->loseFields($paragraph, $path);
        }
    }

    /**
     * Whether `$inline` is a comment that takes the rest of its line; a block comment in a paragraph is written as one.
     */
    private function isLineComment(Node $inline): bool
    {
        return $inline instanceof Comment && $inline->form !== CommentForm::Braced;
    }

    /**
     * Whether `LeadBreaks` or `KeptNodes` leaves out this break.
     */
    private function isLeftOutBreak(Node $inline, string $path): bool
    {
        return $inline instanceof SoftBreak && ($this->lost[$path] ?? false);
    }

    /**
     * Whether the writer writes nothing for `$inline`, but keeps the blank lines behind it.
     */
    private function isUnwritten(Node $inline): bool
    {
        return $inline instanceof Link ? $this->read->writesNothing($inline) : $this->start($inline) === '';
    }

    private function isEmptyText(Node $inline): bool
    {
        return $inline instanceof Text && $inline->value === '';
    }

    /**
     * Whether the writer escapes a comment behind an empty text of `$paragraph`, so that its line is text.
     */
    private function isEscaped(Paragraph $paragraph, string $path, bool $isFirst): bool
    {
        $attributes = BraceBlock::of($paragraph, [], $this->read);

        return $attributes === '' ? $isFirst && $this->isOneLine($paragraph, $path)
            : isset($this->escapedLeads()[str_replace("\n", ' ', $attributes)]);
    }

    /**
     * The attribute lines of the source above an escaped comment, or above comments in front of one.
     *
     * @return array<string, true>
     */
    private function escapedLeads(): array
    {
        if ($this->escapedLeads !== null) {
            return $this->escapedLeads;
        }
        $this->escapedLeads = [];
        $above = '';
        foreach (explode("\n", $this->source) as $line) {
            $content = ltrim($line, " \t>");
            if ($above !== '' && str_starts_with($content, '\\' . Shape::LINE_COMMENT)) {
                // The attributes of an item and a note label can stand in front of those of the paragraph.
                $attributes = strstr($above, '{');
                for ($count = 0; $attributes !== false && $count < 16; $count++) {
                    $this->escapedLeads[$attributes] = true;
                    $attributes = strstr(substr($attributes, 1), '{');
                }
            }
            if (!str_starts_with($content, Shape::LINE_COMMENT)) {
                $above = str_ends_with($line, '}') ? $line : '';
            }
        }

        return $this->escapedLeads;
    }

    private function isOneLine(Paragraph $paragraph, string $path): bool
    {
        foreach ($this->codeRuns($this->written($this->read->childList($paragraph), $path)) as $at => $inline) {
            if (!$this->isLeftOutBreak($inline, $at) && str_contains($this->spelled($inline), "\n")) {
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
            $inline instanceof Text => $this->plain($inline->value),
            $inline instanceof CitationGroup => $this->plain($inline->raw),
            $inline instanceof Abbreviation => $this->plain($inline->key),
            $inline instanceof Ruby && $inline->pairs === [] => '',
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
        if ($this->isLineComment($inline)) {
            // The writer puts its value on one line.
            return ParagraphLead::COMMENT;
        }
        $start = $this->start($inline);
        if ($start !== 'x') {
            return $start;
        }
        $source = $this->read->inlineSourceText($inline);
        if ($source !== null) {
            return 'x' . $source;
        }
        $spelled = 'x';
        foreach (self::SPELLED_LISTS as $field) {
            foreach ($this->codeRuns($this->written($this->read->nodes($inline, $field) ?? [], '')) as $inner) {
                $spelled .= $this->spelled($inner);
            }
            $spelled .= 'x';
        }
        foreach ($this->spelledFields($inline) as $field) {
            $spelled .= $this->plain($this->read->string($inline, $field) ?? '') . 'x';
        }

        return $this->joinedLines($inline, $spelled);
    }

    private function plain(string $value): string
    {
        return str_replace(ParagraphLead::COMMENT, 'x', $value);
    }

    /**
     * The writer joins the blank lines of code, and a line of a verbatim span above its first blank line that would start
     * a comment.
     */
    private function joinedLines(Node $inline, string $spelled): string
    {
        if ($inline instanceof Code) {
            $spelled = (new CodeValue($spelled))->joined();
        } elseif (!$inline instanceof Math && !$inline instanceof RawInline && !$inline instanceof LiteralInline) {
            return $spelled;
        }
        $end = preg_match('/\n[ \t]*+\n/', $spelled, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : strlen($spelled);

        return preg_replace('/\n(?=[ \t]*+%%)/', ' ', substr($spelled, 0, $end)) . substr($spelled, $end);
    }

    /**
     * `$inlines` with one code span for each run of them, as the writer joins them up to one with attributes.
     *
     * @param iterable<string, \MarkupCarve\Carve\Ast\Node> $inlines
     *
     * @return iterable<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function codeRuns(iterable $inlines): iterable
    {
        $first = null;
        $from = '';
        $value = '';
        foreach ($inlines as $at => $inline) {
            if ($inline instanceof Code) {
                $from = $first === null ? $at : $from;
                $first ??= $inline;
                $value .= $inline->value;
                if (BraceBlock::of($inline) === '') {
                    continue;
                }
            }
            if ($first !== null) {
                yield $from => $this->read->withValue($first, $value);

                $first = null;
                $value = '';
            }
            if (!$inline instanceof Code) {
                yield $at => $inline;
            }
        }
        if ($first !== null) {
            yield $from => $this->read->withValue($first, $value);
        }
    }

    /**
     * A reference writes its key, unless the content is the key, and not what the key resolves to.
     *
     * @return array<string>
     */
    private function spelledFields(Node $inline): array
    {
        if (!$this->read->has($inline, 'key')) {
            return self::SPELLED_FIELDS;
        }
        $isContentKey = in_array($this->read->string($inline, 'refForm'), Position::CONTENT_KEYS, true);

        return array_diff(self::SPELLED_FIELDS, self::TARGETS, $isContentKey ? ['key'] : []);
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
                $held = $this->written($this->read->childList($inline), $here);

                yield from $this->isSettled ? $this->withoutLeadingBlanks($held) : $held;
            } elseif ($inline instanceof InlineExtension && !$this->read->spellsExtension($inline)) {
                yield from $this->written($this->read->writtenFallback($inline), $here, 'fallback');
            } elseif ($inline instanceof Link || $this->isEmptyText($inline) || !$this->read->writesNothing($inline)) {
                yield $here => $inline;
            }
        }
    }

    /**
     * @param iterable<string, \MarkupCarve\Carve\Ast\Node> $inlines
     *
     * @return iterable<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function withoutLeadingBlanks(iterable $inlines): iterable
    {
        $isLead = true;
        foreach ($inlines as $at => $inline) {
            if ($isLead && $inline instanceof SoftBreak) {
                continue;
            }
            if ($isLead && $inline instanceof Text) {
                $inline = $this->read->withValue($inline, ltrim($inline->value, " \t\r\n"));
            }
            $isLead = $isLead && $this->isEmptyText($inline);

            yield $at => $inline;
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
