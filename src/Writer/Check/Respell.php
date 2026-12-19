<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * The respelling of a node that did not read back (C2-W-088, C2-W-125), a port of carve-js write-check.ts:
 * `respell`, the 26 `RESPELL_STEPS` in their order, and the probes of a content on its own.
 *
 * @internal
 */
final class Respell
{
    use RespellProbes;
    use RespellCrossings;
    use RespellStageB;

    /**
     * The rounds of one probe: past it, the step runs again in the next round of the writer.
     *
     * @var int
     */
    private const MAX_PROBE_ROUNDS = 32;

    /**
     * The inlines behind a node that a probe across its closing mark reads, at most.
     *
     * @var int
     */
    private const MAX_ACROSS = 16;

    /**
     * The openers of a construct that can run on over a closing mark.
     *
     * @var string
     */
    private const ACROSS_OPENERS = '[`<{$:';

    /**
     * The nodes spelled with one mark before and one after their content, or with a brace around those marks.
     *
     * @var array<string, true>
     */
    private const PAIRED_MARKS = Marks::NODES + [NodeType::Link->value => true];

    /**
     * The step names of `RESPELL_STEPS`, in carve-js order. Steps that carve-js writes as an arrow keep a name here.
     *
     * @var list<string>
     */
    public const STEPS = [
        'braceAtContentEnd', 'escapeBefore', 'markAtContentEdgeForm', 'contentBraceBeforeStart', 'contentStart',
        'footnoteBrace', 'contentConstruct', 'escapeContentOpener', 'escapeAcrossCloser', 'escapeInside',
        'escapeCloserBeforeBrace', 'unclosedBrackets', 'escapeAfter', 'contentLine', 'escapeOwnerBrackets',
        'ownerMark', 'otherFormStep', 'escapeBefore', 'escapeInside', 'inContent', 'escapeLoneBracket',
        'escapeTextNote', 'keyCaret', 'inContentAlone', 'noteCaret', 'escapeAttributeKey',
    ];

    public function __construct(private readonly Check $c)
    {
    }

    /**
     * The node `es[i]` did not read back. The ways to make it form are tried one per round (C2-W-088).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    public function respell(array $es, int $i): bool
    {
        if ($this->c->stageB) {
            return $this->tableRepair($es, $i);
        }
        $e = $es[$i];
        // A node that the writer reported as lost when it wrote it reads back as something else (C2-W-124).
        if ($this->c->w->isLost($e) || $this->c->compare()->holdsLostBreak($e)) {
            return false;
        }
        // Its escapes would only serve a node around it, and none can form (carve#6543).
        if ($this->noneForms($e)) {
            $this->c->losses[] = [$e, null];

            return false;
        }
        $id = spl_object_id($e);
        $attempt = $this->c->w->attempts[$id] ?? new Attempt(0, [], $e);
        $this->c->w->attempts[$id] = $attempt;
        $before = count($this->c->escapes);
        $stepsCount = count(self::STEPS);
        while ($attempt->step < $stepsCount) {
            $step = self::STEPS[$attempt->step++];
            if (!$this->step($step, $es, $i, $attempt)) {
                continue;
            }
            $escapesCount = count($this->c->escapes);
            for ($at = $before; $at < $escapesCount; $at++) {
                $escape = $this->c->escapes[$at];
                $attempt->escapes[] = $escape;
                if ($this->isTrial($step, $escape)) {
                    $this->addTrial($step, $escape, $e);
                }
            }
            // A deferred escape can leave another opener for the next round.
            if ($step === 'escapeContentOpener') {
                $attempt->step--;
            }

            return true;
        }
        $this->c->losses[] = [$e, null];

        return false;
    }

    /**
     * @param string $step
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Attempt $attempt
     * @param int $i
     */
    private function step(string $step, array $es, int $i, Attempt $attempt): bool
    {
        $e = $es[$i];

        return match ($step) {
            'braceAtContentEnd' => $this->braceAtContentEnd($e),
            'escapeBefore' => $this->escapeBefore($es, $i),
            'markAtContentEdgeForm' => $this->c->compare()->markAtContentEdge($e) && $this->otherForm($es, $i, $attempt),
            'contentBraceBeforeStart' => $this->contentBraceBeforeStart($e),
            'contentStart' => $this->escapeContentStart($e),
            'footnoteBrace' => $this->escapeFootnoteBrace($e),
            'contentConstruct' => $this->escapeContentConstruct($e),
            'escapeContentOpener' => $this->escapeContentOpener($e),
            'escapeAcrossCloser' => $this->escapeAcrossCloser($es, $i),
            'escapeInside' => $this->escapeInside($es, $i),
            default => $this->stepMiddle($step, $es, $i, $attempt),
        };
    }

