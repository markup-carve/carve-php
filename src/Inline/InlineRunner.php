<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;

/**
 * Runs the inline pass over every leaf the block pass left with content line spans (C2-I-001).
 *
 * @internal
 */
final class InlineRunner
{
    private function __construct(private string $source, private InlineContext $context)
    {
    }

    /**
     * The scans that narrow the formed images (C2-I-074), as in carve-js.
     *
     * @var int
     */
    private const MAX_IMAGE_PASSES = 8;

    /**
     * @param \MarkupCarve\Carve\Node $doc
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     * @param string $s
     *
     * @return void
     */
    public static function run(Node $doc, string $s, InlineContext $ctx): void
    {
        // The pass allocates one array per token; cycle collection over them is quadratic on long contents.
        $gc = gc_enabled();
        gc_disable();
        try {
            (new self($s, $ctx))->walk($doc);
        } finally {
            if ($gc) {
                gc_enable();
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $doc
     *
     * @return void
     */
    private function walk(Node $doc): void
    {
        // Parallel stacks of nodes and their mode bits (HARD_BREAKS, CAPTION), so no array is built per node.
        $nodes = [$doc];
        $modes = [0];
        $top = 1;
        while ($top > 0) {
            $node = $nodes[--$top];
            $bits = $modes[$top];
            // The parser below finishes each new inline subtree. Only children that came from the block pass
            // can still hold source spans, so do not schedule the freshly parsed nodes for another walk.
            $blockChildren = $node->children;
            if ($node->lines !== null) {
                $this->leaf($node, $bits);
            }
            $hard = $bits & Scanner::HARD_BREAKS;
            $caption = null;
            if ($node->f !== []) {
                $hard = $this->slots($node, $hard);
                $caption = $node->f['caption'] ?? null;
            }
            if ($blockChildren !== null) {
                $child = $node->kind === NodeType::Caption ? $hard | Scanner::CAPTION : $hard;
                foreach ($blockChildren as $kid) {
                    $nodes[$top] = $kid;
                    $modes[$top++] = $child;
                }
            }
            if ($caption instanceof Node) {
                $nodes[$top] = $caption;
                $modes[$top++] = $hard;
            }
        }
    }

    /**
     * The inline pass of one leaf that still holds content line spans.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $bits HARD_BREAKS and CAPTION from the walk.
     *
     * @return void
     */
    private function leaf(Node $node, int $bits): void
    {
        $kind = $node->kind;
        $mode = $bits | ($kind === NodeType::Line ? Scanner::LINE_BLOCK : 0) | ($kind === NodeType::CellParagraph ? Scanner::CELL : 0);
        if (isset($node->layout['wrapAt'])) {
            $node->children = self::wrappedCell($this->source, $node, $this->context, $mode);
            $node->lines = null;

            return;
        }
        $node->children = self::parse($this->source, $node->lines ?? [], $this->context, 0, $mode);
        $node->lines = null;
        if ($kind === NodeType::Paragraph && isset($node->f['role']) && !self::holdsRole($node->children, $node->f['role'])) {
            // C2-A-136: source shape may outlive an inline pair stopped by the depth limit.
            unset($node->f['role']);
        }
        if (isset($node->layout['lazyComments'])) {
            $this->appendLazyComments($node);
        }
        if ($node->children === [] && $kind === NodeType::Line) {
            // C2-A-158: a line with no children has no position, also when it held spaces.
            $node->start = -1;
            $node->end = -1;
        }
    }

    /**
     * C2-A-136, C2-B-157: one node of the role, then only the breaks and comments of comment-only lines.
     *
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param mixed $role
     *
     * @return bool
     */
    private static function holdsRole(array $children, mixed $role): bool
    {
        if ($children === [] || $children[0]->type !== $role) {
            return false;
        }
        foreach (array_slice($children, 1) as $child) {
            if ($child->kind !== NodeType::SoftBreak && $child->kind !== NodeType::Comment) {
                return false;
            }
        }

        return true;
    }

    /**
     * The hardbreaks class of a div and the title slot. Returns the hard-break bit for the children.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $hard
     *
     * @return int
     */
    private function slots(Node $node, int $hard): int
    {
        $attrs = $node->attrs();
        if ($node->kind === NodeType::Div && $attrs instanceof Attrs && in_array('hardbreaks', $attrs->classes, true)) {
            $hard = Scanner::HARD_BREAKS;
        }
        $title = $node->f['title'] ?? null;
        if ($title instanceof Node) {
            $node->f['title'] = self::title($node, $title, $this->source, $this->context, 0, $hard !== 0);
        }

        return $hard;
    }

    private function appendLazyComments(Node $node): void
    {
        $comments = $node->layout['lazyComments'] ?? null;
        if (!is_array($comments)) {
            return;
        }
        foreach ($comments as $part) {
            if (
                !is_array($part) || !is_int($part[0] ?? null) || !is_int($part[1] ?? null)
                || !is_string($part[2] ?? null)
            ) {
                continue;
            }
            $comment = Node::span(NodeType::Comment, $part[0], $part[1]);
            $comment->f['form'] = 'line';
            $comment->f['value'] = $part[2];
            $node->children[] = $comment;
        }
    }

    /**
     * C2-A-024, ast-schema.json: the title slot is an inline list; the carrier node of the block pass goes.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Node $title
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     * @param string $s
     * @param int $depth
     * @param bool $hard
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function title(Node $node, Node $title, string $s, InlineContext $ctx, int $depth, bool $hard): array
    {
        $lines = $title->lines;
        if ($lines === null) {
            return $title->children ?? [];
        }

        return $node->kind === NodeType::CodeBlock
            ? self::plainTitle($s, $lines)
            : self::parse($s, $lines, $ctx, $depth, $hard ? Scanner::HARD_BREAKS : 0);
    }

    /**
     * The inline nodes of one content. With `$texts` (a typed parse), what resolution never touches is built readonly
     * (`TypedTexts`); the rest stays engine nodes the typed parse freezes after resolution.
     *
     * @phpstan-return ($texts is null
     *     ? array<\MarkupCarve\Carve\Node>
     *     : array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent>)
     *
     * @param string $s
     * @param array<int> $spans
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     * @param int $depth
     * @param int $mode Bits of the Scanner mode constants.
     * @param \MarkupCarve\Carve\Inline\TypedTexts|null $texts
     *
     * @return array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent>
     */
    public static function parse(
        string $s,
        array $spans,
        InlineContext $ctx,
        int $depth = 0,
        int $mode = 0,
        ?TypedTexts $texts = null,
    ): array {
        if (($mode & Scanner::CELL) !== 0 && count($spans) > 2) {
            // Fragments join their texts in place, on engine nodes.
            return self::cellFragments($s, $spans, $ctx, $depth, $mode);
        }
        if (
            ($mode & Scanner::CELL) !== 0 && $depth === 0 && count($spans) === 2 && $ctx->abbreviations === []
            && isset($s[$spans[0]]) && str_contains('`*/', $s[$spans[0]])
        ) {
            $single = self::singleToken($s, $spans[0], $spans[1]);
            if ($single !== null) {
                return [$texts === null ? $single : $texts->single($single)];
            }
        }
        if (count($spans) === 2) {
            $value = $ctx->plainRun($s, $spans[0], $spans[1]);
            if ($value !== null) {
                $end = $spans[0] + strlen($value);

                return $value === '' ? [] : [$texts === null ? $ctx->text($value, $spans[0], $end) : $texts->text($value, $spans[0], $end)];
            }
        }
        if ($depth === 0 && count($spans) > 2 && $ctx->abbreviations === []) {
            $plain = self::plainLines($s, $spans, $mode, $ctx, $texts);
            if ($plain !== null) {
                return $plain;
            }
        }
        $content = new Content($s, $spans);
        $t = $content->t;
        if ($t === '') {
            return [];
        }
        $len = strlen($t);
        if ($ctx->abbreviations === [] && strcspn($t, Scanner::SPECIALS) === $len && !Finisher::replaces($t)) {
            $start = $content->src(0);
            $end = $content->src($len);

            return [$texts === null ? $ctx->text($t, $start, $end) : $texts->text($t, $start, $end)];
        }
        [$scanner, $tokens] = self::scan($content, $ctx, $depth, $mode);
        // Handed over whole: `Delimiters::run()` frees each token as it reads it only while no list here holds it.
        $items = Delimiters::run($scanner, array_splice($tokens, 0), $depth);
        $finisher = new Finisher($scanner, $ctx, $texts);
        if ($texts !== null) {
            return $finisher->build($items, -1, true);
        }
        // Without typed texts the finisher makes engine nodes only.
        /** @var array<\MarkupCarve\Carve\Node> $nodes */
        $nodes = $finisher->build($items, -1, true);

        return $nodes;
    }

    /**
     * A whole leaf containing one unambiguous inline token needs no scanner, token list, or finisher.
     * All other leaves retain the regular parsing path, including typography and nested constructs.
     *
     * @param string $s
     * @param int $start
     * @param int $end
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    private static function singleToken(string $s, int $start, int $end): ?Node
    {
        $length = $end - $start;
        if ($length < 3) {
            return null;
        }
        $mark = $s[$start];
        if ($mark !== $s[$end - 1]) {
            return null;
        }
        if ($mark === '`') {
            $value = substr($s, $start + 1, $length - 2);
            if ($value === '' || strcspn($value, "`\r\n") !== strlen($value)) {
                return null;
            }
            $node = Node::span(NodeType::Code, $start, $end);
            $node->f['value'] = $value;

            return $node;
        }
        if ($mark !== '*' && $mark !== '/') {
            return null;
        }
        $inner = substr($s, $start + 1, $length - 2);
        if (!ctype_alnum($inner[0]) || !ctype_alnum($inner[-1])) {
            return null;
        }
        if (strcspn($inner, Scanner::SPECIALS . Tables::SMART_TRIGGERS) !== strlen($inner)) {
            return null;
        }
        $node = Node::span($mark === '*' ? NodeType::Strong : NodeType::Emphasis, $start, $end);
        $node->children = [Node::text($inner, $start + 1, $end - 1)];

        return $node;
    }

    /**
     * C2-I-074: a `%%` stays alt source only inside an image that forms. Each further scan keeps the images that formed
     * again, until the set holds.
     *
     * @param \MarkupCarve\Carve\Inline\Content $content
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     * @param int $depth
     * @param int $mode
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, array<int, array<mixed>>}
     */
    private static function scan(Content $content, InlineContext $ctx, int $depth, int $mode): array
    {
        $scanner = new Scanner($content, $ctx, $depth, $mode);
        $tokens = $scanner->scan();
        $plan = null;
        if ($scanner->noteUnclosed) {
            // C2-I-089: behind the first `^[` left open the scan read every caret pair as ordinary, so it holds the
            // note-reading close of each `^[` there; one scan with every caret pair open adds where each would close.
            $notes = $scanner;
            $first = $scanner;
            if ($scanner->capHit) {
                // Behind an unclosed `^[` the cap counted frames the final scan does not open.
                $notes = (new Scanner($content, $ctx, $depth, $mode))->withUncapped();
                $notes->scan();
            }
            $open = (new Scanner($content, $ctx, $depth, $mode))->withCaretsOpen();
            $open->scan();
            $passes = (new NotePasses($content, $ctx, $depth, $mode, $open->noteStates, true))->run();
            if (!$passes->settled) {
                // Past the cap the passes may not settle a long run of unclosed notes: read by the closes alone.
                $passes = (new NotePasses($content, $ctx, $depth, $mode, $open->noteStates, false))->run();
            }
            $plan = [
                $notes->caretCloses,
                $open->caretCloses,
                $notes->caretRefCloses,
                $passes->closedTextNotes(),
                $passes->closingNotes(),
            ];
            $scanner = (new Scanner($content, $ctx, $depth, $mode))->withNotePlan(...$plan);
            if ($notes !== $first) {
                $scanner->withDepths();
            }
            $tokens = $scanner->scan();
            if ($notes !== $first && self::cappedCloses($plan[0], $first, $scanner)) {
                $scanner = (new Scanner($content, $ctx, $depth, $mode))->withNotePlan(...$plan);
                $tokens = $scanner->scan();
            }
        }
        if (!$scanner->percentInImage || !$scanner->percentOutsideFormed()) {
            return [$scanner, $tokens];
        }
        $formed = null;
        for ($pass = 0; $pass < self::MAX_IMAGE_PASSES; $pass++) {
            $next = $formed === null ? $scanner->formed : array_intersect_key($formed, $scanner->formed);
            if ($formed !== null && count($next) === count($formed)) {
                break;
            }
            $formed = $next;
            $scanner = new Scanner($content, $ctx, $depth, $mode, $formed);
            if ($plan !== null) {
                $scanner->withNotePlan(...$plan);
            }
            $tokens = $scanner->scan();
        }

        return [$scanner, $tokens];
    }

    /**
     * C2-I-118: a swallowed note read with as many entries open as in the final reading closes where the capped first
     * scan closed it, unless it reads on its own from the outermost note. Returns whether a close changed.
     *
     * @param array<int, int> $closes The uncapped closes, updated in place.
     * @param \MarkupCarve\Carve\Inline\Scanner $first
     * @param \MarkupCarve\Carve\Inline\Scanner $final
     */
    private static function cappedCloses(array &$closes, Scanner $first, Scanner $final): bool
    {
        $changed = false;
        foreach ($first->depthAt as $start => $open) {
            if (isset($first->ownReads[$start]) || ($final->depthAt[$start] ?? -1) !== $open) {
                continue;
            }
            $close = $first->caretCloses[$start] ?? null;
            if ($close === ($closes[$start] ?? null)) {
                continue;
            }
            if ($close === null) {
                unset($closes[$start]);
            } else {
                $closes[$start] = $close;
            }
            $changed = true;
        }

        return $changed;
    }

    /**
     * Lines with no special character and nothing to replace: the nodes the scanner and finisher make, without them.
     *
     * @phpstan-return ($texts is null
     *     ? array<\MarkupCarve\Carve\Node>|null
     *     : array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent>|null)
     *
     * @param string $s
     * @param array<int> $spans
     * @param int $mode
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     * @param \MarkupCarve\Carve\Inline\TypedTexts|null $texts
     *
     * @return array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent>|null Null when a line needs the scanner.
     */
    private static function plainLines(string $s, array $spans, int $mode, InlineContext $ctx, ?TypedTexts $texts): ?array
    {
        $type = ($mode & Scanner::HARD_BREAKS) !== 0 ? NodeType::HardBreak : NodeType::SoftBreak;
        $out = [];
        $end = -1;
        $n = count($spans);
        $specials = Scanner::SPECIALS . Tables::SMART_TRIGGERS;
        for ($k = 0; $k + 1 < $n; $k += 2) {
            $start = $spans[$k];
            $length = max(0, $spans[$k + 1] - $start);
            if (strcspn($s, $specials, $start, $length) !== $length) {
                return null;
            }
            $value = substr($s, $start, $length);
            if ($value !== '' && ($value[-1] === ' ' || $value[-1] === "\t")) {
                $value = rtrim($value, " \t");
            }
            if ($k > 0 && $value !== '' && ($value[0] === ' ' || $value[0] === "\t")) {
                // The break takes the spaces that open the next line (Scanner::lineBreak).
                $lead = strspn($value, " \t");
                $start += $lead;
                $value = substr($value, $lead);
            }
            if ($value === '') {
                return null;
            }
            if ($k > 0) {
                $out[] = $texts === null ? $ctx->node($type, $end, $start) : $texts->lineBreak($type === NodeType::HardBreak, $end, $start);
            }
            $end = $start + strlen($value);
            $out[] = $texts === null ? $ctx->text($value, $start, $end) : $texts->text($value, $start, $end);
        }

        return $out;
    }

    /**
     * G-inline-6: the quoted title of a code fence is one text, its escapes read as in a quoted value
     * (C2-I-033); a text that lost a backslash has no position (C2-A-158).
     *
     * @param string $s
     * @param array<int> $spans
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function plainTitle(string $s, array $spans): array
    {
        $start = $spans[0] ?? 0;
        $end = $spans[count($spans) - 1] ?? $start;
        $raw = substr($s, $start, max(0, $end - $start));
        // C2-I-033: one escape and one character class, linear; code fence titles only, not a hot path.
        $value = (string)preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $raw);

        return [$value === $raw ? Node::text($value, $start, $end) : Node::text($value, -1, -1)];
    }

    /**
     * C2-B-184, C2-B-223: each physical fragment is one inline content, joined by text spaces.
     *
     * @param string $s
     * @param array<int> $spans
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     * @param int $depth
     * @param int $mode
     * @param array<int, array{0: int, 1: int}>|null $joins Per fragment pair, the child that holds its joining space and
     *   the offset behind it.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function cellFragments(
        string $s,
        array $spans,
        InlineContext $ctx,
        int $depth,
        int $mode,
        ?array &$joins = null,
    ): array {
        $out = [];
        $n = count($spans);
        for ($i = 0; $i < $n; $i += 2) {
            if ($spans[$i + 1] <= $spans[$i]) {
                continue;
            }
            $piece = self::parse($s, [$spans[$i], $spans[$i + 1]], $ctx, $depth, $mode);
            if ($piece === []) {
                continue;
            }
            if ($out !== []) {
                self::appendText($out, Node::text(' ', -1, -1));
                $last = $out[count($out) - 1];
                $joins[intdiv($i, 2)] = [count($out) - 1, strlen(is_string($last->f['value'] ?? null) ? $last->f['value'] : '')];
            } else {
                // C2-L-048: content that starts in a continuation row has no joining space.
                $joins[intdiv($i, 2)] = [0, 0];
            }
            foreach ($piece as $node) {
                if ($node->kind === NodeType::Text) {
                    self::appendText($out, $node);
                } else {
                    $out[] = $node;
                }
            }
        }

        return $out;
    }

    /**
     * C2-L-020: a cell joined from continuation rows records where each row's fragment starts, as the child of its
     * paragraph and the offset in that child's value; LayoutBuilder writes them as the `wraps` of the cell.
     *
     * @param string $s
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     * @param int $mode
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function wrappedCell(string $s, Node $node, InlineContext $ctx, int $mode): array
    {
        $joins = [];
        $children = self::cellFragments($s, $node->lines ?? [], $ctx, 0, $mode, $joins);
        $at = is_array($node->layout['wrapAt'] ?? null) ? $node->layout['wrapAt'] : [];
        $wraps = [];
        foreach ($joins ?? [] as $pair => [$child, $offset]) {
            $place = $at[$pair] ?? null;
            $line = is_array($place) && is_int($place[0] ?? null) ? $place[0] : 0;
            $row = is_array($place) && is_int($place[1] ?? null) ? $place[1] : 0;
            $col = is_array($place) && is_int($place[2] ?? null) ? $place[2] : 0;
            if ($line > 0) {
                $wraps[] = ['line' => $line, 'child' => $child, 'offset' => $offset, 'row' => $row, 'col' => $col];
            }
        }
        $node->layout['cellWraps'] = $wraps;

        return $children;
    }

    /**
     * C2-A-094: adjacent text fragments are one node; a synthetic join has no source position.
     *
     * @param array<\MarkupCarve\Carve\Node> $out
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return void
     */
    private static function appendText(array &$out, Node $node): void
    {
        $last = $out === [] ? null : $out[count($out) - 1];
        if ($last === null || $last->kind !== NodeType::Text) {
            $out[] = $node;

            return;
        }
        $left = $last->f['value'] ?? null;
        $right = $node->f['value'] ?? null;
        if (!is_string($left) || !is_string($right)) {
            $out[] = $node;

            return;
        }
        $last->f['value'] = $left . $right;
        if ($last->end >= 0 && $last->end === $node->start) {
            $last->end = $node->end;
        } else {
            $last->start = -1;
            $last->end = -1;
        }
    }
}
