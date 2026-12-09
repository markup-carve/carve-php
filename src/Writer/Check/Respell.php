<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Inline\Chars;

/**
 * The respelling of a node that did not read back (C2-W-088, C2-W-125), a port of carve-js write-check.ts:
 * `respell`, the 26 `RESPELL_STEPS` in their order, and the probes of a content on its own.
 *
 * @internal
 */
final class Respell
{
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
    private const PAIRED_MARKS = [
        'emphasis' => true,
        'strong' => true,
        'underline' => true,
        'strike' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
        'insert' => true,
        'delete' => true,
        'link' => true,
    ];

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
            && (($escape->node->value ?? '')[$escape->at] ?? '') === '`';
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
        if (($value[$equals] ?? '') !== '=') {
            return false;
        }
        $text = $this->c->w->spell->inlines($this->c->w, array_slice($es, $i), $this->c->flags);
        if (($text[0] ?? '') !== '{' || AttributeParser::read($text, 0, strlen($text), new Attrs()) < 0) {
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

        return $first?->kind === NodeType::Text && str_starts_with($first->value ?? '', '^') && !$this->c->compare()->isEscaped($first, 0)
            && $this->c->compare()->escapeAt($first, 0);
    }

    /**
     * carve-js `keyIsContent` (write-inline.ts): a collapsed or shortcut reference whose key starts with a caret.
     */
    private static function keyIsContent(Node $link): bool
    {
        $form = $link->string('refForm');

        return ($form === 'collapsed' || $form === 'shortcut') && str_starts_with($link->string('key') ?? '', '^');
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
            for ($at = strpos($value, '^['); $at !== false; $at = strpos($value, '^[', $at + 1)) {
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
                if (($char !== '[' && $char !== ']') || $this->c->compare()->isEscaped($text, $at)) {
                    continue;
                }
                if ($char === '[') {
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
        if ($mark === ']' && isset(Compare::BRACKETED[$owner->type])) {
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
            || ($mark === ']' && $this->c->compare()->escapeMark($e->children(), 0, 0, '['));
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
        if ($e->kind !== NodeType::InlineExtension || !str_starts_with($w->spell->inlines($w, [$e], $this->c->flags), ':')) {
            return false;
        }
        $at = $i - 1;
        while ($at >= 0 && $es[$at]->kind === NodeType::Comment && $es[$at]->field('form') === 'braced') {
            $at--;
        }
        $text = $at >= 0 ? Compare::lastText($es[$at]) : null;
        $value = $text === null ? '' : ($text->value ?? '');

        return $text !== null && str_ends_with($value, ':') && $this->c->compare()->escapeAt($text, strlen($value) - 1);
    }

    /**
     * C2-W-125, case three: the sigil `:name` glued before the bracket of `e` reads it as an extension.
     */
    private function escapeNameSigil(?Node $text, Node $e): bool
    {
        if ($text === null || !str_starts_with($this->c->w->spell->inlines($this->c->w, [$e], $this->c->flags), '[')) {
            return false;
        }
        $value = $text->value ?? '';
        if (str_ends_with($value, '-') || str_ends_with($value, '_')) {
            return false;
        }
        $start = strlen($value);
        while ($start > 0 && Smart::isExtensionNameChar($value[$start - 1])) {
            $start--;
        }
        // C2-I-094: the name starts with a letter or `_`.
        $valueLength = strlen($value);
        while ($start < $valueLength && ($value[$start] === '-' || ctype_digit($value[$start]))) {
            $start++;
        }

        return $start < strlen($value) && $start > 0 && $value[$start - 1] === ':'
            && ($start < 2 || $value[$start - 2] !== ':') && $this->c->compare()->escapeAt($text, $start - 1);
    }

    /**
     * C2-W-099, C2-W-093: a content that starts with the mark of its own opener continues the run of that mark.
     */
    private function escapeContentStart(Node $e): bool
    {
        $mark = Compare::CLOSING_MARKS[$e->type] ?? null;
        $first = $e->children()[0] ?? null;

        return $mark !== null && $mark !== ']' && $first?->kind === NodeType::Text && str_starts_with($first->value ?? '', $mark)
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

        return $next !== null && $this->c->compare()->escapeAt($next, 0);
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
        if ($e === null || $next?->kind !== NodeType::Text || !str_starts_with($next->value ?? '', '}')) {
            return false;
        }
        if (!str_contains(Compare::lastText($e)->value ?? '', '{')) {
            return false;
        }

        return $this->c->compare()->escapeInContent($e);
    }

    /**
     * The writer of a probe of the inlines `expected`: its own attempts, losses and escapes. Only the escapes of the
     * probed text nodes are read, so only those are copied.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     */
    private function probeWriter(array $expected): WriterState
    {
        $w = clone $this->c->w;
        $w->escapes = [];
        $w->escaped = [];
        foreach ($expected as $node) {
            foreach ($node->kind === NodeType::Text ? [$node] : Compare::textsBelow($node) as $text) {
                $own = $this->c->w->escapes[spl_object_id($text)] ?? null;
                if ($own !== null) {
                    $w->escapes[spl_object_id($text)] = $own;
                    $w->escaped[spl_object_id($text)] = $text;
                }
            }
            if ($w->linkFallback && $node->kind !== NodeType::Text) {
                self::pairLinkLone($w, $node);
            }
        }
        $w->attempts = [];

        return $w;
    }

    /**
     * C2-A-175: link text in ruby pair text keeps no escape of the writer in a probe, but carve-js places the lone link
     * brackets again on each write of the link while the link fallback is on.
     */
    private static function pairLinkLone(WriterState $w, Node $node): void
    {
        $below = [];
        foreach (Compare::textsBelow($node) as $text) {
            $below[spl_object_id($text)] = true;
        }
        foreach (Compare::textsBelow($node, true) as $text) {
            $id = spl_object_id($text);
            $lone = $w->linkLone[$id] ?? [];
            if (isset($below[$id]) || $lone === []) {
                continue;
            }
            $merged = array_values(array_unique([...$w->escapes[$id] ?? [], ...$lone]));
            sort($merged);
            $w->escapes[$id] = $merged;
            $w->escaped[$id] = $text;
        }
    }

    /**
     * C2-W-088 on the inlines `expected` of `e` written and parsed on their own. Null where the inlines do not read as
     * one paragraph, which tells nothing; otherwise whether an escape was asked for. A probe is made once for each
     * state it reads (`probeKey`) and replayed after.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param string $site
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     */
    private function probeEscapes(Node $e, array $expected, int $flags, string $site, Closure $takes): ?bool
    {
        $c = $this->c;
        $key = $this->probeKey($e, $expected, $flags, $site);
        $known = $c->w->shared->probes[$key] ?? null;
        if ($known !== null) {
            foreach ($known['taken'] as [$node, $at]) {
                $this->c->compare()->escapeAt($node, $at);
            }
            foreach ($known['leads'] as [$node, $at]) {
                $this->markLead($node, $at);
            }

            return $known['found'];
        }
        $before = count($c->escapes);
        $found = $this->runProbe($e, $expected, $flags, $takes);
        $taken = array_slice($c->escapes, $before);
        // A probe cut short by the limit is not kept: its group is refused (C2-W-133).
        if (!$c->w->exhausted()) {
            $c->w->shared->probes[$key] = [
                'found' => $found,
                'taken' => array_map(static fn (Escape $escape): array => [$escape->node, $escape->at], $taken),
                'leads' => array_values(array_map(
                    static fn (Escape $escape): array => [$escape->node, $escape->at],
                    array_filter($taken, static fn (Escape $escape): bool => Check::has($c->leadTrials, $escape)),
                )),
            ];
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     */
    private function runProbe(Node $e, array $expected, int $flags, Closure $takes): ?bool
    {
        $w = $this->probeWriter($expected);
        try {
            return $this->probeRounds($w, $e, $expected, $flags, $takes);
        } finally {
            // carve-js spreads the writer into the probe, so the forms a probe write decides are the writer's own.
            $this->c->w->forms = $w->forms;
            $this->c->w->glued = $w->glued;
            $this->c->w->bracedAnyway = $w->bracedAnyway;
            $this->c->w->linkPlaced = $w->linkPlaced;
            $this->c->w->lossLog = $w->lossLog;
            $this->c->w->refusals = $w->refusals;
            $this->c->w->starts = $w->starts;
            $this->c->w->raws = $w->raws;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     */
    private function probeRounds(WriterState $w, Node $e, array $expected, int $flags, Closure $takes): ?bool
    {
        $found = false;
        $chains = [];
        for ($round = 0; $round < self::MAX_PROBE_ROUNDS; $round++) {
            // C2-W-133: past the repair limit the group is refused after this round, so nothing more is probed.
            if ($this->c->w->exhausted()) {
                return $found;
            }
            $pure = false;
            $taken = $this->probeRound($w, $e, $expected, $flags, $takes, $pure);
            // A first parse that is no paragraph, or that differs where no escape helps, tells nothing.
            if ($taken === null) {
                return $round === 0 ? null : $found;
            }
            if ($taken === []) {
                return $found;
            }
            $found = true;
            self::addProbeEscapes($w, $taken);
            [$chains, $skipped] = $this->advanceProbeChain(
                $w,
                $e,
                $expected,
                $flags,
                $takes,
                $pure === true ? $taken[0] : null,
                $chains,
                self::MAX_PROBE_ROUNDS - $round - 1,
            );
            $round += $skipped;
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $taken
     */
    private static function addProbeEscapes(WriterState $w, array $taken): void
    {
        $added = [];
        foreach ($taken as $escape) {
            $id = spl_object_id($escape->node);
            $added[$id] ??= $w->escapes[$id] ?? [];
            $added[$id][] = $escape->at;
            $w->escaped[$id] = $escape->node;
        }
        foreach ($added as $id => $offsets) {
            sort($offsets);
            $w->escapes[$id] = $offsets;
        }
    }

    private static function sameEscape(?Escape $a, Escape $b): bool
    {
        return $a !== null && $a->node === $b->node && $a->at === $b->at;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param \MarkupCarve\Carve\Writer\Check\Escape|null $only
     * @param \Closure $takes
     * @param int $flags
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Escape>> $chains
     * @param int $remaining
     *
     * @return array{list<list<\MarkupCarve\Carve\Writer\Check\Escape>>, int}
     */
    private function advanceProbeChain(
        WriterState $w,
        Node $e,
        array $expected,
        int $flags,
        Closure $takes,
        ?Escape $only,
        array $chains,
        int $remaining,
    ): array {
        if ($only === null || ($only->node->value ?? '')[$only->at] !== '[') {
            return [[], 0];
        }
        foreach ($chains as $index => $chain) {
            if (!self::sameEscape($chain[0] ?? null, $only)) {
                continue;
            }
            $candidates = $index === 0 ? Chain::openersBefore($w, $expected, $only)
                : self::forwardProbeOpeners($w, $expected, $only);
            $skipped = $this->batchProbeBrackets($w, $e, $expected, $flags, $takes, $candidates, $remaining);
            if ($skipped > 0) {
                return [[], $skipped];
            }

            break;
        }

        return [[Chain::openersBefore($w, $expected, $only), self::forwardProbeOpeners($w, $expected, $only)], 0];
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param \MarkupCarve\Carve\Writer\Check\Escape $escape
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private static function forwardProbeOpeners(WriterState $w, array $expected, Escape $escape): array
    {
        $from = array_search($escape->node, $expected, true);
        if ($from === false || $escape->node->value !== '[') {
            return [];
        }
        $openers = [];
        for ($at = $from + 1, $count = count($expected); $at < $count; $at++) {
            $next = $expected[$at];
            if ($next->kind === NodeType::Code) {
                continue;
            }
            if ($next->kind !== NodeType::Text || $next->value !== '[') {
                break;
            }
            if (!in_array(0, $w->escapesOf($next), true)) {
                $openers[] = new Escape($next, 0);
            }
        }

        return $openers;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param \Closure $takes
     * @param int $flags
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $remaining
     */
    private function batchProbeBrackets(
        WriterState $w,
        Node $e,
        array $expected,
        int $flags,
        Closure $takes,
        array $candidates,
        int $remaining,
    ): int {
        if ($remaining < 3 || $this->c->leadTrials !== [] || self::hasNonAtom($expected)) {
            return 0;
        }
        for ($size = min($remaining - 1, count($candidates) - 1); $size >= 2; $size >>= 1) {
            $attempt = $this->trialProbeBatch($w, $expected, $flags, $candidates, $size);
            if ($attempt === null || $this->c->w->shared->chars + $attempt[2] > $this->c->w->shared->limit) {
                continue;
            }
            [$trial, $probe, $charged] = $attempt;
            $pure = false;
            $next = $trial->respell()->probeRound($probe, $e, $expected, $flags, $takes, $pure);
            if (!$this->batchProbeMatches($trial, $next, $candidates[$size], $pure === true)) {
                continue;
            }
            foreach (array_slice($candidates, 0, $size + 1) as $escape) {
                $this->c->compare()->escapeAt($escape->node, $escape->at);
                self::addProbeEscapes($w, [$escape]);
            }
            $this->c->w->shared->parses += $size + 1;
            $this->c->w->shared->chars += $charged;
            if ($this->c->w->pass !== null) {
                $this->c->w->pass->skipped[0] += $size + 1;
                $this->c->w->pass->skipped[1] += $charged;
            }

            return $size + 1;
        }

        return 0;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     */
    private static function hasNonAtom(array $expected): bool
    {
        foreach ($expected as $node) {
            if ($node->kind !== NodeType::Text && $node->kind !== NodeType::Code) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $trial
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape>|null $next
     * @param bool $pure
     * @param \MarkupCarve\Carve\Writer\Check\Escape $target
     */
    private function batchProbeMatches(Check $trial, ?array $next, Escape $target, bool $pure): bool
    {
        return $pure && $next !== null && count($next) === 1 && self::sameEscape($next[0], $target)
            && count($trial->leadTrials) === count($this->c->leadTrials);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $size
     *
     * @return array{\MarkupCarve\Carve\Writer\Check\Check, \MarkupCarve\Carve\Writer\Check\WriterState, int}|null
     */
    private function trialProbeBatch(
        WriterState $w,
        array $expected,
        int $flags,
        array $candidates,
        int $size,
    ): ?array {
        $parent = self::isolatedProbeWriter($this->c->w);
        $parentCheck = clone $this->c;
        $parentCheck->w = $parent;
        $probe = $parentCheck->respell()->probeWriter($expected);
        $probe->escapes = $w->escapes;
        $probe->escaped = $w->escaped;
        $trial = clone $parentCheck;
        if (self::singleBracketCandidates($candidates, $size)) {
            $charged = $this->fastProbeCharge($trial, $probe, $expected, $flags, $candidates, $size);
            if ($charged !== false) {
                return $charged === null ? null : [$trial, $probe, $charged];
            }
        }
        $charged = $this->countProbeSources($trial, $probe, $expected, $flags, $candidates, $size);

        return $charged === null ? null : [$trial, $probe, $charged];
    }

    private static function isolatedProbeWriter(WriterState $w): WriterState
    {
        $isolated = clone $w;
        $isolated->shared = new Shared();
        $isolated->shared->probes = $w->shared->probes;
        $isolated->shared->nodeIds = $w->shared->nodeIds;
        $isolated->shared->standIns = $w->shared->standIns;
        $isolated->shared->contentKeys = $w->shared->contentKeys;
        $isolated->pass = null;

        return $isolated;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $size
     */
    private static function singleBracketCandidates(array $candidates, int $size): bool
    {
        foreach (array_slice($candidates, 0, $size) as $escape) {
            if ($escape->node->value !== '[' || $escape->at !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $trial
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $probe
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $size
     *
     * @return int|false|null False requests the ordinary count; null rejects the trial.
     */
    private function fastProbeCharge(
        Check $trial,
        WriterState $probe,
        array $expected,
        int $flags,
        array $candidates,
        int $size,
    ): int|false|null {
        $first = $probe->spell->inlines($probe, $expected, $flags) . "\n";
        foreach (array_keys($this->c->w->shared->parseCache->trees) as $source) {
            if (strlen($source) >= strlen($first) && strlen($source) <= strlen($first) + $size) {
                return false;
            }
        }
        foreach (array_slice($candidates, 0, $size) as $escape) {
            if (!$trial->compare()->escapeAt($escape->node, $escape->at)) {
                return null;
            }
            self::addProbeEscapes($probe, [$escape]);
        }
        if (strlen($probe->spell->inlines($probe, $expected, $flags) . "\n") !== strlen($first) + $size) {
            return null;
        }

        return ($size + 1) * strlen($first) + intdiv($size * ($size + 1), 2);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $trial
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $probe
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $candidates
     * @param int $size
     */
    private function countProbeSources(
        Check $trial,
        WriterState $probe,
        array $expected,
        int $flags,
        array $candidates,
        int $size,
    ): ?int {
        $charged = 0;
        for ($at = 0; $at <= $size; $at++) {
            $source = $probe->spell->inlines($probe, $expected, $flags) . "\n";
            if (strlen($source) <= 8192 && array_key_exists($source, $this->c->w->shared->parseCache->trees)) {
                return null;
            }
            $charged += strlen($source);
            if ($at === $size) {
                break;
            }
            $escape = $candidates[$at];
            if (!$trial->compare()->escapeAt($escape->node, $escape->at)) {
                return null;
            }
            self::addProbeEscapes($probe, [$escape]);
        }

        return $charged;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $probe
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $taken
     */
    private function pureProbeStep(Check $probe, array $taken): bool
    {
        return count($taken) === 1 && count($probe->escapes) === 1 && $probe->forms === []
            && $probe->retracted === [] && $probe->trials === [] && $probe->losses === []
            && !$probe->misaligned && count($probe->constructs) === 1 && $this->c->leadTrials === [];
    }

    /**
     * One round of a probe: the escapes it takes over into `c`, or null where its parse tells nothing.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     * @param bool|null $pure
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>|null
     */
    private function probeRound(
        WriterState $w,
        Node $e,
        array $expected,
        int $flags,
        Closure $takes,
        ?bool &$pure = null,
    ): ?array {
        $source = $w->spell->inlines($w, $expected, $flags) . "\n";
        $parsed = Compare::parseChunk($this->c->w, $source)->children();
        $block = $parsed[0] ?? null;
        if (count($parsed) !== 1 || $block?->kind !== NodeType::Paragraph) {
            return null;
        }
        $probe = new Check($w);
        $formsAround = $this->c->formsAround || !self::unformable($e, $this->c->flags);
        foreach ($this->c->around as [$list, $at, $around]) {
            $formsAround = $formsAround || !self::unformable($list[$at], $around);
        }
        $probe->formsAround = $formsAround;
        $probe->flags = $flags;
        $probe->source = $source;
        if ($e->kind === NodeType::InlineFootnote && !$this->c->compare()->readsBracketConstruct($e)) {
            $probe->note = $e;
        }
        $probe->compare()->compareInlines($expected, $block->children(), $e);
        // C2-W-125, case five: the lone brackets of such a note keep it open in its context.
        if ($probe->note !== null) {
            $before = count($probe->escapes);
            $probe->respell()->escapeUnclosedOpeners($probe->note);
            foreach (array_slice($probe->escapes, $before) as $escape) {
                Check::add($probe->closers, $escape);
            }
        }
        // C2-W-088: a probe round escapes every opener of each kind its parse reports (kind rounds, write-kinds.ts).
        // A closer that ended a node early is no reported construct: its backslash is C2-W-125's and gives no kind.
        if ($w->kindRounds) {
            $leaf = [Node::of(NodeType::Paragraph, $expected)];
            $probe->kinds()->escapeKinds($leaf, $probe->closers + $probe->readOn);
            $probe->kinds()->escapePartnerClosers($leaf);
        }
        $probe->compare()->extendChains();
        $taken = [];
        foreach ($probe->escapes as $escape) {
            if ($takes($escape->node, $escape->at) && $this->c->compare()->escapeAt($escape->node, $escape->at)) {
                $taken[] = $this->c->last();
                if (Check::has($probe->leadTrials, $escape)) {
                    $this->markLead($escape->node, $escape->at);
                }
            }
        }

        if ($pure !== null) {
            $pure = $this->pureProbeStep($probe, $taken);
        }

        return $taken === [] && $probe->losses !== [] ? null : $taken;
    }

    /**
     * Marks the escape `[node, at]` that `c` holds as a content-start trial, which the round tests in its context.
     */
    private function markLead(Node $node, int $at): void
    {
        foreach ($this->c->escapes as $escape) {
            if ($escape->node === $node && $escape->at === $at) {
                Check::add($this->c->leadTrials, $escape);

                return;
            }
        }
    }

    /**
     * The id of `node` for the keys of the probes: one per node object.
     */
    private static function nodeIdOf(WriterState $w, Node $node): int
    {
        $key = spl_object_id($node);
        if (!isset($w->shared->nodeIds[$key])) {
            // The map keys by object id, so the node stays alive while the write runs, as a key of a carve-js Map does.
            $w->shared->held[] = $node;
            $w->shared->nodeIds[$key] = count($w->shared->nodeIds);
        }

        return $w->shared->nodeIds[$key];
    }

    /**
     * The text `value` that stands in a probe for markup beside `anchor`. A probe made again must see the same node.
     */
    public static function standIn(WriterState $w, Node $anchor, string $role, string $value): Node
    {
        $name = "{$role} {$value}";

        $id = spl_object_id($anchor);
        if (!isset($w->shared->standIns[$id])) {
            $w->shared->held[] = $anchor;
        }

        return $w->shared->standIns[$id][$name] ??= Node::text($value);
    }

    /**
     * The state a probe reads, as a key.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param string $site
     * @param int $flags
     */
    private function probeKey(Node $e, array $expected, int $flags, string $site): string
    {
        $w = $this->c->w;
        $parts = [$site, $flags, $w->kindRounds, self::nodeIdOf($w, $e), $this->nodeState($e)];
        foreach ($expected as $node) {
            $parts[] = self::nodeIdOf($w, $node);
        }
        $pending = $expected;
        while (($node = array_pop($pending)) !== null) {
            array_push($pending, ...$node->writtenInlines());
            $state = $this->nodeState($node);
            if ($state !== null) {
                $parts[] = self::nodeIdOf($w, $node);
                $parts[] = $state;
            }
        }

        return (string)json_encode($parts);
    }

    /**
     * What the writer and the comparison `c` hold for `node`, or null where it holds nothing.
     *
     * @return list<mixed>|null
     */
    private function nodeState(Node $node): ?array
    {
        $w = $this->c->w;
        $id = spl_object_id($node);
        $escapes = $node->kind === NodeType::Text ? ($w->escapes[$id] ?? null) : null;
        $marks = $node->kind === NodeType::Text ? ($this->c->marks[$id] ?? null) : null;
        $form = $w->forms[$id] ?? null;
        $keys = $w->lostKeys[$id] ?? null;
        $lost = isset($w->lost[$id]);
        if ($escapes === null && $marks === null && $form === null && $keys === null && !$lost) {
            return null;
        }

        return [$escapes, $marks, $form, $keys, $lost];
    }

    /**
     * C2-W-088: the content of `e`, written and parsed on its own, holds a construct that the tree does not. A content
     * that does not read as one paragraph tells nothing.
     */
    private function escapeContentConstruct(Node $e): bool
    {
        $c = $this->c;
        $children = $e->children();
        if ($children === []) {
            return false;
        }
        $word = self::standIn($c->w, $e, 'word', 'x');
        $flat = array_map(
            static fn (Node $node): Node => $node->kind === NodeType::SoftBreak ? self::standIn($c->w, $node, 'space', ' ') : $node,
            $children,
        );
        // A content that starts with a line break reads as a paragraph only behind the word.
        $variants = $children[0]->isBreak()
            ? [[$word, ...$children], [$word, ...$flat]]
            : [$children, [$word, ...$children], [$word, ...$flat]];
        foreach ($variants as $expected) {
            $found = $this->probeEscapes($e, $expected, $this->c->compare()->contentFlags($e), 'content', static fn (): bool => true);
            if ($found !== null) {
                return $found;
            }
        }

        return false;
    }

    /**
     * C2-W-088: a construct that opens in the content of the paired node `es[i]` and runs on over its closing mark
     * into the inlines behind it keeps the node from forming. The content, the closing mark as text and the inlines
     * behind it are probed together.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeAcrossCloser(array $es, int $i): bool
    {
        $e = $es[$i];
        $flags = $this->c->compare()->contentFlags($e);
        $suffix = $this->mayCross($e, $flags) ? self::closerOf($this->c->w, $e, $this->c->flags) : null;
        if ($suffix === null) {
            return false;
        }
        $end = $i + 1;
        // A label or a bracket pair can run on over a line break (C2-I-076).
        $esCount = count($es);
        while ($end < $esCount && $end - $i <= self::MAX_ACROSS) {
            $end++;
        }
        $outer = $end === count($es) ? $this->outerInlines($end - $i) : [];
        $closer = self::standIn($this->c->w, $e, 'closer', $suffix);
        $word = self::standIn($this->c->w, $e, 'word', 'x');
        $inlines = [...$e->children(), $closer, ...array_slice($es, $i + 1, $end - $i - 1), ...$outer];
        // The stand-ins take no escape, and neither does a mark of the node in its content (C2-W-069).
        $mark = Compare::CLOSING_MARKS[$e->type] ?? null;
        $marks = $outer !== [] ? $this->aroundMarks($mark) : '';
        $takes = self::acrossCloserTakes($e, $outer, $closer, $word, $mark, $marks);
        $before = count($this->c->escapes);
        // A note's content is read behind its sigil, which the probe stands in for with a mark that opens nothing.
        $sigil = $e->kind === NodeType::InlineFootnote ? self::standIn($this->c->w, $e, 'sigil', ';') : null;
        $found = $this->probeAcrossCloser($e, $inlines, $flags, $sigil, $word, $takes);
        if ($found && $outer !== []) {
            $this->reportOpeners($before);
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $outer
     * @param string $marks
     * @param string|null $mark
     * @param \MarkupCarve\Carve\Writer\Check\Node $word
     * @param \MarkupCarve\Carve\Writer\Check\Node $closer
     *
     * @return \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool
     */
    private static function acrossCloserTakes(
        Node $e,
        array $outer,
        Node $closer,
        Node $word,
        ?string $mark,
        string $marks,
    ): Closure {
        $behind = [];
        foreach ($outer as $node) {
            foreach ($node->kind === NodeType::Text ? [$node] : Compare::textsBelow($node) as $text) {
                $behind[spl_object_id($text)] = true;
            }
        }
        $own = [];
        foreach (Compare::textsBelow($e, true) as $text) {
            $own[spl_object_id($text)] = true;
        }

        return static function (Node $node, int $at) use ($closer, $word, $behind, $own, $mark, $marks): bool {
            $char = ($node->value ?? '')[$at] ?? '';

            return $node !== $closer && $node !== $word && !isset($behind[spl_object_id($node)])
                && !(isset($own[spl_object_id($node)]) && $char === $mark) && ($char === '' || !str_contains($marks, $char));
        };
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $inlines
     * @param \MarkupCarve\Carve\Writer\Check\Node $word
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $sigil
     * @param int $flags
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node, int): bool $takes
     */
    private function probeAcrossCloser(
        Node $e,
        array $inlines,
        int $flags,
        ?Node $sigil,
        Node $word,
        Closure $takes,
    ): bool {
        if ($sigil !== null) {
            $unlessSigil = static fn (Node $node, int $at): bool => $node !== $sigil && $takes($node, $at);

            return $this->probeEscapes($e, [$sigil, ...$inlines], $flags, 'across', $unlessSigil) === true;
        }

        return $this->probeEscapes($e, $inlines, $flags, 'across', $takes) === true
            || $this->probeEscapes($e, [$word, ...$inlines], $flags, 'across', $takes) === true;
    }

    /**
     * A span whose attribute block holds a line break forms in no spelling (C2-I-040, C2-I-028).
     */
    private static function unformable(Node $node, int $flags): bool
    {
        if ($node->kind !== NodeType::Span || ($flags & Spell::IN_CELL) !== 0) {
            return false;
        }

        return self::holdsBreak($node->field('attrs'));
    }

    /**
     * Whether a key or value of the attributes `attrs` holds a line break, which its brace block then holds.
     */
    private static function holdsBreak(mixed $attrs): bool
    {
        if (is_string($attrs)) {
            return strpbrk($attrs, "\r\n") !== false;
        }
        if (!is_array($attrs)) {
            return false;
        }
        foreach ($attrs as $key => $value) {
            if (self::holdsBreak((string)$key) || self::holdsBreak($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Neither `e` nor a node around it can form, so no escape makes one form.
     */
    private function noneForms(Node $e): bool
    {
        if (!self::unformable($e, $this->c->flags) || $this->c->formsAround) {
            return false;
        }
        foreach ($this->c->around as [$list, $at, $flags]) {
            if (!self::unformable($list[$at], $flags)) {
                return false;
            }
        }

        return true;
    }

    private static function isPairedMark(Node $node): bool
    {
        return isset(self::PAIRED_MARKS[$node->type]) && $node->hasChildren();
    }

    /**
     * Whether a construct can open in the content of `e` and run on over its closer.
     */
    private function mayCross(Node $e, int $flags): bool
    {
        if ((!self::isPairedMark($e) && $e->kind !== NodeType::Span && $e->kind !== NodeType::InlineFootnote) || !$e->hasChildren()) {
            return false;
        }
        $opens = false;
        foreach (Compare::textsBelow($e, true) as $text) {
            $opens = $opens || self::opensAcross($text->value ?? '');
        }
        if (!$opens) {
            return false;
        }

        return $e->kind !== NodeType::Link || self::canCrossLinkCloser($this->c->w, $e->children(), $flags);
    }

    /**
     * The opener of a construct that runs on over the closers around its node is reported; any other is a trial.
     */
    private function reportOpeners(int $from): void
    {
        foreach (array_slice($this->c->escapes, $from) as $escape) {
            $char = ($escape->node->value ?? '')[$escape->at] ?? '';
            if ($char !== '' && str_contains(self::ACROSS_OPENERS, $char)) {
                Check::add($this->c->reported, $escape);
            }
        }
    }

    /**
     * At the end of its list, the construct runs on over the closers of the nodes around it and the inlines behind
     * them, up to `MAX_ACROSS` nodes in all.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function outerInlines(int $taken): array
    {
        $inlines = [];
        for ($k = count($this->c->around) - 1; $k >= 0 && $taken <= self::MAX_ACROSS; $k--) {
            [$list, $at, $flags] = $this->c->around[$k];
            $owner = $list[$at];
            $suffix = self::closerOf($this->c->w, $owner, $flags);
            if ($suffix === null) {
                break;
            }
            $inlines[] = self::standIn($this->c->w, $owner, 'closer', self::closingStandIn($owner, $suffix));
            $end = $at + 1;
            $listCount = count($list);
            while ($end < $listCount && $taken <= self::MAX_ACROSS) {
                $inlines[] = $list[$end++];
                $taken++;
            }
            if ($end < count($list)) {
                break;
            }
        }

        return $inlines;
    }

    /**
     * The mark `mark` and those of the paired nodes around the content under comparison.
     */
    private function aroundMarks(?string $mark): string
    {
        $marks = $mark ?? '';
        foreach ($this->c->around as [$list, $at]) {
            $owner = $list[$at];
            if (self::isPairedMark($owner) && $owner->kind !== NodeType::Link) {
                $marks .= Compare::CLOSING_MARKS[$owner->type] ?? '';
            }
        }

        return $marks;
    }

    /**
     * A closing mark of an outer node pairs with nothing in the probe, so it stands in as characters that open nothing.
     */
    private static function closingStandIn(Node $node, string $suffix): string
    {
        return isset(Compare::BRACKETED[$node->type]) || $node->kind === NodeType::Link ? $suffix : str_repeat(';', strlen($suffix));
    }

    /**
     * The markup that closes a paired or bracketed node, as it is written: its spelling behind its content, or null.
     */
    private static function closerOf(WriterState $w, Node $node, int $flags): ?string
    {
        $type = $node->type;
        if ((!isset(self::PAIRED_MARKS[$type]) && !isset(Compare::BRACKETED[$type])) || !$node->hasChildren()) {
            return null;
        }
        $spelled = $w->spell->inlines($w, [$node], $flags);
        $content = $w->spell->inlines($w, $node->children(), ($flags & ~Spell::AT_PAIRED_END) | Compare::contentFlag($type));
        if ($type === 'link') {
            return substr($spelled, 1 + strlen($content));
        }
        if (isset(self::PAIRED_MARKS[$type])) {
            return substr($spelled, strlen($spelled) - intdiv(strlen($spelled) - strlen($content), 2));
        }
        $start = $type === 'inline_footnote' ? 2 : (strpos($spelled, '[') === false ? 0 : (int)strpos($spelled, '[') + 1);

        return $start > 0 && substr($spelled, $start, strlen($content)) === $content ? substr($spelled, $start + strlen($content)) : null;
    }

    /**
     * The terminal link of a nested chain has no markup that can expose another label opener.
     */
    private static function settledTerminal(Node $link): bool
    {
        $children = $link->children();
        foreach ($children as $child) {
            if ($child->kind === NodeType::Link) {
                return true;
            }
        }

        return count($children) === 1 && $children[0]->kind === NodeType::Text;
    }

    /**
     * Whether bare text contains another construct opener or an unclosed bracket.
     */
    private static function textCanCross(WriterState $w, Node $node, int $flags, int &$brackets): bool
    {
        $escaped = array_flip($w->escapesOf($node));
        $value = $node->value ?? '';
        for ($at = 0, $length = strlen($value); $at < $length; $at++) {
            if (isset($escaped[$at]) || (($flags & Spell::IN_CELL) !== 0 && $value[$at] === '|')) {
                continue;
            }
            $char = $value[$at];
            if (str_contains('`<{$:', $char)) {
                return true;
            }
            if ($char === '[') {
                $brackets++;
            } elseif ($char === ']' && $brackets > 0) {
                $brackets--;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param int $flags
     */
    private static function canCrossLinkCloser(WriterState $w, array $children, int $flags): bool
    {
        $brackets = 0;
        $pending = array_reverse(array_map(static fn (Node $node): array => [$node, $flags], $children));
        while (($item = array_pop($pending)) !== null) {
            [$node, $itemFlags] = $item;
            if ($node->kind === NodeType::Link) {
                if (!self::settledTerminal($node) || self::canCrossLinkCloser($w, $node->children(), $itemFlags | Spell::IN_BRACKET)) {
                    return true;
                }

                continue;
            }
            if ($node->kind === NodeType::Text) {
                if (self::textCanCross($w, $node, $itemFlags, $brackets)) {
                    return true;
                }

                continue;
            }
            if ($node->kind !== NodeType::Strong && $node->kind !== NodeType::Emphasis) {
                return true;
            }
            $inside = $itemFlags | ($node->kind === NodeType::Strong ? Spell::IN_STRONG : Spell::IN_EMPHASIS);
            $kids = $node->children();
            for ($at = count($kids) - 1; $at >= 0; $at--) {
                $pending[] = [$kids[$at], $inside];
            }
        }

        return $brackets !== 0;
    }

    private static function opensAcross(string $value): bool
    {
        foreach (str_split(self::ACROSS_OPENERS) as $opener) {
            if (str_contains($value, $opener)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-I-047, C2-I-048: whether `value` holds `mark` where its neighbors let it open or close.
     */
    private static function holdsPairingMark(string $value, string $mark): bool
    {
        for ($at = strpos($value, $mark); $at !== false; $at = strpos($value, $mark, $at + 1)) {
            if ($at === 0 || $at === strlen($value) - 1) {
                return true;
            }
            $before = Chars::before($value, $at);
            $after = Chars::at($value, $at + 1);
            if ((!Chars::isWord($before) && !Chars::isSpace($after)) || (!Chars::isSpace($before) && !Chars::isWord($after))) {
                return true;
            }
        }

        return false;
    }
}