    /**
     * @param string $step
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Attempt $attempt
     * @param int $i
     */
    private function stepMiddle(string $step, array $es, int $i, Attempt $attempt): bool
    {
        $e = $es[$i];
        $compare = $this->c->compare();

        return match ($step) {
            'escapeCloserBeforeBrace' => $this->escapeCloserBeforeBrace($es, $i),
            // C2-W-125: case five precedes case six, so a lone `[` of the content is escaped before the text behind.
            'unclosedBrackets' => !$compare->readsOtherBracketConstruct($es, $i) && $compare->escapeUnclosedBrackets($e),
            'escapeAfter' => $this->escapeAfter($es, $i),
            'contentLine' => $compare->escapeContentLine($e),
            'escapeOwnerBrackets' => $this->escapeOwnerBrackets($es, $i),
            'ownerMark' => $this->escapeOwnerMark($e),
            'otherFormStep' => $compare->hasOtherForm($e) && $this->otherForm($es, $i, $attempt),
            'inContent' => $compare->escapeInContent($e),
            'escapeLoneBracket' => $this->escapeLoneBracket($es, $i),
            default => $this->stepLast($step, $es, $i, $attempt),
        };
    }

    /**
     * @param string $step
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Attempt $attempt
     * @param int $i
     */
    private function stepLast(string $step, array $es, int $i, Attempt $attempt): bool
    {
        $e = $es[$i];

        return match ($step) {
            'escapeTextNote' => $this->escapeTextNote($es, $i),
            'keyCaret' => $this->escapeKeyCaret($e),
            'inContentAlone' => $this->inContentAlone($es, $i, $attempt),
            'noteCaret' => $this->escapeNoteCaret($e),
            'escapeAttributeKey' => $this->escapeAttributeKey($es, $i),
            default => false,
        };
    }

    /**
     * Records the escape a step asked for as a trial, with what the round needs to know of it.
     */
    private function addTrial(string $step, Escape $escape, Node $e): void
    {
        $this->c->trials[] = $escape;
        if ($step === 'contentStart') {
            Check::add($this->c->leadTrials, $escape);
        }
        if (self::stopsCodeSpan($step, $escape)) {
            Check::add($this->c->codeTrials, $escape);
            // C2-W-088: a run behind the node's closer closes a code span opened in the content; it opens none.
            if ($step === 'escapeAcrossCloser' && !in_array($escape->node, Compare::textsBelow($e, true), true)) {
                Check::add($this->c->codeClosers, $escape);
            }
        }
    }

    /**
     * The other spelling of `es[i]`, without the escapes the steps before asked for.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Attempt $attempt
     * @param int $i
     */
    private function otherForm(array $es, int $i, Attempt $attempt): bool
    {
        foreach ($attempt->escapes as $escape) {
            $this->c->retracted[] = $escape;
            $this->c->compare()->mark($escape->node, $escape->at, false);
        }
        $attempt->escapes = [];
        $this->c->compare()->changeForm($es[$i]);

        return true;
    }

    /**
     * Whether the escape a step asked for is a C2-W-125 trial, which the round tests on its own and which gives no kind.
     */
    private function isTrial(string $step, Escape $escape): bool
    {
        return $step !== 'escapeLoneBracket' && $step !== 'escapeOwnerBrackets' && !Check::has($this->c->reported, $escape);
    }

