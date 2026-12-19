<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use LogicException;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Writer\Context;
use MarkupCarve\Carve\Writer\Inline;
use MarkupCarve\Carve\Writer\RepairTrace;
use MarkupCarve\Carve\Writer\State;
use MarkupCarve\Carve\Writer\Text;

/**
 * `Spell` over the PHP inline writer: the nodes are written as one inline list of a paragraph, with the escapes of the
 * writer state keyed by the paths the nodes take in that list. `IN_CELL`, `IN_BRACKET`, `IN_EMPHASIS` and `IN_STRONG`
 * set the matching context; the note flag has no context of its own in the PHP writer, which reads it from the tree.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class TreeSpell implements Spell
{
    /**
     * @var int
     */
    private const PATH_MAP_BYTES = 4_194_304;

    /**
     * @var int
     */
    private const INLINE_MEMO_SIZE = 8192;

    /**
     * @var int
     */
    private const INLINE_MEMO_BYTES = 4_194_304;

    /**
     * @var string
     */
    private const LIST = '/children/0/children';

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $flags
     */
    public function inlines(WriterState $w, array $nodes, int $flags): string
    {
        return $this->write($w, $nodes, $flags, -1);
    }

    /**
     * carve-js `writeInline`: the node alone, not as a list, so nothing is placed for the end of a list. The PHP
     * writer reads the end of a list from `next` -1; 0 stands for a following character that is no mark.
     */
    public function inline(WriterState $w, Node $node, int $flags): string
    {
        return $this->write($w, [$node], $flags, 0);
    }

    public function inlineForResync(WriterState $w, Node $node, int $flags): string
    {
        if (
            $node->kind === NodeType::Code && $node->children() === []
            && (($flags & self::IN_CELL) === 0 || !str_contains($node->value ?? '', "\n"))
            && array_diff(array_keys($node->fieldMap()), ['type', 'value', 'pos']) === []
        ) {
            return $w->shared->codeSpells[$node] ??= Inline::codeSpan($node->value ?? '');
        }
        $key = self::inlineKey($w, $node, $flags);
        if (isset($w->shared->inlineSpells[$key])) {
            return $w->shared->inlineSpells[$key][1];
        }
        $before = [
            $w->escapes, $w->forms, $w->glued, $w->bracedAnyway, $w->lost, $w->lostKeys,
            $w->raws, $w->linkPlaced, $w->caseEightLinks, $w->lossLog, $w->sawLink, $w->pass?->braced,
            $w->text->writeState(),
        ];
        $source = $this->write($w, [$node], $flags, 0);
        if (
            strlen($source) <= self::INLINE_MEMO_BYTES && $before === [
                $w->escapes, $w->forms, $w->glued, $w->bracedAnyway, $w->lost, $w->lostKeys,
                $w->raws, $w->linkPlaced, $w->caseEightLinks, $w->lossLog, $w->sawLink, $w->pass?->braced,
                $w->text->writeState(),
            ]
        ) {
            $sourceLength = strlen($source);
            while (true) {
                $entries = count($w->shared->inlineSpells);
                if (
                    $entries < self::INLINE_MEMO_SIZE
                    && $w->shared->inlineBytes + $sourceLength <= self::INLINE_MEMO_BYTES
                ) {
                    break;
                }
                $oldest = array_key_first($w->shared->inlineSpells);
                if ($oldest === null) {
                    break;
                }
                $removed = $w->shared->inlineSpells[$oldest];
                unset($w->shared->inlineSpells[$oldest]);
                $w->shared->inlineBytes -= strlen($removed[1]);
            }
            $w->shared->inlineSpells[$key] = [$node, $source];
            $w->shared->inlineBytes += $sourceLength;
        }

        return $source;
    }

    public function plainTextLength(WriterState $w, Node $node, int $flags): ?int
    {
        if ($w->text->recorded !== null || $w->text->captionTexts !== null) {
            return null;
        }
        $id = spl_object_id($node);
        $plain = $w->shared->plainTexts[$node] ??= $node->kind === NodeType::Text
            && $node->children() === []
            && array_diff(array_keys($node->fieldMap()), ['type', 'value', 'pos']) === [];
        $value = $node->value ?? '';
        if (!$plain || $value === '' || str_contains($value, "\n") || str_contains($value, "\r")) {
            return null;
        }
        if (!str_contains($value, Atom::ESCAPE) && (($flags & self::IN_CELL) === 0 || !str_contains($value, Shape::PIPE))) {
            $recorded = $w->escapes[$id] ?? [];
            $size = count($recorded);

            return strlen($value) + ($size <= 1 ? $size : count(array_flip($recorded)));
        }

        // The traced text writer doubles a literal backslash before punctuation even inside a quoted brace value.
        // Merge those positions with requested escapes and cell pipes, which can name the same byte.
        $offsets = array_fill_keys($w->escapesOf($node), true);
        $length = strlen($value);
        $marks = Atom::ESCAPE . Shape::PIPE;
        for ($at = strcspn($value, $marks); $at < $length; $at += 1 + strcspn($value, $marks, $at + 1)) {
            if ($value[$at] === Shape::PIPE) {
                if (($flags & self::IN_CELL) !== 0) {
                    $offsets[$at] = true;
                }
            } elseif ($at + 1 < $length && ($value[$at + 1] === ' ' || Text::isPunct($value[$at + 1]))) {
                $offsets[$at] = true;
            }
        }

        return $length + count($offsets);
    }

    private static function inlineKey(WriterState $w, Node $root, int $flags): string
    {
        $id = spl_object_id($root);
        if (!isset($w->shared->inlineMembers[$root])) {
            $ids = [];
            $pending = [$root];
            while (($node = array_pop($pending)) !== null) {
                $ids[] = spl_object_id($node);
                // Every node list, so the pairs of a ruby count too.
                foreach ($node->slotLists() as $list) {
                    array_push($pending, ...$list);
                }
            }
            $w->shared->inlineMembers[$root] = $ids;
        }
        $local = [];
        foreach ($w->shared->inlineMembers[$root] as $member) {
            $state = [
                $w->escapes[$member] ?? null, $w->forms[$member] ?? null,
                isset($w->glued[$member]), isset($w->bracedAnyway[$member]),
                isset($w->lost[$member]), $w->lostKeys[$member] ?? null,
                $w->raws[$member] ?? null, $w->linkPlaced[$member] ?? null,
                isset($w->caseEightLinks[$member]),
            ];
            if ($state !== [null, null, false, false, false, null, null, null, false]) {
                $local[$member] = $state;
            }
        }

        return hash('xxh3', serialize([
            $id, $flags, $w->linkFallback, $w->sawLink, $w->pass !== null, $local, $w->text->writeState(),
        ]));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $next
     * @param int $flags
     */
    private function write(WriterState $w, array $nodes, int $flags, int $next): string
    {
        if ($nodes === []) {
            return '';
        }
        $w->treeGroupState()->loseWritten($nodes);
        $paths = self::textPaths($w->shared, $nodes);
        $escapes = [];
        foreach ($paths as $id => $locations) {
            $offsets = $w->escapes[$id] ?? [];
            foreach ($locations as $path) {
                foreach ($offsets as $offset) {
                    $escapes[$path][$offset] = true;
                }
            }
        }
        [$list, $forms] = $this->writtenInput($w, $nodes, $flags);
        $state = new State([], false, false, $w->text, $w->compare);
        $state->checkForms = $forms;
        $state->caseEightLinks = $this->caseEightPaths($w, $paths);
        $state->repairTrace = new RepairTrace($escapes, false);
        $c = new Context();
        $c->counts = Inline::counts($list);
        $c->inCell = ($flags & self::IN_CELL) !== 0;
        $c->inBracket = ($flags & self::IN_BRACKET) !== 0;
        $c->openEnd = true;
        // The paired nodes around the list: a nested one of the same type takes the braced form (C2-W-069).
        foreach ([self::IN_EMPHASIS => 'emphasis', self::IN_STRONG => 'strong'] as $flag => $type) {
            if (($flags & $flag) !== 0) {
                $c->open[$type] = 1;
                $c->marks .= Marks::BARE[$type];
            }
        }
        $c->writerState = $state;
        foreach ($nodes as $at => $node) {
            if ($node->path === '' && isset($w->shared->lostContent[spl_object_id($node)])) {
                $c->markTexts[self::LIST . '/' . $at] = true;
            }
        }
        $outer = $w->text->group->startSpelled();
        try {
            $out = (new Inline($state))->content($list, self::LIST, $c, $next);
        } finally {
            $glued = $w->text->group->takeSpelled($outer);
        }
        // carve-js `gluedPart` braces a pair glued to its neighbors in every write, a probe's and a spelling's too.
        if ($glued !== []) {
            $w->treeGroupState()->glue($nodes, $glued, self::LIST);
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $flags
     *
     * @throws \LogicException For a node that is no read-back view.
     *
     * @return array{array<int, \MarkupCarve\Carve\Ast\Node>, array<string, bool>}
     */
    private function writtenInput(WriterState $w, array $nodes, int $flags): array
    {
        $list = [];
        $forms = [];
        $open = [];
        foreach ([self::IN_EMPHASIS => 'emphasis', self::IN_STRONG => 'strong'] as $flag => $type) {
            if (($flags & $flag) !== 0) {
                $open[$type] = true;
            }
        }
        foreach ($nodes as $at => $node) {
            $child = $node->readonly();
            if ($child === null) {
                throw new LogicException('A written node has no readonly node: ' . $node->path);
            }
            $list[] = $child;
            $w->treeGroupState()->markReadonlyForms($node, self::LIST . '/' . $at, $open, $forms);
        }

        return [$list, $forms];
    }

    /**
     * Where the text `node` from `from` ends after `bytes` of its written form (carve-js `spelledEnd`): each asked
     * escape and each backslash of C2-W-097 and pipe of C2-W-098 add one byte.
     */
    public function spelledEnd(WriterState $w, Node $node, int $from, int $bytes, int $flags): int
    {
        $value = $node->value ?? '';
        $escapes = $w->escapesOf($node);
        $count = count($escapes);
        $next = $w->firstEscapeFrom($node, $from);
        $rest = $bytes;
        $cursor = [0, false, ''];
        $valueLength = strlen($value);
        for ($at = $from; $rest > 0 && $at < $valueLength; $at++) {
            $asked = false;
            // A repair can list an offset twice; the writer places one backslash for it.
            while ($next < $count && $escapes[$next] === $at) {
                $asked = true;
                $next++;
            }
            $rest -= 1 + ($asked || self::alwaysEscaped($value, $at, $flags, $cursor) ? 1 : 0);
        }

        return $rest === 0 ? $at : -1;
    }

    /**
     * The escapes the text `$node` is written with: those asked for and those of C2-W-097 and C2-W-098 (carve-js
     * `escapeOffsets`).
     *
     * @return list<int>
     */
    public function escapeOffsets(WriterState $w, Node $node, int $flags): array
    {
        $offsets = array_flip($w->escapesOf($node));
        $value = $node->value ?? '';
        if (str_contains($value, Atom::ESCAPE) || (($flags & self::IN_CELL) !== 0 && str_contains($value, Shape::PIPE))) {
            $cursor = [0, false, ''];
            $valueLength = strlen($value);
            for ($at = 0; $at < $valueLength; $at++) {
                if (self::alwaysEscaped($value, $at, $flags, $cursor)) {
                    $offsets[$at] = true;
                }
            }
        }
        $list = array_keys($offsets);
        sort($list);

        return $list;
    }

    /**
     * Whether the character `at` of a text takes a backslash whatever the reparse finds (carve-js `alwaysEscaped`):
     * a backslash that the next character of the same text would make an escape (C2-W-097), outside a quoted brace
     * value (C2-I-033), and a pipe in a cell (C2-W-098).
     *
     * @param string $value
     * @param int $at
     * @param int $flags
     * @param array{int, bool, string} $cursor The scan of `inQuotedBrace`: its offset, inside a brace, the open quote.
     */
    private static function alwaysEscaped(string $value, int $at, int $flags, array &$cursor): bool
    {
        $char = $value[$at];
        if ($char === Shape::PIPE) {
            return ($flags & self::IN_CELL) !== 0;
        }
        if ($char !== Atom::ESCAPE || $at + 1 >= strlen($value)) {
            return false;
        }
        $next = $value[$at + 1];

        return ($next === ' ' || Compare::isAsciiPunctuation($next)) && !self::inQuotedBrace($value, $at, $cursor);
    }

    /**
     * C2-I-033: a quoted brace value is opaque, including its backslashes (carve-js `inQuotedBrace`).
     *
     * @param string $value
     * @param int $at
     * @param array{int, bool, string} $cursor
     */
    private static function inQuotedBrace(string $value, int $at, array &$cursor): bool
    {
        while ($cursor[0] < $at) {
            $char = $value[$cursor[0]];
            if ($cursor[2] !== '') {
                if ($char === Atom::ESCAPE) {
                    $cursor[0] += 2;

                    continue;
                }
                if ($char === $cursor[2]) {
                    $cursor[2] = '';
                }
            } elseif ($char === Marks::LBRACE) {
                $cursor[1] = true;
            } elseif ($char === Marks::RBRACE) {
                $cursor[1] = false;
            } elseif ($cursor[1] && isset(Marks::ATTRIBUTE_QUOTES[$char])) {
                $cursor[2] = $char;
            }
            $cursor[0]++;
        }

        return $cursor[2] !== '';
    }

    /**
     * C2-W-080: a div whose last class is `hardbreaks`, with no title or group label and no soft break below, is
     * written with the hard-break opener (`Blocks::usesHardBreakOpener` with no fact).
     */
    public function usesHardBreakOpener(WriterState $w, Node $div): bool
    {
        $attrs = $div->field('attrs');
        $classes = is_array($attrs) && is_array($attrs['classes'] ?? null) ? $attrs['classes'] : [];
        if ($classes === [] || end($classes) !== 'hardbreaks' || $div->field('title') !== null || $div->hasSlot('title')) {
            return false;
        }

        $fact = $w->groupWriter instanceof TreeGroupWriter ? $w->groupWriter->hardBreakOpener($div, $w->groupFirst) : null;

        return $fact ?? ($div->field('groupLabel') === null && !self::softBreakBelow($div));
    }

    private static function softBreakBelow(Node $node): bool
    {
        foreach ($node->children() as $child) {
            if ($child->kind === NodeType::SoftBreak || self::softBreakBelow($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The list paths of the links whose caret case eight leaves bare (C2-W-125).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param array<int, list<string>> $paths
     *
     * @return array<string, true>
     */
    private function caseEightPaths(WriterState $w, array $paths): array
    {
        $links = [];
        foreach ($w->caseEightLinks as $link) {
            $text = $link->children()[0] ?? null;
            foreach ($text === null ? [] : $paths[spl_object_id($text)] ?? [] as $path) {
                if (str_ends_with($path, '/children/0')) {
                    $links[substr($path, 0, -strlen('/children/0'))] = true;
                }
            }
        }

        return $links;
    }

    /**
     * A list's text-node paths stay fixed while a probe changes only escape offsets.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Shared $shared
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return array<int, list<string>>
     */
    private static function textPaths(Shared $shared, array $nodes): array
    {
        $tokens = [];
        foreach ($nodes as $node) {
            $token = $shared->pathNodeTokens[$node] ?? null;
            if ($token === null) {
                $token = ++$shared->nextPathNodeToken;
                $shared->pathNodeTokens[$node] = $token;
            }
            $tokens[] = $token;
        }
        $key = implode(',', $tokens);
        $cached = $shared->pathMaps[$key] ?? null;
        if ($cached !== null) {
            return $cached['paths'];
        }
        $paths = [];
        foreach ($nodes as $at => $node) {
            self::collectPaths($node, self::LIST . '/' . $at, $paths);
        }
        $bytes = strlen($key) + count($tokens) * 16;
        foreach ($paths as $locations) {
            foreach ($locations as $path) {
                $bytes += strlen($path) + 64;
            }
        }
        if ($bytes <= self::PATH_MAP_BYTES) {
            $entries = count($shared->pathMaps);
            while (
                $entries > 0
                && ($entries >= 8 || $shared->pathMapBytes + $bytes > self::PATH_MAP_BYTES)
            ) {
                $oldest = array_key_first($shared->pathMaps);
                $shared->pathMapBytes -= $shared->pathMaps[$oldest]['bytes'];
                unset($shared->pathMaps[$oldest]);
                $entries--;
            }
            $shared->pathMaps[$key] = ['paths' => $paths, 'bytes' => $bytes];
            $shared->pathMapBytes += $bytes;
        }

        return $paths;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param string $path
     * @param array<int, list<string>> $paths
     */
    private static function collectPaths(Node $node, string $path, array &$paths): void
    {
        if ($node->kind === NodeType::Text) {
            $paths[spl_object_id($node)][] = $path;
        }
        foreach ($node->slotLists() as $name => $list) {
            foreach ($list as $at => $child) {
                // A single node field, as a caption, has no index in its path (`Node::mirror`).
                $single = $child->path !== '' && $child->path === "{$node->path}/{$name}";
                self::collectPaths($child, $single ? "{$path}/{$name}" : "{$path}/{$name}/{$at}", $paths);
            }
        }
    }
}
