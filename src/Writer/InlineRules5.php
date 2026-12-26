<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;

/**
 * @internal
 */
trait InlineRules5
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_MENTION_TAG = [NodeType::Mention, NodeType::Tag];

    /**
     * C2-W-125 case six: the glued backtick takes its backslash in every write of the rounds, their trials too
     * (carve-js `escapeGluedBacktick`). The trace records that its write placed this or a text prefix.
     *
     * @param string $prefix
     * @param string $value
     * @param mixed $before
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private static function traceGluedTick(string $prefix, string $value, mixed $before, Context $c): void
    {
        if ($prefix !== '' && $c->writerState?->repairTrace !== null) {
            $c->writerState->repairTrace->repaired = true;
        }
        if ($prefix === '' && self::gluesTick($value, $before)) {
            $c->writerState?->repairTrace?->escapeAt($c->textPath, 0);
        }
    }

    /**
     * C2-W-117: outside a cell a line feed in text reads back as a soft break, so the value does not survive.
     *
     * @return string The blank line in front of the text: the first text of a document that would open a block stands
     *   below one (C2-W-005).
     */
    private function reportLineFeed(string $value, Context $c): string
    {
        if ($c->inCell || !str_contains($value, "\n")) {
            return '';
        }
        $opens = $value[0] === "\n" && $c->lineStart && $c->last === -1 && in_array($c->owner, ['top', 'quote'], true)
            && $this->opensBlockBare($value, $c->owner);
        $this->w->lose($c->textPath, 'text', $opens ? null : 'value');

        return $opens && $c->textPath === '/children/0/children/0' ? "\n" : '';
    }

    /**
     * C2-W-088: whether the bare text reads as another block, so that the node is lost. A table, a rule and a comment
     * lose the value alone, and a quote holds no definitions.
     */
    private function opensBlockBare(string $value, string $owner): bool
    {
        $type = ((new ReadbackParse())->tree($value . "\n")->children[0] ?? null)?->type();

        return match ($type) {
            null, NodeType::Paragraph, NodeType::Table, NodeType::ThematicBreak, NodeType::Comment => false,
            NodeType::Footnote, NodeType::LinkReferenceDefinition => $owner === 'top',
            default => true,
        };
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    private function text(array $nodes, int $at, Context $c, int $next): string
    {
        $node = $nodes[$at];
        $before = $nodes[$at - 1] ?? null;
        $value = $this->read->value($node);
        if ($c->lineStart) {
            $this->reportLeadingValueLoss($value, $c, $next);
        }
        $blank = $this->reportLineFeed($value, $c);
        $value = $this->trimLineEnd($value, $c, $next);
        $length = strlen($value);
        $prefix = ($before !== null || $c->last === Atom::CLOSE_CODE) && !isset($c->markTexts[$c->textPath])
            ? $this->textPrefixAfter($value, $c, $nodes, $at) : '';

        if ($c->writerState?->repairTrace !== null) {
            self::traceGluedTick($prefix, $value, $before, $c);
        } elseif ($prefix !== '' || self::gluesTick($value, $before)) {
            $this->w->text->unrecorded = true;
        }
        $this->textPrefix = strlen($prefix);
        $this->textValue = $value;
        $following = $nodes[$at + 1] ?? null;
        $c->nextSmart = $following instanceof SmartPunctuation ? $following->source : '';
        $c->extensionNext = $this->extensionBehindColon($nodes, $at);

        $label = $this->w->labelEscapes[$c->textPath] ?? [];
        $taken = $this->takenByPrefix($c, $length - strlen($value));
        $c->fragmentFrom += $taken;
        if ($this->w->planMode) {
            $c->pairEscapes = ($this->w->planEscapes[$c->textPath] ?? []) + $label;
            $written = $this->w->text->escape($value, $c, $next);
            $c->pairEscapes = [];
        } else {
            $c->labelEscapes = $label;
            try {
                $pairBefore = $before instanceof Node ? $this->read->pairBoundary($before)[1] : null;
                $written = $this->w->text->escapePairs($value, $c, $next, $pairBefore);
            } finally {
                $c->labelEscapes = [];
            }
        }
        $c->fragmentFrom -= $taken;
        if ($this->w->labelProbe !== null) {
            $this->w->labelProbe[$c->textPath] = LeafExtension::escapedOffsets($value, $written);
        }

        $c->nextSmart = '';
        $c->extensionNext = null;

        return $blank . $prefix . $written;
    }

    /**
     * The offsets of the rounds count the characters that the prefix of the text took.
     */
    private function takenByPrefix(Context $c, int $taken): int
    {
        return $c->writerState?->repairTrace === null ? 0 : $taken;
    }

    /**
     * C2-I-129: the extension behind the text at `$at`, past braced comments and nodes the writer spells nothing for,
     * where the text ends in a colon.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    private function extensionBehindColon(array $nodes, int $at): ?InlineExtension
    {
        if (!str_ends_with($this->read->value($nodes[$at]), Atom::COLON)) {
            return null;
        }
        $empty = null;
        do {
            $next = $nodes[++$at] ?? null;
            $empty ??= $next instanceof InlineExtension ? $next : null;
        } while ($this->read->standsBetween($next));

        // Text behind an extension with an empty fallback can complete a form too.
        return $next instanceof InlineExtension ? $next : $empty;
    }

    /**
     * C2-W-022: no space or tab of text stands at the end of a line.
     */
    private function trimLineEnd(string $value, Context $c, int $next): string
    {
        if (($next === 10 && !$c->bareBreaks) || ($next === -1 && !$c->openEnd)) {
            return $this->trimLine($value, $c->inCell || $c->inSnippet);
        }

        return $value;
    }

    /**
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    private function textPrefixAfter(string &$value, Context $c, array $nodes, int $at): string
    {
        $before = $nodes[$at - 1] ?? null;
        $prefix = '';
        // C2-W-125 case six: a name character behind a mention or a tag would lengthen its name. Stage B group writes
        // leave an underscore bare so the ordered repair can choose the escape from its read-back. Hyphen and dot
        // stay in the local candidate: their name-boundary repair also participates in the block-level bulk choice.
        if (
            $before instanceof Node && $this->read->isAny($before, self::KINDS_MENTION_TAG) && $value !== ''
            && ($value[0] !== Position::DEFER_AFTER_NAME || !$this->w->text->group->active())
            && str_contains(Position::DEFER_AFTER_NAME . Atom::NAME_TRIM, $value[0])
            && self::lengthens($this->read->string($before, $before instanceof Tag ? 'name' : 'target') ?? '', $nodes, $at)
        ) {
            $prefix = '\\' . $value[0];
            $value = substr($value, 1);
            $c->here += $c->here >= 0 ? 1 : 0;
            $c->last = Chars::at($prefix, 1);
            $c->lineStart = false;
        }
        // C2-I-117: an exact sign node needs an escaped run neighbor in the following text.
        $sign = $before instanceof SmartPunctuation ? $this->read->string($before, 'source') : null;
        $neighbors = match ($sign) {
            '+-' => '+-',
            '!=', '<=', '>=' => '<>=!',
            default => '',
        };
        if ($neighbors !== '' && $value !== '' && str_contains($neighbors, $value[0])) {
            $prefix .= '\\' . $value[0];
            $value = substr($value, 1);
            $c->here += $c->here >= 0 ? 1 : 0;
            $c->last = Chars::at($prefix, strlen($prefix) - 1);
        }
        $prefix .= $this->smartClosingAngle($value, $c, $before instanceof SmartPunctuation ? $before : null);
        // C2-W-094: a parenthesis glued behind a closing bracket would read as a link tail, unless that bracket ends a
        // full or collapsed reference, a footnote reference or an inline footnote with no unmatched opener, which take no
        // tail (C2-I-066, C2-I-072).
        if ($c->last === Atom::CLOSE_CODE && str_starts_with($value, Atom::TAIL) && $this->tailCanFollow($before) && self::tailCloses($c)) {
            $prefix .= '\\(';
            $value = substr($value, 1);
            $c->here += $c->here >= 0 ? 1 : 0;
            $c->last = 0x28;
        }

        return $prefix;
    }

    private function smartClosingAngle(string &$value, Context $c, ?SmartPunctuation $before): string
    {
        if (
            $before === null || ($value[0] ?? '') !== Atom::ARROW_RIGHT
            || !in_array($before->kind, [
                SmartPunctuationKind::EmDash,
                SmartPunctuationKind::EnDash,
                SmartPunctuationKind::LessThanOrEqual,
            ], true)
        ) {
            return '';
        }
        $value = substr($value, 1);
        $c->here += $c->here >= 0 ? 1 : 0;
        $c->last = Atom::ANGLE_END_CODE;

        return '\\>';
    }

    /**
     * Whether a link tail can follow the closing bracket that ends the written form of `$before`.
     */
    private function tailCanFollow(?Node $before): bool
    {
        if (!$before instanceof Node) {
            return true;
        }

        return match ($this->read->kind($before)) {
            // C2-I-066: the bracket of an inline extension is no link text, so no tail follows it.
            NodeType::FootnoteRef, NodeType::InlineExtension => false,
            NodeType::InlineFootnote => !$this->w->text->group->active() && $this->noteTakesTail($before),
            NodeType::Link, NodeType::Image => !$this->read->has($before, 'key') || $this->read->string($before, 'refForm') === 'shortcut',
            default => true,
        };
    }

    /**
     * C2-I-089, C2-W-094: only an unmatched text opener can take the note's closer and form a link with the tail.
     */
    private function noteTakesTail(Node $note): bool
    {
        $open = $nested = $paired = [];
        $deepest = 0;
        $walk = ['followed' => [], 'last' => null];
        $this->pairWalk($this->read->childList($note), '', $open, $nested, $paired, [], false, $deepest, $walk);

        return $open !== [];
    }

    /**
     * C2-I-066 to C2-I-069: whether the `(` of the text at `$c->here` opens a link tail that closes on its line; where
     * the leaf's offsets are unknown, it may.
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private static function tailCloses(Context $c): bool
    {
        return $c->flat === null || $c->here < 0 || AltSource::tailEnd($c->flat, $c->here) >= 0;
    }

    /**
     * C2-I-092: whether the name a reader takes from the name and the text behind it is longer than the name. A name is
     * runs of letters, digits, `_` and `-` joined by single dots, and a trailing dot or hyphen is text.
     *
     * @param string $name
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     *
     * @return bool
     */
    private static function lengthens(string $name, array $nodes, int $at): bool
    {
        $whole = $name;
        while (($text = $nodes[$at++] ?? null) instanceof ReadonlyText) {
            $whole .= $text->value;
            if ($text->attrs !== null || $text->lang !== null) {
                break;
            }
        }
        $run = strspn($whole, Tables::SIGIL_MENTION_CHARS . Atom::JOINER);
        if ($run < strlen($whole) && Text::endsNoName(Chars::at($whole, $run))) {
            return true;
        }

        return self::nameEnd($whole) > strlen($name);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param string $slot
     *
     * @return string
     */
    private function children(Node $node, string $path, Context $c, int $next, string $slot = 'children'): string
    {
        $nodes = $this->read->nodes($node, $slot) ?? $this->read->childList($node);
        if ($slot === 'fallback' && $this->read->nodes($node, 'fallback') === null) {
            $slot = 'children';
        }

        return $this->content($nodes, $path . '/' . $slot, $c, $next);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param mixed $before
     *
     * @return string|null
     */
    private function own(Node $node, ?NodeType $type, string $path, Context $c, int $next, mixed $before): ?string
    {
        if ($type === NodeType::Ruby) {
            return $this->ruby($node, $path, $c, $before);
        }
        if ($type === NodeType::SoftBreak) {
            $c->runLog[] = new RunEntry($path, "\n", 1, [], '');
        }
        if ($type !== null && isset(self::PAIRED[$type->value])) {
            return $this->paired($node, $type, $path, $c, $next);
        }
        if ($type !== null && isset(self::BRACED[$type->value])) {
            return $this->braced($node, self::BRACED[$type->value], $path, $c);
        }
        // The most common node with content, ahead of the field spellings it is none of.
        if ($type === NodeType::Link) {
            return $this->link($node, $path, $c);
        }

        return $this->spelledFromFields($node, $type, $path, $c, $next) ?? $this->spelledWithContent($node, $type, $path, $c, $next);
    }

    private function spellsBareBreak(Context $c): bool
    {
        // C2-I-024, C2-W-005: a line comment would take the backslash.
        if ($c->hardLines && $this->before instanceof Comment) {
            return true;
        }

        // C2-W-080: a bare newline would trim text blanks.
        return $c->bareBreaks && !$c->lineStart && !in_array($c->last, [9, 32], true);
    }

    /**
     * C2-W-116: the nodes whose one spelling is made of their fields.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next First character written behind the node, -1 at the end of the content.
     *
     * @return string|null
     */
    private function spelledFromFields(Node $node, ?NodeType $type, string $path, Context $c, int $next): ?string
    {
        if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
            $this->loseBreakInLine($type, $path, $c, $next);

            return $type === NodeType::SoftBreak ? $this->softBreak($c) : $this->hardBreak($c);
        }

        return match ($type) {
            NodeType::FootnoteRef => $this->footnoteRef($this->read->str($node, 'key'), $path, $c),
            NodeType::Symbol => $this->sigil(NodeType::Symbol, $path, $next, Atom::COLON
                . ($this->read->str($node, 'name')) . Atom::SYMBOL_END),
            NodeType::Tag => $this->sigil(NodeType::Tag, $path, $next, Atom::TAG . ($this->read->str($node, 'name'))),
            NodeType::NonBreakingSpace => $this->noBreakSpace($path, $c, $next),
            NodeType::SmartPunctuation => $this->smart($node, $path),
            // C2-W-116: the mark of a caption number (C2-B-150); its number is a resolution result.
            NodeType::CaptionNumber => '#',
            NodeType::Mention => $this->sigil(NodeType::Mention, $path, $next, $this->mention($node, $path)),
            NodeType::Xref => $this->xref($node, $path),
            NodeType::Abbreviation => $this->abbreviation($node, $path),
            default => $this->atom($node),
        };
    }

    private function softBreak(Context $c): string
    {
        // The comment of a cell may end in a backslash, which is no hard break.
        return $c->inCell && $this->before instanceof Comment ? ' ' : "\n";
    }

    private function hardBreak(Context $c): string
    {
        if ($c->heldBreaks) {
            return '\\ ';
        }

        return $this->spellsBareBreak($c) ? "\n" : "\\\n";
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string|null
     */
    private function spelledWithContent(Node $node, ?NodeType $type, string $path, Context $c, int $next): ?string
    {
        return match ($type) {
            NodeType::Link => $this->link($node, $path, $c),
            NodeType::Image => $this->image($node, $path, $c),
            NodeType::Span => $this->bracketed(Atom::OPEN, $node, $path, $c),
            NodeType::InlineFootnote => $this->bracketed(Atom::NOTE, $node, $path, $c),
            NodeType::Code => $this->spanValue($node, $path, $c, ''),
            NodeType::LiteralInline => $this->spanValue($node, $path, $c, Atom::LITERAL),
            NodeType::Math => $this->spanValue($node, $path, $c, $this->read->bool($node, 'display') === true ? Atom::DISPLAY : Atom::MATH),
            NodeType::RawInline => $this->spanValue($node, $path, $c, '') . Position::RAW_SUFFIX . $this->read->str($node, 'format') . '}',
            NodeType::Autolink => $this->autolink($node, $path, $c),
            NodeType::Comment => $this->comment($node, $path, $c, $next),
            NodeType::CriticComment => $this->criticComment($node, $path, $c),
            default => $this->extensionOrCitation($node, $type, $path, $c, $next),
        };
    }

    /**
     * C2-A-175: ruby has no spelling; it is each base with its annotation in parentheses.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param mixed $before
     *
     * @return string
     */
    private function ruby(Node $node, string $path, Context $c, mixed $before): string
    {
        $this->w->lose($path, 'ruby', null);
        $out = '';
        $inBracket = $c->inBracket;
        // Each base and annotation is written as content of its own. The first base shares the paired-mark boundary
        // with a paired node immediately before the ruby; a bracket around the ruby still reaches its text (C2-W-125).
        $beforeType = $this->read->kind($before instanceof Node ? $before : null);
        // A mark that starts the first base follows the text in front of the ruby, which decides whether it can open
        // (C2-I-047).
        $last = $c->last;
        foreach ($this->read->nodes($node, 'pairs') ?? [] as $k => $pair) {
            $base = $this->read->nodes($pair, 'base') ?? [];
            $annotation = $this->read->nodes($pair, 'annotation') ?? [];
            $first = $this->read->kind($base[0] ?? null);
            $c->last = $k === 0 && $first !== null && isset(self::PAIRED[$first->value]) ? $last : 0;
            if (
                $k === 0 && $beforeType !== null && ($base[0] ?? null) !== null
                && $beforeType === $this->read->kind($base[0])
                && $this->read->childList($before instanceof Node ? $before : null) !== []
                && isset(self::PAIRED[$beforeType->value])
            ) {
                $c->last = ord(self::PAIRED[$beforeType->value]);
            }
            $out .= $this->content($base, $path . '/pairs/' . $k . '/base', $c, 0x28) . '(';
            $c->last = 0;
            $out .= $this->enclosed($annotation, $path . '/pairs/' . $k . '/annotation', $c, 0x29) . ')';
        }
        $c->inBracket = $inBracket;
        $this->moved($c, $out);

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string|null
     */
    private function extensionOrCitation(Node $node, ?NodeType $type, string $path, Context $c, int $next): ?string
    {
        if ($type === NodeType::InlineExtension) {
            return $this->extension($node, $path, $c, $next);
        }

        return $type === NodeType::CitationGroup ? $this->citations($node, $path) : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $field
     * @param string $default
     *
     * @return string
     */
    public static function strOr(Node $node, string $field, string $default): string
    {
        return (new NodeRead())->string($node, $field) ?? $default;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $field
     *
     * @return string
     */
    public static function str(Node $node, string $field): string
    {
        return (new NodeRead())->string($node, $field) ?? '';
    }

    /**
     * Whether the pair takes its bare form. A form `Writer\Check` decided stands for the content, and the neighbors as
     * written still brace the bare form, which the write reports as glued (carve-js `gluedPart`). Without one the pair
     * is braced inside its own kind, for its content, or for its neighbors.
     *
     * @param mixed $form
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param bool $inside
     * @param string $inner
     * @param array{int, int} $around The characters before and after the pair.
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private function bareForm(
        mixed $form,
        array $children,
        NodeType $type,
        bool $inside,
        string $inner,
        array $around,
        string $path,
        Context $c,
    ): bool {
        $mark = self::PAIRED[$type->value] ?? '';
        if (is_bool($form)) {
            if ($form) {
                return false;
            }
            if ($this->bareFits($inner, $mark, $around[0], $around[1])) {
                return true;
            }
            // C2-I-047, C2-I-048: beside a word character no bare mark opens or closes, whatever the content is.
            if (!Chars::isWord($around[0]) && !Chars::isWord($around[1]) && $this->escapedBraceBeforeEndMark($inner, $mark)) {
                return true;
            }
            $this->w->text->group->note($path);

            return false;
        }

        return !$inside && !$this->holdsKind($children, $type)
            && !$this->holdsMark($children, $mark, true, $path . '/children', $this->bracedPaired, bareBreaks: $c->bareBreaks)
            && $this->transparentCommentFlanksAllowBare($children, $mark)
            && self::bareFits($inner, $mark, $around[0], $around[1]);
    }

    /**
     * C2-W-069, C2-W-070: emphasis and strong, bare where that reads back and braced otherwise.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    private function paired(Node $node, NodeType $type, string $path, Context $c, int $next): string
    {
        $mark = (string)self::bareMark($type->value);
        $children = $this->read->childList($node);
        if ($this->read->holdNothing($children)) {
            $this->w->lose($path, $type->value, null);
            (new HeldExtensions($this->read))->lose($this->w, $node, $path);

            return '';
        }
        // C2-I-026 also hides comments outside the pair when testing its delimiters.
        $hidden = $this->isBracedComment($children[0]) && $this->visibleChildPastComments($children, true) === null;
        $prev = $hidden || $this->isFlankPast($this->commentBefore, $this->visibleLast, $mark) ? $this->visibleLast : $c->last;
        if ($hidden || $this->isFlankPast($this->commentBehind, $this->visibleNext, $mark)) {
            $next = $this->visibleNext;
        }
        // The attached attribute block immediately follows this closer; the next sibling follows the block.
        if (BraceBlock::of($node) !== '') {
            $next = Marks::LBRACE_CODE;
        }
        $c->last = ord($mark);
        $c->lineStart = false;
        $open = $c->open;
        $marks = $c->marks;
        $c->open[$type->value] = ($c->open[$type->value] ?? 0) + 1;
        $c->marks .= $mark;
        $spanTexts = $c->spanTexts;
        // Only the escape decisions read the facts, and a traced write spells its texts bare.
        if ($c->writerState?->repairTrace === null) {
            $braced = isset($open[$type->value])
                || $this->bracedAlways($node, $prev, $next, $path . '/children', $this->bracedPaired, $c->bareBreaks);
            // A span not braced whatever its texts is written bare; where it still takes the braced form, the
            // read-back reports a closer its texts left bare (C2-W-069, C2-W-125).
            $behind = $braced ? Marks::RBRACE_CODE : $next;
            $this->noteSpanTexts($children, $path . '/children', $mark, $c, $braced, $behind);
        }
        $inner = $this->enclosed($children, $path . '/children', $c, ord($mark));
        $c->spanTexts = $spanTexts;
        $c->open = $open;
        $c->marks = $marks;
        $visibleInner = $this->w->repairTrace?->source($inner) ?? $inner;
        $form = $this->w->checkForms[$path] ?? null;
        $bare = $this->bareForm($form, $children, $type, isset($open[$type->value]), $visibleInner, [$prev, $next], $path, $c)
            && !(new UnescapedMarks($this->w->compare))->closeEarly($node, $type, $visibleInner, $mark);
        if ($bare) {
            if ($this->w->plan !== null) {
                $this->w->planForms[$path] = false;
            }
            unset($this->bracedPaired[$path]);

            return $mark . $inner . $mark;
        }
        $this->bracedPaired[$path] = true;
        if ($this->w->plan !== null) {
            $this->w->planForms[$path] = true;
        }

        return '{' . $mark . $inner . $mark . '}';
    }

    /**
     * Whether the character past a comment beside the pair is a flank of it. Marks with a comment between them are no run
     * (C2-I-049).
     */
    private function isFlankPast(bool $comment, int $visible, string $mark): bool
    {
        return $comment && $visible !== ord($mark);
    }

    /**
     * The facts the escape of `{` reads in the text children of a span, which have no place in the flattened leaf.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     * @param string $mark
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param bool $braced Whether the span is written braced whatever its escapes.
     * @param int $next The character behind the span's bare closer.
     *
     * @return void
     */
    private function noteSpanTexts(
        array $children,
        string $path,
        string $mark,
        Context $c,
        bool $braced = true,
        int $next = Marks::RBRACE_CODE,
    ): void {
        $last = count($children) - 1;
        foreach ($children as $k => $child) {
            if ($child instanceof ReadonlyText) {
                $c->spanTexts[$path . '/' . $k] = [$mark, $k < $last, $k > 0, $braced, $next, $children, $k + 1];
            }
        }
    }

    /**
     * C2-I-047 to C2-I-050: the bare marks open and close at their places and are no run.
     *
     * @param string $inner
     * @param string $mark
     * @param int $prev
     * @param int $next
     *
     * @return bool
     */
    private function bareFits(string $inner, string $mark, int $prev, int $next): bool
    {
        if (
            $inner === '' || $inner[0] === $mark || ($inner[strlen($inner) - 1] === $mark
            && !self::bracedOpenerEnd($inner) && !$this->escapedMarkEnd($inner))
        ) {
            return false;
        }
        $first = Chars::at($inner, 0);
        $last = Chars::before($inner, strlen($inner));
        if (
            !Marks::canOpen($prev, $first) || !Marks::canClose($last, $next)
            || Chars::isGlue($first) || $first === Atom::ESCAPE_CODE && ($inner[1] ?? '') === ' '
        ) {
            return false;
        }
        if ($prev === ord($mark) || $next === ord($mark) || Chars::isGlue($next)) {
            return false;
        }

        // An even run spells escaped backslashes and leaves the closer active.
        $slashes = 0;
        for ($i = strlen($inner) - 1; $i >= 0 && $inner[$i] === Atom::ESCAPE; $i--) {
            $slashes++;
        }

        return $slashes % 2 === 0;
    }

    private function escapedMarkEnd(string $inner): bool
    {
        $slashes = 0;
        for ($at = strlen($inner) - 2; $at >= 0 && $inner[$at] === Atom::ESCAPE; $at--) {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    private function escapedBraceBeforeEndMark(string $inner, string $mark): bool
    {
        $end = strlen($inner) - 1;
        if ($end < 2 || $inner[$end] !== $mark || $inner[$end - 1] !== Marks::LBRACE) {
            return false;
        }
        $slashes = 0;
        for ($at = $end - 2; $at >= 0 && $inner[$at] === Atom::ESCAPE; $at--) {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    /**
     * C2-I-026, C2-W-069: a braced comment does not supply a flank for a bare pair mark. The source spelling of
     * the comment ends in `}`, which would otherwise hide whitespace or a mark on the visible child beside it.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $mark
     *
     * @return bool
     */
    private function transparentCommentFlanksAllowBare(array $children, string $mark): bool
    {
        return $this->commentFlankAllowsBare($children, $mark, true)
            && $this->commentFlankAllowsBare($children, $mark, false);
    }

    /**
     * A visible child is the first one past any transparent comments at an edge of a paired span.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param bool $leading
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function visibleChildPastComments(array $children, bool $leading): ?Node
    {
        $count = count($children);
        for ($offset = 0; $offset < $count; $offset++) {
            $node = $children[$leading ? $offset : $count - $offset - 1];
            if (!$this->isBracedComment($node)) {
                return $node;
            }
        }

        return null;
    }
}