    /**
     * C2-W-088: a backtick that a probe of the content escapes can open a code span the tree does not hold.
     */
    private static function stopsCodeSpan(string $step, Escape $escape): bool
    {
        return in_array($step, ['escapeAcrossCloser', 'contentConstruct', 'escapeInside'], true)
            && (($escape->node->value ?? '')[$escape->at] ?? '') === Atom::TICK;
    }

    private function braceAtContentEnd(Node $node): bool
    {
        // Case one leads only when this parse formed no node of this kind.
        foreach ($this->c->parsed as $candidate) {
            if ($candidate->kind !== NodeType::Text) {
                return false;
            }
        }

        return $this->c->compare()->escapeOpeningBrace($node);
    }

    private function contentBraceBeforeStart(Node $node): bool
    {
        $mark = Compare::CLOSING_MARKS[$node->type] ?? null;
        $first = $node->children()[0] ?? null;

        // C2-W-125: case one precedes the content-start trial where both could form this node.
        return $mark !== null && $first?->kind === NodeType::Text && str_starts_with($first->value ?? '', $mark)
            && $this->c->compare()->escapeOpeningBrace($node);
    }

    /**
     * C2-W-125, case nine: the braced opener of `es[i]` reads as the key of a valid attribute block (C2-I-043).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeAttributeKey(array $es, int $i): bool
    {
        $first = $es[$i]->children()[0] ?? null;
        if ($first?->kind !== NodeType::Text) {
            return false;
        }
        $value = $first->value ?? '';
        $equals = strspn($value, Tables::ATTR_KEY_REST);
        if (($value[$equals] ?? '') !== Marks::ATTRIBUTE_SEPARATOR) {
            return false;
        }
        $text = $this->c->w->spell->inlines($this->c->w, array_slice($es, $i), $this->c->flags);
        if (($text[0] ?? '') !== Marks::LBRACE || AttributeParser::read($text, 0, strlen($text), new Attrs()) < 0) {
            return false;
        }

        return $this->c->compare()->escapeAt($first, $equals);
    }

    /**
     * C2-W-125: the backslash of a closer in the content is taken back on its own, without the earlier trials.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Attempt $attempt
     * @param int $i
     */
    private function inContentAlone(array $es, int $i, Attempt $attempt): bool
    {
        if (count($attempt->escapes) < 2) {
            return false;
        }
        foreach ($attempt->escapes as $escape) {
            $this->c->retracted[] = $escape;
            $this->c->compare()->mark($escape->node, $escape->at, false);
        }
        $attempt->escapes = [];
        $this->c->compare()->escapeInContent($es[$i]);

        return true;
    }

    /**
     * C2-W-125, case five: the leading caret of a reference whose key is its content takes the backslash where the
     * bare caret keeps the link from forming.
     */
    private function escapeKeyCaret(Node $e): bool
    {
        if ($e->kind !== NodeType::Link || ($this->c->flags & Spell::IN_NOTE) !== 0 || !self::keyIsContent($e)) {
            return false;
        }
        $first = $e->children()[0] ?? null;

        return $first?->kind === NodeType::Text && str_starts_with($first->value ?? '', Atom::CARET)
            && !$this->c->compare()->isEscaped($first, 0)
            && $this->c->compare()->escapeAt($first, 0);
    }

    /**
     * carve-js `keyIsContent` (write-inline.ts): a collapsed or shortcut reference whose key starts with a caret.
     */
    private static function keyIsContent(Node $link): bool
    {
        $form = $link->string('refForm');

        return ($form === 'collapsed' || $form === 'shortcut') && str_starts_with($link->string('key') ?? '', Atom::CARET);
    }

    /**
     * C2-I-089, C2-W-125, case five: link or span text in a note is written with its leading caret bare; each is tried.
     */
    private function escapeNoteCaret(Node $e): bool
    {
        if ($e->kind !== NodeType::InlineFootnote) {
            return false;
        }
        $asked = false;
        foreach ($e->children() as $child) {
            $first = $child->children()[0] ?? null;
            if (Compare::leadingCaret($child) && $first?->kind === NodeType::Text && !$this->c->compare()->isEscaped($first, 0)) {
                $asked = $this->c->compare()->escapeAt($first, 0) || $asked;
            }
        }

        return $asked;
    }

