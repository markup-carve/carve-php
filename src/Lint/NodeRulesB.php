<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;

/**
 * The second half of the carve-js node rules (`lint/structure.ts`), one method per JS rule function, and the checks that run
 * after the walk.
 *
 * @phpstan-type OpenerScan array{
 *     openers: array<int, array{0: int, 1: int, 2: string}>,
 *     formed: array<int, array{0: int, 1: int}>,
 *     content: array<int, array{0: int, 1: int, 2: int}>,
 *     started: bool,
 *     scopes: int,
 * }
 *
 * @internal
 */
final class NodeRulesB
{
    /**
     * @var array<string, true> The inline leaf blocks a braced opener pairs in.
     */
    private const OPENER_LEAVES = [
        'paragraph' => true,
        'heading' => true,
        'definition_term' => true,
        'cell_paragraph' => true,
        'line' => true,
        'citation_definition' => true,
        'leaf_extension' => true,
    ];

    /**
     * @var array<string, true> C2-I-007: a delimiter pairs only inside its bracket.
     */
    private const BRACKETS = [
        'link' => true,
        'span' => true,
        'inline_footnote' => true,
        'inline_extension' => true,
    ];

    /**
     * @var array<string, true> The spans whose marks a closer can stand in.
     */
    private const BRACED_SPANS = [
        'emphasis' => true,
        'strong' => true,
        'underline' => true,
        'strike' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
        'insert' => true,
        'delete' => true,
    ];

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    public static function commentInLabel(Node $node, string $path, Context $c): void
    {
        $pos = Support::pos($node);
        if (!$node instanceof Comment || $node->form !== CommentForm::Line || $pos === null) {
            return;
        }
        $parent = Support::parent($path);
        if ($parent !== null && ($c->nodeTypes[$parent] ?? null) === 'inline_footnote') {
            return;
        }
        $line = $c->lines[$pos->startLine - 1] ?? null;
        $range = Support::bounds($node);
        if ($line === null || $range === null) {
            return;
        }
        if (self::commentHidesLabelClose($line->text, $range[0] - $line->start)) {
            $c->report('comment-in-reference-label', $range[0], $range[1], $path);
        }
    }

    /**
     * C2-I-076 and C2-I-077 require an unescaped closer in the comment itself.
     */
    private static function commentHidesLabelClose(string $line, int $comment): bool
    {
        $at = $comment;
        while (($at = strpos($line, ']', $at)) !== false) {
            if (!self::escaped($line, $at)) {
                return self::inReferenceLabel($line, $comment);
            }
            $at++;
        }

        return false;
    }

    /**
     * Track whether each unmatched bracket opens an inline note. Only an ordinary
     * pair can introduce a full reference, and notes cannot nest (C2-I-072, C2-I-087).
     */
    private static function inReferenceLabel(string $line, int $comment): bool
    {
        $notes = [];
        $pairEnd = -1;
        $full = $footnote = false;
        for ($at = 0; $at < $comment; $at++) {
            $at += strcspn($line, '[]', $at, $comment - $at);
            if ($at === $comment || self::escaped($line, $at)) {
                continue;
            }
            if ($line[$at] === ']') {
                $pairEnd = array_pop($notes) === false ? $at : -1;
                $full = $footnote = false;

                continue;
            }
            $note = $at > 0 && $line[$at - 1] === '^' && !self::escaped($line, $at - 1);
            $notes[] = $note;
            $full = $pairEnd >= 0 && $pairEnd === $at - 1;
            $footnote = $line[$at + 1] === '^';
        }

        return $full || ($footnote && !in_array(true, $notes, true));
    }

