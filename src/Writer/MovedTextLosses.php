<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-117, C2-W-124: the text and comment fields of a block with a loss, each reported at its own path. Adjacent text
 * reads back as one node (C2-A-040), and a line comment takes what follows it on its line (C2-I-024), so a comparison
 * node by node finds only the first field that changed. Both trees are aligned as one run of characters instead.
 *
 * @internal
 */
final class MovedTextLosses
{
    /**
     * What the start or end of a line, or the marks of a comment, take from a text: blanks, line feeds and `%`.
     * `JoinedTextLosses` finds the text that a carriage return at a line end belongs to.
     *
     * @var array<int, true>
     */
    private const LINE_CODES = [9 => true, 10 => true, 32 => true, 37 => true];

    /**
     * @var array<string, true>
     */
    private array $structural = [];

    /**
     * @var array<string, true>
     */
    private array $fields = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * The losses of `$written` with those of every text and comment that `$readback` holds changed beside them.
     */
    public function with(Node $tree, WriteResult $written, Node $readback): WriteResult
    {
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            $code = $entry->code->value;
            // The loss of the document stands for all of it.
            if ($code === 'writer-refused' || ($code === 'structure-unspellable' && $path === '')) {
                return $written;
            }
            if ($code === 'structure-unspellable') {
                $this->structural[$path] = true;
            } elseif ($code === 'field-unspellable') {
                $this->fields[$path] = true;
            }
        }
        $children = $this->read->childList($tree);
        $read = $this->read->childList($readback);
        $found = [];
        if (count($children) !== count($read)) {
            $found = $this->moved($children, $read);
        } else {
            foreach ($children as $at => $child) {
                $found += $this->moved([$at => $child], [$read[$at]]);
            }
        }

        return $found === [] ? $written : new WriteResult($written->source, $this->merged($written->diagnostics, $found));
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $read
     *
     * @return array<string, array{\MarkupCarve\Carve\Ast\Node, bool}> By path, true for a comment that is none any more.
     */
    private function moved(array $nodes, array $read): array
    {
        $other = (new CharacterRun($this->read))->add($read, '/children');
        $supplied = (new CharacterRun($this->read, $this->structural, $this->fields, $other->snippets))->add($nodes, '/children');
        if ($supplied->fields === [] || $supplied->full || $other->full) {
            return [];
        }
        $targets = (new AlignedRuns())->targets($supplied->codes, $other->codes);
        if ($targets === null) {
            return [];
        }
        $moved = [];
        $broken = [];
        foreach ($targets as $at => $target) {
            $owner = $supplied->owners[$at];
            $kind = $other->kinds[$target] ?? null;
            if ($owner < 0 || $kind === $supplied->kinds[$at] || isset($supplied->ends[$at])) {
                continue;
            }
            $code = $supplied->codes[$at];
            if ($kind === null && isset($supplied->covered[$owner])) {
                continue;
            }
            if (
                $supplied->fields[$owner][1] instanceof Comment || $kind === CharacterRun::COMMENT
                || ($kind === null && (isset(self::LINE_CODES[$code]) || $this->isInLineEnd($supplied, $at)))
            ) {
                $moved[$owner] = ($moved[$owner] ?? false) || $code === CharacterRun::COMMENT_START;
            } elseif ($code === 10) {
                $broken[$owner] = false;
            }
        }
        $moved += $this->joinedComments($supplied, $other, $targets);
        $found = [];
        foreach ($moved === [] ? [] : $moved + $broken as $owner => $missing) {
            [$path, $node] = $supplied->fields[$owner];
            $found[$path] = [$node, $missing];
        }

        return $found;
    }

    /**
     * Whether the code is a CR in front of a line feed of the same field, which reads as a part of that line end (C2-B-010).
     */
    private function isInLineEnd(CharacterRun $run, int $at): bool
    {
        return $run->codes[$at] === 13 && ($run->codes[$at + 1] ?? null) === 10 && $run->owners[$at + 1] === $run->owners[$at];
    }

    /**
     * The comments that also hold characters of another field.
     *
     * @param \MarkupCarve\Carve\Writer\CharacterRun $supplied
     * @param \MarkupCarve\Carve\Writer\CharacterRun $read
     * @param array<int, int> $targets
     *
     * @return array<int, false>
     */
    private function joinedComments(CharacterRun $supplied, CharacterRun $read, array $targets): array
    {
        $sources = array_flip(array_filter($targets, static fn (int $target): bool => $target >= 0));
        $joined = [];
        $start = -1;
        foreach ($read->kinds as $at => $kind) {
            if ($kind !== CharacterRun::COMMENT) {
                continue;
            }
            $source = isset($sources[$at]) ? $supplied->owners[$sources[$at]] : -1;
            if ($read->codes[$at] === CharacterRun::COMMENT_START) {
                $start = $source;
            } elseif ($start >= 0 && $source !== $start) {
                $joined[$start] = false;
            }
        }

        return $joined;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param array<string, array{\MarkupCarve\Carve\Ast\Node, bool}> $found
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function merged(array $diagnostics, array $found): array
    {
        foreach ($found as $path => [$node, $missing]) {
            if (isset($this->structural[$path]) || isset($this->fields[$path . '/value'])) {
                continue;
            }
            $kind = $node->type()->value;
            $diagnostics[] = new Diagnostic(
                new RecordCode($missing ? 'structure-unspellable' : 'field-unspellable'),
                Severity::Warning,
                Channel::RenderLoss,
                $missing ? "Carve source cannot spell a $kind node here" : "Carve source cannot spell the value field of a $kind node here",
                $missing ? $path : $path . '/value',
            );
        }

        return $diagnostics;
    }
}