    /**
     * C2-I-089, C2-W-125: each `^[` of text before `es[i]` takes the backslash at its bracket (C2-W-090).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeTextNote(array $es, int $i): bool
    {
        $prior = $this->c->noteScan;
        $from = $prior !== null && $prior['head'] === ($es[0] ?? null) && $prior['length'] === count($es)
            && $prior['end'] <= $i && $prior['retracted'] === count($this->c->retracted) ? $prior['end'] : 0;
        $asked = false;
        for ($j = $from; $j < $i; $j++) {
            $text = $es[$j];
            if ($text->kind !== NodeType::Text) {
                continue;
            }
            $value = $text->value ?? '';
            for ($at = strpos($value, Atom::NOTE); $at !== false; $at = strpos($value, Atom::NOTE, $at + 1)) {
                if (!$this->c->compare()->isEscaped($text, $at) && !$this->c->compare()->isEscaped($text, $at + 1)) {
                    $asked = $this->c->compare()->escapeAt($text, $at + 1) || $asked;
                }
            }
        }
        $this->c->noteScan = [
            'head' => $es[0] ?? null,
            'length' => count($es),
            'end' => $i,
            'retracted' => count($this->c->retracted),
        ];

        return $asked;
    }

    /**
     * C2-W-125: a lone bracket in the content of an inline footnote or extension, where its closer was not asked for.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeLoneBracket(array $es, int $i): bool
    {
        $e = $es[$i];
        if (($e->kind !== NodeType::InlineFootnote && $e->kind !== NodeType::InlineExtension) || !$e->hasChildren()) {
            return false;
        }
        $kindless = !$this->c->compare()->readsBracketConstruct($e);
        $asked = false;
        // C2-W-088: where the parse holds no construct of its own there, the backslash is one of C2-W-125 and gives no kind.
        foreach ($this->unclosedOpeners($e) as [$text, $at]) {
            $asked = ($kindless ? $this->c->compare()->escapeBracket($text, $at) : $this->c->compare()->escapeAt($text, $at)) || $asked;
        }

        return $asked || $this->c->compare()->escapeMark($e->children(), 0, 0, '[');
    }

    public function escapeUnclosedOpeners(Node $e): bool
    {
        $asked = false;
        foreach ($this->unclosedOpeners($e) as [$text, $at]) {
            $asked = $this->c->compare()->escapeAt($text, $at) || $asked;
        }

        return $asked;
    }

    /**
     * Each bracket of the content of `e` that no later `]` of it closes.
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\Node, int}>
     */
    private function unclosedOpeners(Node $e): array
    {
        $open = [];
        foreach (Compare::textsBelow($e) as $text) {
            $value = $text->value ?? '';
            for ($at = 0, $length = strlen($value); $at < $length; $at++) {
                $char = $value[$at];
                if (($char !== Atom::OPEN && $char !== Atom::CLOSE) || $this->c->compare()->isEscaped($text, $at)) {
                    continue;
                }
                if ($char === Atom::OPEN) {
                    $open[] = [$text, $at];
                } else {
                    array_pop($open);
                }
            }
        }

        return $open;
    }

