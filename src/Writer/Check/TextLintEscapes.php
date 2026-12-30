<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Lint\Linter;
use MarkupCarve\Carve\Lint\RegexDialect;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\Text;
use MarkupCarve\Carve\Writer\WriteResult;

/**
 * C2-W-146. The lint ranges refer to the current spelling, including the blank line before a later group.
 *
 * @internal
 */
final class TextLintEscapes
{
    /**
     * A mark on a continuation line of a table: its cells are joined in the tree, so the pair shows only in the source.
     *
     * @var string
     */
    public const WRAPPED_PAIR = '%\n[ \t>]*\+[^\n]*[_~=*]%';

    /**
     * @var array<string, true>
     */
    private array $paragraphs = [];

    /**
     * @var array<string, true> A reference label may also determine a key, so its marks are not independent.
     */
    private array $references = [];

    public function reference(string $path): void
    {
        $this->references[$path] = true;
    }

    private function inReference(string $path): bool
    {
        while ($this->references !== [] && $path !== '/' && $path !== '.') {
            if (isset($this->references[$path])) {
                return true;
            }
            $path = dirname($path);
        }

        return false;
    }

    // A retry in request order can differ only after an expanded batch.
    public bool $batched = false;

    public ?LintTextRanges $direct = null;

    public function __construct(private readonly bool $alignTables = false)
    {
    }

    public function paragraph(string $path): void
    {
        $this->paragraphs[$path] = true;
    }

    /**
     * @var array<string, string> Direct inline link paths mapped to their paragraph.
     */
    private array $labels = [];

    public function independentLabel(string $path): void
    {
        $paragraph = dirname($path, 2);
        if (isset($this->paragraphs[$paragraph])) {
            $this->labels[$path] = $paragraph;
        }
    }

    private function paragraphOf(string $path): ?string
    {
        $owner = dirname($path, 2);

        return isset($this->paragraphs[$owner]) ? $owner : ($this->labels[$owner] ?? null);
    }

    /**
     * Necessary source marks only. The lint model decides the owner, masking and actual finding.
     */
    public function possible(string $source): bool
    {
        return $this->pairContext($source) || preg_match(
            '%</?[a-zA-Z][a-zA-Z0-9_:-]*+(?:/?>|[\s\x80-\xff])|[*/_~=]\{|~~~|:::[^ \t\n]|(?:(?:~~?|[_=])[a-zA-Z0-9\x80-\xff]++ ++){2}'
            . '|(?<!\])\{(?!(?:(?<=\A\{)|(?<=\n\n\{))#[a-zA-Z0-9._:-]++\}\n=++ )[.#_a-zA-Z]'
            . '|\*[a-zA-Z0-9_][^*\n\x60{<!\\\\\x25]*+(?:$|[^*])'
            . '|(?<![^\s(\[{\x80-\xff])(?<!\]\()/[a-zA-Z0-9_][^/\n\x60{<!\\\\\x25]*+(?:$|[^/])'
            . '|\|[^|\n]++$|\\\\\|$%m',
            $source,
        ) !== 0;
    }

    // The plain fallback escapes every punctuation character (C2-W-088).
    public bool $plain = false;

    /**
     * A shortcut may already have settled a different structural repair. Only accept changes to lint escapes, and to those
     * of the plain fallback where it ran.
     */
    public function sameSpelling(string $before, string $after): bool
    {
        // With C2-W-068 enabled the added backslash can widen a whole column.
        if ($this->alignTables) {
            $before = preg_replace('% ++(?=\\|)%', '', $before) ?? $before;
            $after = preg_replace('% ++(?=\\|)%', '', $after) ?? $after;
        }
        // Each pair spells one literal backslash. Only an odd final backslash can be a lint escape.
        $marks = '%\\\\\\\\(*SKIP)(*F)|\\\\(?=[' . ($this->plain ? '!-/:-@[-\x60{-~' : '*/_~={|<:^') . '])%';

        return preg_replace($marks, '', rtrim($before, "\n")) === preg_replace($marks, '', rtrim($after, "\n"));
    }

    /**
     * @var array<int, int> Original top-level index for each surviving block.
     */
    private array $original = [];

    /**
     * @param array<int, array{int, int, int, int, bool}> $groups
     */
    public function survivingBlocks(array $groups): void
    {
        foreach ($groups as [$first, $last]) {
            for ($block = $first; $block <= $last; $block++) {
                $this->original[] = $block;
            }
        }
    }