    /**
     * C2-I-059: a braced opener left as text in a bare strong or emphasis, reported when a braced closer of its mark in
     * the same content would pair with it. A port of the carve-js scan (`lint/structure.ts`).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    public static function bracedSpanAsText(Node $node, string $path, Context $c): void
    {
        if (!$node instanceof Text) {
            return;
        }
        $parent = Support::parent($path);
        $type = $parent === null ? null : ($c->nodeTypes[$parent] ?? null);
        $range = Support::bounds($node);
        if ($parent === null || ($type !== 'strong' && $type !== 'emphasis') || $range === null) {
            return;
        }
        $brace = strpos($c->source, '{', $range[0]);
        if ($brace === false || $brace >= $range[1]) {
            return;
        }
        $leaf = $parent;
        while ($leaf !== null && !isset(self::OPENER_LEAVES[$c->nodeTypes[$leaf] ?? ''])) {
            $leaf = Support::parent($leaf);
        }
        if ($leaf === null) {
            return;
        }
        $c->closerStarts[$leaf] ??= self::pairedOpeners($leaf, $c);
        foreach ($c->closerStarts[$leaf][$path] ?? [] as $at) {
            $c->report('braced-span-opener-as-text', $at, $at + 2, $path);
        }
    }

    /**
     * Whether an odd run of backslashes stands right before a byte.
     *
     * @param string $text
     * @param int $at
     *
     * @return bool
     */
    private static function escaped(string $text, int $at): bool
    {
        $escapes = 0;
        while ($at - 1 - $escapes >= 0 && $text[$at - 1 - $escapes] === '\\') {
            $escapes++;
        }

        return $escapes % 2 === 1;
    }