    /**
     * C2-W-125: a closer, or a lone bracket, of the node around `e` stands in the content of `e` and ended that node
     * early. Its first one takes the backslash.
     */
    private function escapeOwnerMark(Node $e): bool
    {
        $owner = $this->c->owner;
        $mark = $owner === null ? null : (Compare::CLOSING_MARKS[$owner->type] ?? null);
        if ($owner === null || $mark === null || !$e->hasChildren()) {
            return false;
        }
        if ($mark === Atom::CLOSE && isset(Compare::BRACKETED[$owner->type])) {
            return false;
        }
        // C2-W-069, C2-W-093: a paired owner whose delimiter pairs in the content takes the braced form, as in `closedEarly`.
        if (Compare::isPaired($owner) && $this->c->compare()->hasOtherForm($owner)) {
            foreach (Compare::textsBelow($e) as $text) {
                if (self::holdsPairingMark($text->value ?? '', $mark)) {
                    $this->c->compare()->changeForm($owner);

                    return true;
                }
            }
        }

        return $this->c->compare()->escapeCloser($e->children(), 0, 0, $mark)
            || ($mark === Atom::CLOSE && $this->c->compare()->escapeMark($e->children(), 0, 0, Atom::OPEN));
    }

    /**
     * C2-W-125, case five: the bare `]` below `e` that close no bare `[` of the content of the bracketed node around
     * `e`, or else the bare `[` below `e` that no `]` of that content closes.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeOwnerBrackets(array $es, int $i): bool
    {
        $c = $this->c;
        $owner = $c->owner;
        $e = $es[$i];
        if ($owner === null || !isset(Compare::BRACKETED[$owner->type]) || $e->writtenInlines() === []) {
            return false;
        }
        $below = [];
        foreach (Compare::textsBelow($e, true) as $text) {
            $below[spl_object_id($text)] = true;
        }
        $open = [];
        $inner = null;
        $bare = static fn (Node $node, int $offset): bool => !$c->compare()->isEscaped($node, $offset);
        $closers = Compare::contentClosers($owner->children(), $bare, $inner, $open);
        $asked = false;
        foreach ($closers as [$text, $at, $partner]) {
            if ($partner === null && isset($below[spl_object_id($text)])) {
                $asked = $this->c->compare()->escapeBracket($text, $at) || $asked;
            }
        }
        if (!$asked) {
            foreach ($open as [$text, $at]) {
                if (isset($below[spl_object_id($text)])) {
                    $asked = $this->c->compare()->escapeBracket($text, $at) || $asked;
                }
            }
        }

        return $asked;
    }

    /**
     * Asks for the escape that keeps the text before `es[i]` from reading on into its opening markup.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeBefore(array $es, int $i): bool
    {
        $before = $i > 0 ? Compare::lastText($es[$i - 1]) : null;

        return $this->c->compare()->escapeEnd($before, true) || $this->escapeNameSigil($before, $es[$i])
            || $this->escapeBeforeExtension($es, $i);
    }

    /**
     * C2-I-129: escape a literal colon before an extension, including across braced comments.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     *
     * @return bool
     */
    private function escapeBeforeExtension(array $es, int $i): bool
    {
        $e = $es[$i];
        $w = $this->c->w;
        if ($e->kind !== NodeType::InlineExtension || !str_starts_with($w->spell->inlines($w, [$e], $this->c->flags), Atom::COLON)) {
            return false;
        }
        $at = $i - 1;
        while ($at >= 0 && $es[$at]->kind === NodeType::Comment && $es[$at]->field('form') === 'braced') {
            $at--;
        }
        $text = $at >= 0 ? Compare::lastText($es[$at]) : null;
        $value = $text === null ? '' : ($text->value ?? '');

        return $text !== null && str_ends_with($value, Atom::COLON) && $this->c->compare()->escapeAt($text, strlen($value) - 1);
    }

    /**
     * C2-W-125, case three: the sigil `:name` glued before the bracket of `e` reads it as an extension.
     */
    private function escapeNameSigil(?Node $text, Node $e): bool
    {
        if ($text === null || !str_starts_with($this->c->w->spell->inlines($this->c->w, [$e], $this->c->flags), Atom::OPEN)) {
            return false;
        }
        $value = $text->value ?? '';
        if ($value !== '' && str_contains(Atom::EXTENSION_TRIM, $value[-1])) {
            return false;
        }
        $start = strlen($value);
        while ($start > 0 && str_contains(Tables::SIGIL_INLINE_EXTENSION_REST, $value[$start - 1])) {
            $start--;
        }
        // C2-I-094: the name starts with a letter or `_`.
        $valueLength = strlen($value);
        while ($start < $valueLength && !str_contains(Tables::SIGIL_INLINE_EXTENSION_FIRST, $value[$start])) {
            $start++;
        }

        return $start < strlen($value) && $start > 0 && $value[$start - 1] === Atom::COLON
            && ($start < 2 || $value[$start - 2] !== Atom::COLON) && $this->c->compare()->escapeAt($text, $start - 1);
    }

