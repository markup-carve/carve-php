<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-125 in the C2-W-088 Stage B candidate: the first applicable of the nine ordered rows places the backslash for a
 * missing node, without a trial parse, a port of carve-js write-check-stageb.ts `tableRepair`.
 *
 * @internal
 */
trait RespellStageB
{
    /**
     * Applies the first applicable C2-W-125 row to the missing node `es[i]`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    public function tableRepair(array $es, int $i): bool
    {
        $node = $es[$i] ?? null;
        $c = $this->c;
        if ($node === null || isset($c->respelled[spl_object_id($node)])) {
            return false;
        }
        // C2-W-069 decides a paired node's alternate spelling without another trial parse.
        $alternate = ($node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong) && $c->compare()->hasOtherForm($node);
        $c->respelled[spl_object_id($node)] = $node;
        if ($alternate && $this->pairedInside($node)) {
            $c->compare()->changeForm($node);

            return true;
        }
        foreach (self::REPAIR_ROWS as $row) {
            if ($this->tableRepairRow($row, $es, $i)) {
                return true;
            }
        }
        // An unheld construct can be escaped in the fallback and preserve the bare form.
        if ($alternate && $c->constructs === [] && !$this->parsesConstruct($node) && !$c->compare()->repairedBracketBelow($node)) {
            $c->compare()->changeForm($node);

            return true;
        }

        // Row one across the lines of the leaf block, where no row placed a backslash on this line.
        return $this->escapeBareBraceBeforeNode($es, $i, true);
    }

    /**
     * Whether the unread parse holds a node other than text, breaks and nodes of the type of `$node`.
     */
    private function parsesConstruct(Node $node): bool
    {
        $parsed = $this->c->parsed;
        for ($at = $this->c->parsedAt, $end = count($parsed); $at < $end; $at++) {
            if ($parsed[$at]->kind !== NodeType::Text && !$parsed[$at]->isBreak() && $parsed[$at]->type !== $node->type) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-088. The bare parse left the opening delimiter in text, read the initial
     * children, then opened the same pair on a delimiter inside the content.
     */
    private function pairedInside(Node $node): bool
    {
        // A delimiter exposed only by later escapes belongs to the repair rows.
        if ($this->c->w->escapes !== []) {
            return false;
        }
        $at = $this->c->parsedAt;
        $first = $this->c->parsed[$at] ?? null;
        if ($first?->kind !== NodeType::Text) {
            return false;
        }
        $mark = Compare::CLOSING_MARKS[$node->type];
        $children = $node->children();
        $leadingText = ($children[0]->kind ?? null) === NodeType::Text;
        $prefix = $mark . ($leadingText ? $children[0]->value : '');
        if (!str_ends_with($first->value ?? '', $prefix)) {
            return false;
        }

        return $this->matchesPairPrefix($node, $leadingText ? 1 : 0, $at);
    }

    private function matchesPairPrefix(Node $node, int $i, int $at): bool
    {
        $children = $node->children();
        $mark = Compare::CLOSING_MARKS[$node->type];
        for (; isset($children[$i]); $i++) {
            $child = $children[$i];
            $parsed = $this->c->parsed[++$at] ?? null;
            if ($child->kind === NodeType::Text) {
                return $parsed?->kind === $node->kind && str_starts_with($child->value ?? '', $mark);
            }
            if ($parsed?->kind !== $child->kind) {
                return false;
            }
        }

        return false;
    }

    /**
     * The nine rows of data/writer-repairs.json in their order.
     *
     * @var list<string>
     */
    private const REPAIR_ROWS = [
        'bare_brace_before_node', 'smart_quote_right_neighbor', 'sigil_before_footnote_reference',
        'dash_followed_by_text_hyphen', 'closer_or_bracket_in_node', 'text_lengthens_node', 'smart_quote_before_sigil',
        'early_footnote_closer', 'attribute_key_in_braced_node',
    ];

    /**
     * @var array<string, true>
     */
    private const LENGTHENABLE = [
        'code' => true,
        'literal_inline' => true,
        'math' => true,
        'raw_inline' => true,
        'mention' => true,
        'tag' => true,
        'link' => true,
        'image' => true,
        'autolink' => true,
        'inline_footnote' => true,
    ];

    /**
     * @param string $row
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function tableRepairRow(string $row, array $es, int $i): bool
    {
        $node = $es[$i];

        return match ($row) {
            'bare_brace_before_node' => $this->rowBareBrace($es, $i),
            'smart_quote_right_neighbor' => $node->kind === NodeType::SmartPunctuation
                && in_array($node->field('kind'), ['right_single_quote', 'right_double_quote'], true) && $this->escapeAfter($es, $i),
            'sigil_before_footnote_reference' => $node->kind === NodeType::FootnoteRef && $this->escapeBefore($es, $i),
            'dash_followed_by_text_hyphen' => $node->kind === NodeType::SmartPunctuation
                && preg_match('/^-+$/', $node->string('source') ?? '') === 1
                && str_starts_with(Compare::textAt($es, $i + 1)->value ?? '', Atom::HYPHEN) && $this->escapeAfter($es, $i),
            'closer_or_bracket_in_node' => $this->rowCloserOrBracket($es, $i),
            'text_lengthens_node' => $this->escapeNameBeforeCloser($node)
                || (isset(self::LENGTHENABLE[$node->type]) && $this->escapeAfter($es, $i)),
            'smart_quote_before_sigil' => $this->rowSmartQuoteBeforeSigil($es, $i),
            'early_footnote_closer' => $this->escapeTextNote($es, $i) || $this->escapeNoteCaret($node),
            default => $this->escapeAttributeKey($es, $i),
        };
    }

    /**
     * C2-I-092, C2-W-125 case six. The name can absorb the underline closer,
     * so the bare parse loses the span before we can compare its children.
     */
    private function escapeNameBeforeCloser(Node $node): bool
    {
        if ($node->kind !== NodeType::Underline) {
            return false;
        }
        $children = $node->children();
        $last = count($children) - 1;
        $name = $children[$last - 1] ?? null;
        $tail = Compare::textAt($children, $last);
        if (
            $name === null || !in_array($name->kind, [NodeType::Tag, NodeType::Mention], true)
            || $name->field('attrs') !== null || $tail === null || $tail->field('attrs') !== null
        ) {
            return false;
        }
        $value = $tail->value ?? '';

        return $value !== '' && strspn($value, Atom::NAME_TRIM) === strlen($value)
            && !str_contains($value, '..') && !str_contains($value, Tables::SMART_SOURCES['en_dash'])
            && $this->c->compare()->escapeAt($tail, strlen($value) - 1);
    }

    /**
     * Row one: a bare opening brace that reads on into the missing node.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function rowBareBrace(array $es, int $i): bool
    {
        $node = $es[$i];

        return $this->escapeBareBraceBeforeNode($es, $i, true) || $this->escapeBraceBeforeOwnAttribute($es, $i)
            || $this->escapeBraceAtContentTail($es, $i) || $this->escapeNestedOpeningBrace($node)
            || (!$this->keepsLabelBare($node) && ($this->escapeLastContentBrace($node) || $this->braceAtContentEnd($node)
                || $this->contentBraceBeforeStart($node)));
    }

    /**
     * C2-W-075: the key of a collapsed or shortcut reference is its label as written, so a brace takes a backslash there
     * only where the key holds one.
     */
    private function keepsLabelBare(Node $node): bool
    {
        return in_array($node->field('refForm'), ['collapsed', 'shortcut'], true)
            && !str_contains($node->string('key') ?? '', Atom::ESCAPE . Marks::LBRACE);
    }

    /**
     * Row five: a closer, a lone bracket or a sigil inside a bracket label keeps the node from forming or ends it early.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function rowCloserOrBracket(array $es, int $i): bool
    {
        $node = $es[$i];
        $compare = $this->c->compare();

        return $this->escapeBeforeExtension($es, $i) || $this->escapeCloserBeforeBrace($es, $i)
            || $compare->escapeUnclosedBrackets($node) || $this->escapeOwnerBrackets($es, $i)
            || $compare->escapeInContent($node) || $this->escapeLoneBracket($es, $i) || $this->escapeKeyCaret($node)
            || $this->escapeOwnerCloserInside($node);
    }

    /**
     * Row seven: the escape of a reported sigil opener behind a smart quote goes before its bracket.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function rowSmartQuoteBeforeSigil(array $es, int $i): bool
    {
        $next = Compare::textAt($es, $i + 1);
        if ($es[$i]->kind !== NodeType::SmartPunctuation || $next === null) {
            return false;
        }
        $reported = false;
        foreach ($this->c->constructs as $escape) {
            $reported = $reported || ($escape->node === $next && $escape->at === 0);
        }

        return $reported && ($this->c->smart()->sigilBracket($next) > 0
            || str_starts_with($next->value ?? '', Tables::SMART_SOURCES['not_equal']))
            && $this->c->smart()->escapeSmartNeighbor($next, true);
    }

    /**
     * Looks through a missing node for the brace that swallowed one of its nested closers.
     */
    private function escapeNestedOpeningBrace(Node $root): bool
    {
        $texts = [];
        $closers = [];
        $pending = [$root];
        while (($node = array_pop($pending)) !== null) {
            if ($this->keepsLabelBare($node)) {
                continue;
            }
            $closer = Compare::CLOSING_MARKS[$node->type] ?? null;
            $text = $closer === null ? null : Compare::lastText($node);
            if ($text !== null) {
                $texts[] = $text;
                $closers[] = $closer;
            }
            array_push($pending, ...array_reverse($node->children()));
        }

        return $this->c->compare()->escapeStream(new BraceStream($root, $texts, $closers));
    }

    /**
     * Case one wins over the attribute-key repair when a content brace makes that key valid.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeBraceBeforeOwnAttribute(array $es, int $i): bool
    {
        $first = $es[$i]->children()[0] ?? null;
        if ($first?->kind !== NodeType::Text) {
            return false;
        }
        $value = $first->value ?? '';
        $equals = strspn($value, Tables::ATTR_KEY_REST);
        if (($value[$equals] ?? '') !== Marks::ATTRIBUTE_SEPARATOR || ($value[$equals + 1] ?? '') !== Marks::LBRACE) {
            return false;
        }
        $text = $this->c->w->spell->inlines($this->c->w, array_slice($es, $i), $this->c->flags);
        if (($text[0] ?? '') !== Marks::LBRACE || AttributeParser::read($text, 0, strlen($text), new Attrs()) < 0) {
            return false;
        }

        return $this->c->compare()->escapeAt($first, $equals + 1);
    }

    /**
     * A brace at the end of a braced node's content can read on into its following attribute closer.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeBraceAtContentTail(array $es, int $i): bool
    {
        $node = $es[$i];
        $after = $es[$i + 1] ?? null;
        if (
            !isset(Compare::CLOSING_MARKS[$node->type]) || $after?->kind !== NodeType::Text
            || !str_starts_with($after->value ?? '', Marks::RBRACE)
        ) {
            return false;
        }
        $text = Compare::lastText($node);
        if ($text === null) {
            return false;
        }
        $value = $text->value ?? '';
        $brace = strrpos($value, Marks::LBRACE);

        return $brace !== false && str_contains(substr($value, $brace + 1), Marks::ATTRIBUTE_SEPARATOR)
            && $this->c->compare()->escapeAt($text, $brace);
    }

    /**
     * C2-W-088 rescue rounds: a bare closer of the enclosing pair inside a missing node ends that pair early.
     */
    private function escapeOwnerCloserInside(Node $root): bool
    {
        $owner = $this->c->owner;
        $mark = $owner === null ? null : (Compare::CLOSING_MARKS[$owner->type] ?? null);
        if ($mark === null || $mark === Atom::CLOSE || $root === $owner) {
            return false;
        }
        foreach ($this->textsIn([$root]) as $text) {
            $value = $text->value ?? '';
            for ($at = strpos($value, $mark); $at !== false; $at = strpos($value, $mark, $at + 1)) {
                if ($this->c->compare()->escapeAt($text, $at)) {
                    return $this->bareRow();
                }
            }
        }

        return false;
    }

    /**
     * Row one: the last bare brace inside a missing pair's content reads on past its closer.
     */
    private function escapeLastContentBrace(Node $root): bool
    {
        if (!isset(Compare::CLOSING_MARKS[$root->type])) {
            return false;
        }
        $texts = array_reverse($this->textsIn($root->children()));
        if ($this->c->rescueRound) {
            return $this->c->compare()->escapeStream(new BraceStream($root, $texts, null));
        }
        foreach ($texts as $text) {
            $value = $text->value ?? '';
            for (
                $at = strrpos($value, Marks::LBRACE);
                $at !== false;
                $at = $at > 0 ? strrpos(substr($value, 0, $at), Marks::LBRACE) : false
            ) {
                if ($this->braceOpens($value, $at) && $this->c->compare()->escapeAt($text, $at)) {
                    return $this->bareRow();
                }
            }
        }

        return false;
    }

    /**
     * Records the escape just placed when a row places it in the bare round.
     */
    private function bareRow(): bool
    {
        if (!$this->c->rescueRound && $this->c->escapes !== []) {
            Check::add($this->c->bareRows, $this->c->last());
        }

        return true;
    }

    /**
     * A brace that starts a braced opener or an attribute block, so it can read on past the closer behind it.
     */
    private function braceOpens(string $value, int $at): bool
    {
        $next = $value[$at + 1] ?? '';

        return $next !== '' && (isset(Tables::BRACED_MARKS[$next])
            || preg_match(Position::PARTIAL_ATTRIBUTE, substr($value, $at + 1)) === 1);
    }

    /**
     * The text nodes below `roots`, in document order.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function textsIn(array $roots): array
    {
        $texts = [];
        $pending = array_reverse($roots);
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::Text) {
                $texts[] = $node;
            } else {
                array_push($pending, ...array_reverse($node->children()));
            }
        }

        return $texts;
    }

    /**
     * A brace in preceding text can swallow the opener of the missing tree node.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     * @param bool $acrossBreaks
     */
    private function escapeBareBraceBeforeNode(array $es, int $i, bool $acrossBreaks = false): bool
    {
        $node = $es[$i] ?? null;
        if ($node === null || $node->kind === NodeType::Text) {
            return false;
        }
        $c = $this->c;
        $after = Compare::textAt($es, $i + 1);
        $swallowed = !$c->rescueRound && $this->inAttributeText() && !$this->nameReadsOnPastDash($es, $i)
            && ($after === null || ($after->value[0] ?? '') === Marks::RBRACE || !$this->stageBReadsOn($node, $after));
        if ($swallowed) {
            return $c->attributeText[3] = $c->attributeText[3] || $this->escapeNearestBrace($es, $i);
        }
        $rescueRead = $c->rescueRound ? ($c->parsed[$c->parsedAt] ?? null) : null;
        if ($rescueRead !== null && $rescueRead->kind !== NodeType::Text && !($acrossBreaks && $rescueRead->isBreak())) {
            return $this->escapeGluedBrace($es, $i);
        }
        if (!$this->hasBraceBeforeNode($es, $i)) {
            return false;
        }
        // A rescue round looks at the parse of this node only and also reaches a node that reads on.
        $parsed = $c->rescueRound ? array_slice($c->parsed, $c->parsedAt, 1) : $this->parsedOnLines($es, $i);
        if (!$c->rescueRound && $after !== null && ($after->value[0] ?? '') !== Marks::RBRACE && $this->stageBReadsOn($node, $after)) {
            return false;
        }
        foreach ($parsed as $read) {
            if ($read->kind !== NodeType::Text && !($acrossBreaks && $read->isBreak())) {
                return $this->escapeGluedBrace($es, $i);
            }
        }

        return $this->escapeNearestBrace($es, $i);
    }

    /**
     * C2-I-035: the unread node stands inside an unattached attribute block that the parse holds as text, so the brace
     * of that block took it, whatever else the line reads as.
     */
    private function inAttributeText(): bool
    {
        $c = $this->c;
        $read = $c->parsed[$c->parsedAt] ?? null;
        if ($read?->kind !== NodeType::Text) {
            return false;
        }
        [$id, $brace, $end] = $c->attributeText;
        if ($id === spl_object_id($read) && $c->parsedOffset > $brace && $c->parsedOffset < $end) {
            return true;
        }
        $value = $read->value ?? '';
        $open = strrpos(substr($value, 0, $c->parsedOffset), Marks::LBRACE);
        if ($open === false) {
            return false;
        }
        if ($id !== spl_object_id($read) || $open !== $brace) {
            $end = AttributeParser::read($value, $open, strlen($value), new Attrs());
            $c->attributeText = [spl_object_id($read), $open, $end, false];
        }

        return $c->parsedOffset < $end;
    }

    /**
     * Whether the name of the tag or mention `es[i]` reads on through a smart dash into the text behind it, so that text
     * takes the backslash (row six).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function nameReadsOnPastDash(array $es, int $i): bool
    {
        $dash = $es[$i + 1] ?? null;
        if (!in_array($es[$i]->kind, [NodeType::Tag, NodeType::Mention], true) || $dash?->kind !== NodeType::SmartPunctuation) {
            return false;
        }

        return str_starts_with($dash->string('source') ?? '', Atom::HYPHEN)
            && preg_match('/^[\p{L}\p{N}\p{M}_.\-]/u', Compare::textAt($es, $i + 2)->value ?? '') === 1;
    }

    /**
     * The two possible row-one repairs both escape a brace in a preceding text sibling on this line.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function hasBraceBeforeNode(array $es, int $i): bool
    {
        for ($at = $i - 1; $at >= 0; $at--) {
            if ($es[$at]->isBreak()) {
                break;
            }
            if ($es[$at]->kind === NodeType::Text && str_contains($es[$at]->value ?? '', Marks::LBRACE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the text `next` reads on into the end of the spelling of `node` (carve-js `readsOn`).
     */
    private function stageBReadsOn(Node $node, Node $next): bool
    {
        $value = $next->value ?? '';
        if ($node->field('attrs') !== null) {
            return false;
        }
        if ($node->kind === NodeType::Link || $node->kind === NodeType::Image) {
            return $node->field('refForm') === 'shortcut' && strspn($value, '([', 0, 1) === 1;
        }
        if ($node->kind === NodeType::Mention || $node->kind === NodeType::Tag) {
            return $value !== '' && preg_match('/^[\p{L}\p{N}\p{M}_.\-]/u', $value) === 1;
        }

        return isset(Position::RUN_END[$node->type]) && str_starts_with($value, Atom::TICK);
    }

    /**
     * Row one: the nearest brace before `es[i]` on its line.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeNearestBrace(array $es, int $i): bool
    {
        $crossed = false;
        for ($at = $i - 1; $at >= 0; $at--) {
            $node = $es[$at];
            if ($node->isBreak()) {
                break;
            }
            if ($node->kind !== NodeType::Text) {
                $crossed = true;

                continue;
            }
            $brace = strrpos($node->value ?? '', Marks::LBRACE);
            if ($brace === false) {
                continue;
            }

            // Past another node, only a brace this round already escaped reads on into both: one overlapping stretch.
            // One with a backslash from an earlier round read on into nothing.
            return $crossed ? $this->c->escapesNow($node, $brace) : $this->c->compare()->escapeAt($node, $brace);
        }

        return false;
    }

    /**
     * The parse of the lines the tree node `es[i]` spans. The brace row one looks for stands on its first line, as a
     * break ends the text before the node, so a construct on another line takes no part.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function parsedOnLines(array $es, int $i): array
    {
        $c = $this->c;
        $first = $c->parsed[0]->line ?? null;
        if ($first === null) {
            return $c->parsed;
        }
        $start = $first + $this->breaksIn(array_slice($es, 0, $i));
        $end = $start + $this->breaksIn([$es[$i]]);
        $source = $c->source ?? '';

        return array_values(array_filter(
            $c->parsed,
            fn (Node $node): bool => $node->line === null
                || ($node->line <= $end && $this->endLine($node, $source) >= $start),
        ));
    }

    /**
     * The line where `node` of the parse of `source` ends.
     */
    private function endLine(Node $node, string $source): int
    {
        $line = $node->line ?? 0;
        if ($node->start === null || $node->end === null || $node->end <= $node->start) {
            return $line;
        }

        return $line + substr_count($source, "\n", $node->start, $node->end - $node->start);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function breaksIn(array $nodes): int
    {
        $total = 0;
        foreach ($nodes as $node) {
            $total += substr_count($this->c->w->spell->inline($this->c->w, $node, $this->c->flags), "\n");
        }

        return $total;
    }

    /**
     * A brace glued to another brace before the node reads on into it whatever the rest of the parse holds.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function escapeGluedBrace(array $es, int $i): bool
    {
        $before = Compare::textAt($es, $i - 1);

        return $before !== null && str_ends_with($before->value ?? '', Marks::LBRACE . Marks::LBRACE)
            && $this->c->compare()->escapeAt($before, strlen($before->value ?? '') - 1);
    }
}