    /**
     * The text openers of a leaf block that a braced closer of their content pairs with, by the path of their text node.
     * Scope 0 is the leaf block, each bracket its own scope (C2-I-007).
     *
     * @param string $leaf
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return array<string, array<int, int>>
     */
    private static function pairedOpeners(string $leaf, Context $c): array
    {
        $node = $c->layout->node($leaf);
        $range = $node === null ? null : Support::bounds($node);
        if ($node === null || $range === null) {
            return [];
        }
        $scan = ['openers' => [], 'formed' => [], 'content' => [], 'started' => false, 'scopes' => 0];
        foreach (Support::kids($node) as $i => $kid) {
            self::collectOpeners($kid, $leaf . '/children/' . $i, 0, false, $scan, $c);
        }
        if ($scan['openers'] === []) {
            return [];
        }
        [$start, $end] = $range;
        $inside = [];
        foreach ($scan['content'] as [$from, $to, $scope]) {
            for ($at = $from; $at < $to; $at++) {
                $inside[$at] = $scope + 1;
            }
        }
        $events = [];
        foreach ($scan['openers'] as $index => [$at, $scope]) {
            $events[] = [$at, $scope, $index];
        }
        foreach ($scan['formed'] as [$at, $scope]) {
            $events[] = [$at, $scope, -1];
        }
        usort($events, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $next = 0;
        $count = count($events);
        $stacks = [];
        $paired = [];
        $from = $start + 1;
        while (($at = strpos($c->source, '}', $from)) !== false && $at < $end) {
            $from = $at + 1;
            while ($next < $count && $events[$next][0] < $at - 1) {
                [$opener, $scope, $index] = $events[$next++];
                $stacks[$scope][] = [$c->source[$opener + 1], $index];
            }
            $mark = $c->source[$at - 1];
            $scope = $inside[$at] ?? 0;
            if (
                $scope === 0 || ($inside[$at - 1] ?? 0) !== $scope || !isset(Tables::BRACED_MARKS[$mark])
                || self::escapedInside($at - 1, $start, $inside, $c->source)
            ) {
                continue;
            }
            $taken = self::closeNearest($stacks[$scope - 1], $mark);
            if ($taken >= 0) {
                [$opener, , $path] = $scan['openers'][$taken];
                $paired[$path][] = $opener;
            }
        }

        return $paired;
    }

    /**
     * Collects the text openers, the braced openers of formed spans and the content a closer can stand in: text minus
     * valid attribute blocks, smart punctuation and span marks, no atom (C2-W-107).
     *
     * @phpstan-param OpenerScan $scan
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param int $scope
     * @param bool $bare Whether the parent is a bare strong or emphasis.
     * @param array $scan
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    private static function collectOpeners(Node $node, string $path, int $scope, bool $bare, array &$scan, Context $c): void
    {
        $type = $node->type()->value;
        $range = Support::bounds($node);
        if (isset(self::OPENER_LEAVES[$type]) || $range === null) {
            return;
        }
        if (isset(self::BRACKETS[$type])) {
            $scope = ++$scan['scopes'];
        }
        $kids = Support::kids($node);
        if (isset(self::BRACED_SPANS[$type])) {
            self::spanMarks($kids, $range, $scope, $scan, $c->source);
        }
        if ($type === 'text') {
            if ($bare) {
                self::textOpeners($path, $range, $scope, $scan, $c->source);
            }
            if ($scan['started']) {
                self::textContent($range, $scope, $scan, $c->source);
            }

            return;
        }
        if ($type === 'smart_punctuation') {
            if ($scan['started']) {
                $scan['content'][] = [$range[0], $range[1], $scope];
            }

            return;
        }
        $opens = ($type === 'strong' || $type === 'emphasis') && $c->source[$range[0]] !== '{';
        foreach ($kids as $i => $kid) {
            self::collectOpeners($kid, $path . '/children/' . $i, $scope, $opens, $scan, $c);
        }
    }

    /**
     * The marks of a span with content are where a closer can stand; a braced span's opener takes closers too (C2-I-058).
     *
     * @phpstan-param OpenerScan $scan
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $kids
     * @param array{0: int, 1: int} $range
     * @param int $scope
     * @param array $scan
     * @param string $source
     *
     * @return void
     */
    private static function spanMarks(array $kids, array $range, int $scope, array &$scan, string $source): void
    {
        $last = $kids === [] ? null : Support::bounds($kids[array_key_last($kids)]);
        if ($last === null) {
            return;
        }
        $width = $source[$range[0]] === '{' ? 2 : 1;
        if ($width === 2) {
            $scan['formed'][] = [$range[0], $scope];
        }
        $scan['content'][] = [$range[0], $range[0] + $width, $scope];
        $scan['content'][] = [$last[1], $last[1] + $width, $scope];
    }

    /**
     * The braced openers left as text in a text child of a bare strong or emphasis, in source order.
     *
     * @phpstan-param OpenerScan $scan
     *
     * @param string $path
     * @param array{0: int, 1: int} $range
     * @param int $scope
     * @param array $scan
     * @param string $source
     *
     * @return void
     */
    private static function textOpeners(string $path, array $range, int $scope, array &$scan, string $source): void
    {
        $memo = new AttributeMemo();
        for ($at = $range[0]; $at + 1 < $range[1]; $at++) {
            if ($source[$at] !== '{' || self::escaped($source, $at)) {
                continue;
            }
            // C2-I-043: a valid attribute block at a brace comes before a braced opener.
            $block = self::attributeBlockEnd($source, $at, $range[1], $memo);
            if ($block >= 0) {
                $at = $block - 1;

                continue;
            }
            if (isset(Tables::BRACED_MARKS[$source[$at + 1]])) {
                $scan['openers'][] = [$at, $scope, $path];
                $scan['started'] = true;
            }
        }
    }

    /**
     * C2-I-043: a valid attribute block left as text is still an atom, so no closer stands in it.
     *
     * @phpstan-param OpenerScan $scan
     *
     * @param array{0: int, 1: int} $range
     * @param int $scope
     * @param array $scan
     * @param string $source
     *
     * @return void
     */
    private static function textContent(array $range, int $scope, array &$scan, string $source): void
    {
        [$from, $end] = $range;
        $memo = new AttributeMemo();
        for ($at = $from; $at < $end; $at++) {
            if ($source[$at] !== '{' || self::escaped($source, $at)) {
                continue;
            }
            $after = self::attributeBlockEnd($source, $at, $end, $memo);
            if ($after < 0) {
                continue;
            }
            if ($at > $from) {
                $scan['content'][] = [$from, $at, $scope];
            }
            $from = $after;
            $at = $after - 1;
        }
        if ($end > $from) {
            $scan['content'][] = [$from, $end, $scope];
        }
    }

    /**
     * The offset behind a valid attribute block with at least one part at `$at` (C2-I-028), or -1.
     *
     * @param string $source
     * @param int $at
     * @param int $end
     * @param \MarkupCarve\Carve\AttributeMemo $memo
     *
     * @return int
     */
    private static function attributeBlockEnd(string $source, int $at, int $end, AttributeMemo $memo): int
    {
        $after = AttributeParser::read($source, $at, $end, new Attrs(), false, $memo);

        return $after > 0 ? $after : -1;
    }

    /**
     * C2-I-058, C2-I-059: a closer takes the nearest open opener of its mark and removes every opener above it. Returns
     * the index of the text opener it takes, or -1.
     *
     * @param array<int, array{0: string, 1: int}>|null $stack
     * @param string $mark
     *
     * @return int
     */
    private static function closeNearest(?array &$stack, string $mark): int
    {
        if ($stack === null) {
            return -1;
        }
        $marks = array_column($stack, 0);
        if (!in_array($mark, $marks, true)) {
            return -1;
        }
        while ($stack !== []) {
            [$top, $index] = array_pop($stack);
            if ($top === $mark) {
                return $index;
            }
        }

        return -1;
    }

    /**
     * Whether a backslash run of the content, right before `$at`, escapes it.
     *
     * @param int $at
     * @param int $start
     * @param array<int, int> $inside
     * @param string $source
     *
     * @return bool
     */
    private static function escapedInside(int $at, int $start, array $inside, string $source): bool
    {
        $slashes = 0;
        while ($at - 1 - $slashes >= $start && ($inside[$at - 1 - $slashes] ?? 0) !== 0 && $source[$at - 1 - $slashes] === '\\') {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    public static function nonDescriptiveLink(Node $node, string $path, Context $c): void
    {
        if (!$node instanceof Link || $node->href === null) {
            return;
        }
        if (self::linkHasImage($node)) {
            return;
        }
        $children = Support::kids($node);
        $value = self::foldLinkText(DataModel::plain($children));
        if (!self::genericLinkText($value) || self::specificAriaLabel($node)) {
            return;
        }

        Support::reportNode('non-descriptive-link-text', $node, $path, $c);
    }

    /**
     * An image anywhere in a node's fields: its children, title, slots and payloads.
     */
    private static function linkHasImage(object $value): bool
    {
        if ($value instanceof Image) {
            return true;
        }
        foreach ((array)$value as $field) {
            if (is_object($field) ? self::linkHasImage($field) : is_array($field) && self::listHasImage($field)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $values
     */
    private static function listHasImage(array $values): bool
    {
        foreach ($values as $item) {
            if (is_object($item) ? self::linkHasImage($item) : is_array($item) && self::listHasImage($item)) {
                return true;
            }
        }

        return false;
    }

    private static function foldLinkText(string $text): string
    {
        return strtolower(Support::trim((string)preg_replace('/[\x09-\x0D ]+/', ' ', $text)));
    }

    private static function genericLinkText(string $text): bool
    {
        return in_array($text, ['here', 'click here', 'read more'], true);
    }

    private static function specificAriaLabel(Node $node): bool
    {
        foreach (Support::keyValues($node) as [$key, $value]) {
            $folded = self::foldLinkText($value);
            if (strtolower($key) === 'aria-label' && $folded !== '' && !self::genericLinkText($folded)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The checks that need the whole tree (the JS `finishStructure`).
     *
     * @param \MarkupCarve\Carve\Lint\Context $c
     *
     * @return void
     */
    public static function finish(Context $c): void
    {
        self::suppressUnreferencedFootnotePlatforms($c);
    }

    private static function suppressUnreferencedFootnotePlatforms(Context $c): void
    {
        $prefixes = [];
        foreach ($c->footnoteDefinitions as [$node, $path]) {
            if (!isset($c->usedFootnotes[$node->key])) {
                $prefixes[] = $path . '/';
            }
        }
        if ($prefixes === []) {
            return;
        }
        foreach ($c->diagnostics as $index => $entry) {
            if ($entry->code->value !== 'platform-issue-reference' && $entry->code->value !== 'platform-mention-token') {
                continue;
            }
            foreach ($prefixes as $prefix) {
                if (str_starts_with((string)$entry->path, $prefix)) {
                    unset($c->diagnostics[$index], $c->findingLines[$index]);

                    break;
                }
            }
        }
        $c->diagnostics = array_values($c->diagnostics);
        $c->findingLines = array_values($c->findingLines);
    }
}