    /**
     * C2-W-099, C2-W-093: a content that starts with the mark of its own opener continues the run of that mark.
     */
    private function escapeContentStart(Node $e): bool
    {
        $mark = Compare::CLOSING_MARKS[$e->type] ?? null;
        $first = $e->children()[0] ?? null;

        return $mark !== null && $mark !== Atom::CLOSE && $first?->kind === NodeType::Text && str_starts_with($first->value ?? '', $mark)
            && $this->c->compare()->escapeAt($first, 0);
    }

    /**
     * An opener in superscript text mixed with other content can take the wrapper's closer.
     */
    private function escapeContentOpener(Node $e): bool
    {
        if ($e->kind !== NodeType::Superscript || !$e->hasChildren()) {
            return false;
        }
        $found = false;
        foreach ($e->children() as $child) {
            $value = $child->value ?? '';
            // A run made entirely of openers follows the ordinary repair and budget rule.
            if ($child->kind !== NodeType::Text || preg_match('/[^{^]/', $value) !== 1) {
                continue;
            }
            for ($at = strpos($value, '{^'); $at !== false; $at = strpos($value, '{^', $at + 1)) {
                $found = $this->c->compare()->escapeAt($child, $at) || $found;
            }
        }

        return $found;
    }

    private function escapeFootnoteBrace(Node $e): bool
    {
        if ($e->kind !== NodeType::InlineFootnote) {
            return false;
        }
        $children = $e->children();
        $first = $children[0] ?? null;
        $last = $children === [] ? null : $children[count($children) - 1];
        if ($first?->kind !== NodeType::Text || $last?->kind !== NodeType::Comment || $last->field('form') !== 'line') {
            return false;
        }
        $paired = false;
        foreach ($children as $node) {
            $paired = $paired || $node->kind === NodeType::Strong || $node->kind === NodeType::Emphasis;
        }
        if (!$paired || preg_match('/\{[*\/]/', $first->value ?? '', $match, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }

        return $this->c->compare()->escapeAt($first, $match[0][1]);
    }

    /**
     * Asks for the escape of the first character of the text behind `es[i]` (C2-I-104, C2-W-125).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeAfter(array $es, int $i): bool
    {
        $next = Compare::textAt($es, $i + 1);
        if ($next === null || !$this->c->compare()->escapeAt($next, 0)) {
            return false;
        }
        // Stage B drops these when the bare parse reports a kind, whose bulk escape repairs the node (carve#7701).
        if ($this->c->stageB) {
            $this->c->behindOwners[spl_object_id($this->c->last())] = $es[$i];
        }

        return true;
    }

    /**
     * Asks for the escape that keeps the end of the content of `es[i]` from reading on into its closing markup.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeInside(array $es, int $i): bool
    {
        $e = $es[$i] ?? null;
        if ($e === null || !$e->hasChildren()) {
            return false;
        }

        return $this->c->compare()->escapeEnd(Compare::lastText($e), true, self::closerOf($this->c->w, $e, $this->c->flags));
    }

    /**
     * C2-W-125, case five: a closer in content precedes a brace that follows the node.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeCloserBeforeBrace(array $es, int $i): bool
    {
        $e = $es[$i] ?? null;
        $next = $es[$i + 1] ?? null;
        if ($e === null || $next?->kind !== NodeType::Text || !str_starts_with($next->value ?? '', Marks::RBRACE)) {
            return false;
        }
        if (!str_contains(Compare::lastText($e)->value ?? '', Marks::LBRACE)) {
            return false;
        }

        return $this->c->compare()->escapeInContent($e);
    }
}