    /**
     * C2-X-023 replaces an unspellable extension with zero or more core blocks.
     * Each block keeps its fallback path, including any loss on the block itself.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, true> $unspellable
     *
     * @return list<string>
     */
    private function writtenPaths(AstNode $tree, array $unspellable): array
    {
        if (!$tree instanceof Document || $unspellable === []) {
            return [];
        }
        $paths = [];
        foreach ($this->original ?: array_keys($tree->children) as $owner) {
            $this->appendWrittenPaths($tree->children[$owner] ?? null, "/children/{$owner}", $unspellable, $paths);
        }

        return $paths;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\BlockContent|null $host
     * @param string $path
     * @param array<string, true> $unspellable
     * @param list<string> $paths
     */
    private function appendWrittenPaths(?BlockContent $host, string $path, array $unspellable, array &$paths): void
    {
        if (!$host instanceof BlockExtension || !isset($unspellable[$path])) {
            $paths[] = $path;

            return;
        }
        foreach ($host->fallback as $index => $block) {
            $this->appendWrittenPaths($block, "{$path}/fallback/{$index}", $unspellable, $paths);
        }
    }

    /**
     * A loss elsewhere in the retry must not undo the checked escape of an independent block. Accept
     * only backslash changes in corresponding block spans. The caller verifies the assembled document.
     */
    public function merge(WriteResult $written, Document $read, string $retry, Document $after, AstNode $tree): string
    {
        $source = $written->source;
        if (count($read->children) !== count($after->children)) {
            return $source;
        }
        // A definition that became a paragraph on readback has no author text at the new positions.
        $unspellable = [];
        foreach ($written->diagnostics as $diagnostic) {
            if ($diagnostic->knownCode() === DiagnosticCode::StructureUnspellable && $diagnostic->path !== null) {
                $unspellable[$diagnostic->path] = true;
            }
        }
        $owners = $this->writtenPaths($tree, $unspellable);
        $keys = new LostKeys($tree, $written->diagnostics);
        $out = '';
        $at = 0;
        foreach ($read->children as $index => $block) {
            $path = $owners[$index] ?? '/children/' . ($this->original[$index] ?? $index);
            if (isset($unspellable[$path])) {
                continue;
            }
            $before = $block->pos ?? null;
            $next = $after->children[$index]->pos ?? null;
            if (!$before instanceof Position || !$next instanceof Position || $before->startOffset < $at) {
                continue;
            }
            $original = substr($source, $before->startOffset, $before->endOffset - $before->startOffset);
            $proposed = substr($retry, $next->startOffset, $next->endOffset - $next->startOffset);
            if ($original === $proposed || !$this->sameSpelling($original, $proposed)) {
                continue;
            }
            $proposed = $keys->bare($path, $original, $proposed);
            $out .= substr($source, $at, $before->startOffset - $at) . $proposed;
            $at = $before->endOffset;
        }

        return $out . substr($source, $at);
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node\Document $read The read-back of the source.
     * @param array<int, true>|null $blocks The blocks that may hold a finding, null for all.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function findings(string $source, Document $read, ?array $blocks): array
    {
        return $blocks === [] ? [] : (new Linter())->writerFindings($source, $read, blocks: $blocks);
    }

    /**
     * A shortcut can hide a simultaneous request by escaping the underscore after an opener.
     * A quoted fence title with a bare mark can also need a pair escape even if no text warning remains.
     */
    public function pairContext(string $source): bool
    {
        // A settled joined value can hide a pair that appears only on a continuation line.
        if (str_contains($source, '|') && str_contains($source, '+') && preg_match(self::WRAPPED_PAIR, $source)) {
            return true;
        }
        // A non-plain tail can defer a chain of pair requests even without a text finding.
        if (str_contains($source, '\\') && preg_match('%(?:(?:\\\\?~\\\\?~|\\\\?[_=~])[a-zA-Z0-9\x80-\xff]++ ++){2}%', $source)) {
            return true;
        }

        return str_contains($source, '```') && preg_match('%```[^"\n]*+"(?:[^"\\\\\n_~=*]++|\\\\[^"\n])*+[_~=*][^"\n]*+"%', $source) !== 0
            || str_contains($source, '\\_') && preg_match('%[*/]\\\\_%', $source) === 1;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param bool $first
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $asked
     * @param bool $batch
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function together(WriterState $w, bool $first, array $group, array $asked, bool $batch): array
    {
        $this->direct = null;
        $tree = $w->parsed?->readonly();
        $writer = $w->groupWriter;
        if (!$tree instanceof Document || !$writer instanceof TreeGroupWriter) {
            return $asked;
        }
        $source = implode("\n", $w->lines) . "\n";
        $prefix = $first ? '' : "\n";
        $places = [];
        // Pair and caret escapes can change the next set of text findings, or make its readback fail. A run of
        // simple tags does not depend on them, so it is still batched next to pair requests (carve-php#7563).
        $ordered = $this->shieldsSyntax($source);
        $tagRuns = $asked !== [];
        $batchText = $batch && !$ordered && (!$tagRuns || (str_contains($source, '<') && !$this->competingMarks($source)));
        $masked = $batchText && str_contains($source, '<') ? '' : null;
        $asking = (new TextRequests(new NodeRead()))->blocks($tree, $prefix . $source);
        foreach ($asking === [] ? [] : (new Linter())->writerFindings($prefix . $source, $tree, $masked) as $entry) {
            if ($entry->range !== null) {
                $places[$entry->range->startOffset - strlen($prefix)] = true;
            }
        }
        // An attribute warning can remove the pair's closer in this very round.
        // Without another text finding, chains of word openers cannot hide a simultaneous tag escape.
        if ($batch && (!$ordered || $places === []) && $asked !== [] && !$this->removesCloser($source, $places)) {
            $count = count($asked);
            $asked = $this->sharedClosers($w, $asked);
            $this->batched = $this->batched || count($asked) !== $count;
        }
        if ($places === []) {
            return $asked;
        }
        if (!$ordered) {
            $places = $this->independentPrefix($source, $places, $asked === []);
        }
        $visible = $masked === null ? $source : substr($masked, strlen($prefix));

        return $this->addRequests($writer, $w, $group, $asked, $source, $places, $batchText ? $visible : null, $tagRuns);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\TreeGroupWriter $writer
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $asked
     * @param string $source
     * @param array<int, true> $places
     * @param string|null $visible
     * @param bool $tagRuns
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function addRequests(
        TreeGroupWriter $writer,
        WriterState $w,
        array $group,
        array $asked,
        string $source,
        array $places,
        ?string $visible,
        bool $tagRuns,
    ): array {
        $seen = [];
        foreach ($asked as $escape) {
            $seen[spl_object_id($escape->node)][$escape->at] = true;
        }
        // Next to pair requests a round only counts as batched once its tag run grew.
        $this->batched = $this->batched || ($visible !== null && !$tagRuns);
        $direct = new LintTextRanges();
        $found = $visible !== null ? null : $direct->locate($w, $group, $source, $places);
        if ($found !== null) {
            $this->direct = $direct;
        }
        $expanded = false;
        $found ??= $writer->textEscapes($w, $group, $source, $places, $visible, $tagRuns, $expanded);
        $this->batched = $this->batched || $expanded;
        foreach ($found as $escape) {
            if (!isset($seen[spl_object_id($escape->node)][$escape->at])) {
                $asked[] = $escape;
            }
        }

        return $asked;
    }

    /**
     * A standalone sequence of simple tags at the start of plain prose has no competing delimited text.
     * Each escape exposes the next tag without changing a pair or the syntax of the suffix. Keep this
     * independent prefix together even when a rejected suffix requires replaying the other requests.
     *
     * @param string $source
     * @param array<int, true> $places
     * @param bool $onlyText
     *
     * @return array<int, true>
     */
    private function independentPrefix(string $source, array $places, bool $onlyText): array
    {
        if (!$onlyText || count($places) !== 1 || substr_count($source, "\n") !== 1) {
            return $places;
        }
        $at = array_key_first($places);
        if ($source[$at] !== '<' || !preg_match('%\A[\p{L}\p{N} \t]*+\z%u', substr($source, 0, $at))) {
            return $places;
        }
        if (preg_match('%\G(?:</?[a-zA-Z][a-zA-Z0-9:-]*+/?>)++(?=[ \t\n])%', $source, $run, 0, $at)) {
            $end = $at + strlen($run[0]);
            for ($i = $at + 1; $i < $end; $i++) {
                if ($source[$i] === '<') {
                    $places[$i] = true;
                }
            }
        }

        return $places;
    }

    /**
     * @param string $source
     * @param array<int, true> $places
     */
    private function removesCloser(string $source, array $places): bool
    {
        foreach ($places as $at => $found) {
            if (str_contains('_~=*', $source[$at]) && ($source[$at + 1] ?? '') === '{') {
                return true;
            }
        }

        return false;
    }

    /**
     * A sequence of word openers separated by spaces shares the reported pair's closer. No intervening
     * mark can close the pair, so removing each opener would expose the next one in the same text run.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $asked
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function sharedClosers(WriterState $w, array $asked): array
    {
        // A double tilde opener can also be the closer of a single tilde pair in this round.
        $double = [];
        foreach ($asked as $escape) {
            if (substr($escape->node->value ?? '', $escape->at, 2) === '~~') {
                $id = spl_object_id($escape->node);
                $double[$id] = ($double[$id] ?? 0) + 1;
            }
        }
        foreach ($asked as $escape) {
            $value = $escape->node->value ?? '';
            $at = $escape->at;
            if ($at > 0 && $value[$at - 1] !== ' ') {
                continue;
            }
            // A tag name may contain an underscore that closes a pair. Only highlights can consume the tag.
            $word = '[\p{L}\p{N}][\p{L}\p{M}\p{N}]*+';
            if ($value[$at] === '=') {
                $word = '(?:' . $word . '|</?[a-zA-Z][a-zA-Z0-9_:-]*+/?>)';
            }
            if (!preg_match('%\G(~~|~|_|=)' . $word . ' ++%u', $value, $match, 0, $at)) {
                continue;
            }
            $mark = $match[1];
            // Only a lone double-tilde request can safely advance its entire run in one step.
            if ($mark[0] === '~' && ($double[spl_object_id($escape->node)] ?? 0) >= strlen($mark)) {
                continue;
            }
            $size = strlen($mark);
            $next = $at + strlen($match[0]);
            $pattern = '%\G' . $mark . $word . ' ++%u';
            while (preg_match($pattern, $value, $nextWord, 0, $next)) {
                // C2-W-146 tests the spelling, so an equals before a tag opens only once the tag is escaped.
                if ($mark === '=' && $value[$next + 1] === '<' && !$w->hasEscape($escape->node, $next + 1)) {
                    break;
                }
                for ($i = 0; $i < $size; $i++) {
                    $asked[] = new Escape($escape->node, $next + $i);
                }
                $next += strlen($nextWord[0]);
            }
        }

        return $asked;
    }

    /**
     * A line reports its first tag. In a continuous run of plain text each simple tag exposes the next one.
     * Stop at a change of syntax or owner. Other simultaneous findings still need their own readback round.
     *
     * @param string $source
     * @param array<int, int> $text Packed text offsets from the marked write.
     * @param array<int, true> $places
     * @param array<int, string> $paths
     * @param string $spelling The actual delimiters include already escaped markers in the same text run.
     * @param bool $tagRuns Batch only runs of tags, as other findings depend on the pair requests of the round.
     *
     * @return array<int, true>
     */
    public function consecutive(string $source, array $text, array $places, array $paths, string $spelling, bool $tagRuns = false): array
    {
        if (!$tagRuns && count($places) <= 2) {
            $openers = [];
            foreach ($places as $at => $found) {
                if (!isset($text[$at]) || !str_contains('*/', $source[$at])) {
                    $openers = [];

                    break;
                }
                $openers += $this->precedingOpeners($spelling, $text, $at, $paths);
            }
            if ($openers !== []) {
                return $places + $openers;
            }
        }
        $end = -1;
        ksort($places);
        foreach (array_keys($places) as $at) {
            if (!isset($text[$at]) || $source[$at] !== '<' || $at <= $end) {
                continue;
            }
            $line = $at;
            while ($line > 0 && $source[$line - 1] !== "\n") {
                $line--;
            }
            $end = strpos($source, "\n", $at) ?: strlen($source);
            $row = substr($source, $line, $end - $line);
            if ($this->independentTags($row, $at - $line)) {
                $places += $this->tags($source, $text, $line, $at, $paths);
            } elseif ($tagRuns) {
                $places += $this->tagsBeforeBrace($source, $text, $line, $at, $row, $paths);
            }
        }

        return $places;
    }

    /**
     * @param string $source
     * @param array<int, int> $text
     * @param int $line
     * @param int $at
     * @param array<int, string> $paths
     *
     * @return array<int, true>
     */
    private function tags(string $source, array $text, int $line, int $at, array $paths): array
    {
        $owner = $text[$at] >> 32;
        $places = $this->tagsFrom($source, $text, $at, $paths);

        // Masking a tag can also complete an earlier tag whose attribute list it interrupted. An angle right after
        // `<!` belongs to that bang and is no finding of its own.
        $before = substr($source, $line, $at - $line);
        $chain = RegexDialect::pattern('(?<!<!)(?<!<!-)(?<!<!--)(?:</?[a-zA-Z][a-zA-Z0-9_:-]*+[ \t\n]++)++\z', 'u');
        if (preg_match($chain, $before, $prefix, PREG_OFFSET_CAPTURE)) {
            for ($i = $line + $prefix[0][1]; $i < $at; $i++) {
                if ($source[$i] !== '<') {
                    continue;
                }
                if (!isset($text[$i]) || ($text[$i] >> 32) !== $owner) {
                    return [];
                }
                $places[$i] = true;
            }
        }

        return $places;
    }

    /**
     * The tags from `$at` on. A tag whose attributes run up to the next tag is complete once that tag is masked, so it
     * joins the batch with it. It stays text where no complete tag follows.
     *
     * @param string $source
     * @param array<int, int> $text
     * @param int $at
     * @param array<int, string> $paths
     *
     * @return array<int, true>
     */
    private function tagsFrom(string $source, array $text, int $at, array $paths): array
    {
        $name = '/?[a-zA-Z][a-zA-Z0-9_:-]*+';
        // A comparison cannot start a tag. Stop at a possible name or comment, even if it is incomplete.
        // With doubled angle brackets the lint rule can consume both before it encounters a comment.
        $comparison = '<(?!' . $name . '(?:/?>|[ \t\n])|<?!)';
        $comment = '<!--(?:(?!-->)[^\n\r\x{2028}\x{2029}])*+-->';
        $plain = '[^<{\n]++|\{(?![.#_a-zA-Z])|\{[^<>{}\n]*+\}';
        $rest = '(?:' . $plain . '|' . $comparison . '|' . $comment . ')*+';
        $next = RegexDialect::pattern(
            '\G<' . $name . '(?:(?:[ \t][^<>\n]*+)?(?<whole>/?>)' . $rest
            . '|[ \t](?:' . $plain . ')*+(?=<)(?:(?<never>' . $comparison . '|' . $comment . ')' . $rest . ')?)',
            'u',
        );
        $places = [];
        $open = [];
        for (; preg_match($next, $source, $match, 0, $at) === 1; $at += strlen($match[0])) {
            if (!isset($text[$at]) || $this->inReference($paths[$text[$at] >> 32])) {
                break;
            }
            $open[$at] = true;
            if (($match['whole'] ?? '') !== '') {
                $places += $open;
                $open = [];
            } elseif (isset($match['never'])) {
                $open = [];
            }
        }

        return $places;
    }

    /**
     * The first escape in a literal attribute can expose a link or either end of a span.
     * Check that round before another escape can hide the new construct (C2-W-146).
     */
    private function shieldsSyntax(string $source): bool
    {
        $at = strpos($source, '{');
        if ($at === false) {
            return false;
        }
        $memo = new AttributeMemo();
        $limit = strlen($source);
        while ($at !== false) {
            $end = AttributeParser::read($source, $at, $limit, new Attrs(), memo: $memo);
            if ($end > $at && $this->hiddenConstruct(substr($source, $at, $end - $at))) {
                return true;
            }
            $at = strpos($source, '{', max($end, $at + 1));
        }

        return false;
    }

    private function hiddenConstruct(string $block): bool
    {
        // A word-internal mark or a plain tag alone cannot become a span or an autolink.
        // Consume complete quoted values, including their escaped punctuation, as opaque text.
        $at = 0;
        $end = strlen($block);
        while ($at < $end) {
            $length = strcspn($block, "'\"", $at);
            $bare = substr($block, $at, $length);
            if (preg_match('%\{[*/_~=+\-]|[*/_~=+\-]\}|<[^<>\s]*[:@]|[*/]%', $bare)) {
                return true;
            }
            $at += $length;
            if ($at === $end) {
                break;
            }
            $value = '';
            $at = AttributeParser::quoted($block, $at, $end, $value);
        }

        return false;
    }

    /**
     * A pair mark after punctuation, a symbol, another mark, a literal backslash or a non-ASCII space can both open and
     * close. Which partner it takes depends on the order of the tag escapes across the whole text run, so those rounds stay ordered.
     */
    private function competingMarks(string $source): bool
    {
        return preg_match('%(?<!\\\\)(?:\\\\\\\\)++[=_~*]|([^ \\t\\n\\p{L}\\p{N}\\\\])(?!\\1)[=_~*]%u', $source) === 1;
    }

    /**
     * Next to pair requests, a later attribute block only decides the tags behind it. The run before it stays batched.
     *
     * @param string $source
     * @param array<int, int> $text
     * @param int $line
     * @param int $at
     * @param string $row The line of `$at`.
     * @param array<int, string> $paths
     *
     * @return array<int, true>
     */
    private function tagsBeforeBrace(string $source, array $text, int $line, int $at, string $row, array $paths): array
    {
        $brace = strpos($row, '{', $at - $line);
        if ($brace === false || !$this->independentTags(substr($row, 0, $brace), $at - $line)) {
            return [];
        }
        $places = [];
        foreach ($this->tags($source, $text, $line, $at, $paths) as $place => $found) {
            if ($place < $line + $brace) {
                $places[$place] = $found;
            }
        }

        return $places;
    }

    /**
     * An earlier incomplete tag, a pending attribute or competing highlight partners can change the next round.
     */
    private function independentTags(string $source, int $at): bool
    {
        $prefix = substr($source, 0, $at);
        if (strpos($source, '}', $at) !== false && preg_match('%\{[.#_a-zA-Z][^{}]*+$%D', $prefix)) {
            return false;
        }
        // A chain of simple openers can also hide a tag that starts in a protected value.
        $start = '</?[a-zA-Z][a-zA-Z0-9_:-]*+[ \t\n]++';
        $interrupted = RegexDialect::pattern($start . '[^<> \t\n][^<>\n]*+(?:' . $start . ')*+\z', 'u');
        if (preg_match($interrupted, $prefix)) {
            return false;
        }
        // A newly exposed highlight must settle before a later tag that can turn an operator into a symbol.
        if (str_contains($source, '=<') && preg_match('%[<>!]=<|\{%', $source)) {
            return false;
        }
        if (str_contains($source, '=') && preg_match('%[^\s=]=</?[a-zA-Z][^>]*>[^\s]*=%', $source)) {
            return false;
        }

        return true;
    }

    /**
     * Only the last delimiter of a run can be unclosed. A backslash masks it for an earlier run,
     * but it still counts as a later delimiter for its own run. Stop at an intervening non-opener.
     *
     * @param string $source
     * @param array<int, int> $text
     * @param int $at
     * @param array<int, string> $paths
     *
     * @return array<int, true>
     */
    private function precedingOpeners(string $source, array $text, int $at, array $paths): array
    {
        $places = [];
        $owner = $text[$at] >> 32;
        if (preg_match('%(?<!\\\\)(?:\\\\\\\\)*+\\' . $source[$at] . '%', $source, offset: $at + 1) === 1) {
            return [];
        }
        $paragraph = $this->paragraphOf($paths[$owner]);
        if ($paragraph === null) {
            return [];
        }
        $boundary = false;
        for ($i = $at - 1; $i > 0; $i--) {
            // A soft break splits the writer's text nodes but belongs to the same lint run.
            // Punctuation of no text belongs to another node. A quote prefix, a row joint and an escape do not end the run.
            if (!isset($text[$i]) && Text::isPunct($source[$i]) && !str_contains('\\>+', $source[$i])) {
                $boundary = true;
            }
            if ($source[$i] !== $source[$at]) {
                continue;
            }
            if (!$boundary || !isset($text[$i]) || ($text[$i] >> 32) === $owner || ($text[$i] & 0xFFFFFFFF) === 0) {
                break;
            }
            if ($this->paragraphOf($paths[$text[$i] >> 32]) !== $paragraph) {
                break;
            }
            if (preg_match('%\G[ \t][*/][a-zA-Z0-9_]%', $source, $match, 0, $i - 1) !== 1) {
                break;
            }
            $places[$i] = true;
            $owner = $text[$i] >> 32;
            $boundary = false;
        }

        return $places;
    }
}
