<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;

/**
 * Classify text attribute suffixes absorbed into values and empty text that leaves its slot.
 *
 * @internal
 */
trait WriteTextFieldShape
{
    private function withEmptyCodeLosses(WriteResult $written, Node $tree): WriteResult
    {
        if ($written->diagnostics === [] || !str_contains($written->source, '``')) {
            return $written;
        }
        $read = null;
        $diagnostics = $written->diagnostics;
        $paths = [];
        foreach ($diagnostics as $entry) {
            if ($entry->path !== null) {
                $paths[$entry->path] = true;
            }
        }
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value !== 'structure-unspellable' || $entry->path === null) {
                continue;
            }
            $node = $this->nodeAt($tree, $entry->path);
            if (!$node instanceof Code || $node->value !== '') {
                continue;
            }
            $read ??= $this->compare->unpositioned($written->source);
            $other = $this->nodeAt($read, $entry->path);
            if (
                $node->attrs !== null && $node->lang === null && $node->dir === null
                && $node->data === null && $node->metadata === null && $other instanceof Code
                && !$this->readbackCodeShifted($tree, $read, $entry->path, $other)
            ) {
                $diagnostics = array_values(array_filter(
                    $diagnostics,
                    static fn (Diagnostic $item): bool => $item !== $entry,
                ));
                if ($node->attrs != $other->attrs || $this->laterCodeHasAttrs($tree, $entry->path)) {
                    $diagnostics[] = $this->emptyCodeFieldLoss($entry, 'attrs');
                }
                if ($node->value !== $other->value) {
                    $diagnostics[] = $this->emptyCodeFieldLoss($entry, 'value');
                }
            }
            $this->lostEmptyCodeBefore($tree, $read, $entry, $paths, $diagnostics);
        }

        $result = new WriteResult($written->source, EntryOrder::sort($tree, $diagnostics));
        if ($read === null && !$this->hasEmptyCodeRun($tree)) {
            return $result;
        }

        return $this->reconcileCodeRunLosses($result, $tree, $read ?? $this->compare->unpositioned($written->source));
    }

    private function hasEmptyCodeRun(Node $tree): bool
    {
        $pending = [$tree];
        while ($pending !== []) {
            $node = array_pop($pending);
            $children = $this->nodeRead->childList($node);
            $codes = array_filter($children, static fn (Node $child): bool => $child instanceof Code);
            if (count($codes) >= 2 && $this->hasEmptyCode($codes)) {
                return true;
            }
            array_push($pending, ...$children);
        }

        return false;
    }

    private function reconcileCodeRunLosses(WriteResult $written, Node $tree, Node $read): WriteResult
    {
        $pending = [[$tree, '']];
        $replaced = [];
        $added = [];
        $template = $written->diagnostics[0];
        while ($pending !== []) {
            [$parent, $path] = array_pop($pending);
            $children = $this->nodeRead->childList($parent);
            foreach ($children as $at => $child) {
                $pending[] = [$child, $path . '/children/' . $at];
            }
            $codes = array_filter($children, static fn (Node $child): bool => $child instanceof Code);
            if (count($codes) >= 2 && $this->hasEmptyCode($codes)) {
                $readParent = $this->alignedCodeParent($tree, $read, $path);
                if ($readParent !== null) {
                    $readChildren = $this->nodeRead->childList($readParent);
                    if ($this->absorbedCodeText($children, $readChildren, $path, $template, $replaced, $added)) {
                        continue;
                    }
                    if (!$this->simpleCodeRun($children)) {
                        continue;
                    }
                    $breaks = count(array_filter($children, static fn (Node $node): bool => $node instanceof HardBreak));
                    $readBreaks = count(array_filter($readChildren, static fn (Node $node): bool => $node instanceof HardBreak));
                    $splitBreaks = $breaks > 0 && $breaks === $readBreaks;
                    $readSegments = $this->codeSegments($readChildren, $splitBreaks, false);
                    foreach ($this->codeSegments($children, $splitBreaks, true) as $at => $segment) {
                        $this->reconcileCodeParent(
                            $segment,
                            array_values($readSegments[$at] ?? []),
                            $path,
                            $template,
                            $replaced,
                            $added,
                            $splitBreaks,
                        );
                    }
                    foreach ($children as $at => $child) {
                        if ($child instanceof Text && $child->value === '') {
                            $replaced[$path . '/children/' . $at] = true;
                            $added[] = $this->lostTextNode($template, $path . '/children/' . $at);
                        }
                    }
                }
            }
        }
        if ($replaced === []) {
            return $written;
        }
        $kept = array_values(array_filter($written->diagnostics, static function (Diagnostic $entry) use ($replaced): bool {
            if ($entry->path === null || !in_array($entry->code->value, ['structure-unspellable', 'field-unspellable'], true)) {
                return true;
            }
            $path = preg_replace('~/(attrs|value)$~', '', $entry->path);

            return !isset($replaced[$path]);
        }));

        return new WriteResult($written->source, EntryOrder::sort($tree, [...$kept, ...$added]));
    }

    private function alignedCodeParent(Node $tree, Node $read, string $path): ?Node
    {
        if ($this->stableCodeParent($tree, $read, $path)) {
            return $this->nodeAt($read, $path);
        }
        $pending = [$read];
        $found = null;
        while ($pending !== []) {
            $node = array_pop($pending);
            $children = $this->nodeRead->childList($node);
            if (array_filter($children, static fn (Node $child): bool => $child instanceof Code) !== []) {
                if ($found !== null) {
                    return null;
                }
                $found = $node;
            }
            array_push($pending, ...$children);
        }

        $original = $this->nodeAt($tree, $path);

        return $found !== null && $original !== null && $this->relatedCodeParent($original, $found) ? $found : null;
    }

    private function relatedCodeParent(Node $original, Node $actual): bool
    {
        foreach ($this->nodeRead->childList($actual) as $read) {
            if (!$read instanceof Code) {
                continue;
            }
            foreach ($this->nodeRead->childList($original) as $supplied) {
                if (!$supplied instanceof Code) {
                    continue;
                }
                if (
                    ($supplied->value !== '' && $supplied->value === $read->value)
                    || ($supplied->attrs !== null && str_contains($read->value, Marks::LBRACE))
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function stableCodeParent(Node $tree, Node $read, string $path): bool
    {
        $original = $tree;
        $actual = $read;
        foreach (explode('/', trim($path, '/')) as $step) {
            if ($step === 'children') {
                continue;
            }
            if (!ctype_digit($step)) {
                return false;
            }
            $before = $this->nodeRead->childList($original);
            $after = $this->nodeRead->childList($actual);
            $at = (int)$step;
            if (count($before) !== count($after) || !isset($before[$at], $after[$at])) {
                return false;
            }
            if ($before[$at]::class !== $after[$at]::class) {
                return false;
            }
            $original = $before[$at];
            $actual = $after[$at];
        }

        return $original::class === $actual::class;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Code> $codes
     */
    private function hasEmptyCode(array $codes): bool
    {
        foreach ($codes as $code) {
            if ($code->value === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    private function simpleCodeRun(array $children): bool
    {
        foreach ($children as $child) {
            if ($child instanceof Text && $child->value !== '') {
                return false;
            }
            if (
                $child instanceof Code && ($child->lang !== null || $child->dir !== null
                || $child->data !== null || $child->metadata !== null)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param bool $textAnchors
     * @param bool $hardBreaks
     *
     * @return list<array<int, \MarkupCarve\Carve\Ast\Node\Code>>
     */
    private function codeSegments(array $children, bool $hardBreaks, bool $textAnchors): array
    {
        $segments = [[]];
        foreach ($children as $at => $child) {
            if ($hardBreaks && $child instanceof HardBreak || $textAnchors && $child instanceof Text && $child->value !== '') {
                $segments[] = [];
            } elseif ($child instanceof Code) {
                $segments[array_key_last($segments)][$at] = $child;
            }
        }

        return $segments;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $read
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $template
     * @param string $path
     * @param array<string, bool> $replaced
     * @param list<\MarkupCarve\Carve\Diagnostics\Diagnostic> $added
     */
    private function absorbedCodeText(
        array $children,
        array $read,
        string $path,
        Diagnostic $template,
        array &$replaced,
        array &$added,
    ): bool {
        $codes = array_filter($children, static fn (Node $node): bool => $node instanceof Code);
        $texts = array_filter($children, static fn (Node $node): bool => $node instanceof Text && $node->value !== '');
        $readCodes = array_values(array_filter($read, static fn (Node $node): bool => $node instanceof Code));
        if (
            count($codes) < 2 || $texts === [] || count($readCodes) !== 1
            || count($codes) + count(array_filter($children, static fn (Node $node): bool => $node instanceof Text)) !== count($children)
            || count($read) !== 1 || $readCodes[0]->attrs !== null
            || array_filter($codes, static fn (Code $node): bool => $node->value !== '') !== []
            || $readCodes[0]->value !== implode('', array_map(static fn (Text $node): string => $node->value, $texts))
        ) {
            return false;
        }
        $first = true;
        foreach ($codes as $at => $code) {
            $replaced[$path . '/children/' . $at] = true;
            $added[] = $this->codeLoss($template, $path, $at, $first ? 'value' : null);
            if ($first && $code->attrs !== null) {
                $added[] = $this->codeLoss($template, $path, $at, 'attrs');
            }
            $first = false;
        }
        foreach ($children as $at => $node) {
            if (!$node instanceof Text) {
                continue;
            }
            $replaced[$path . '/children/' . $at] = true;
            $added[] = $this->lostTextNode($template, $path . '/children/' . $at);
        }

        return true;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Code> $codes
     * @param list<\MarkupCarve\Carve\Ast\Node\Code> $readCodes
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $template
     * @param string $parent
     * @param array<string, bool> $replaced
     * @param list<\MarkupCarve\Carve\Diagnostics\Diagnostic> $added
     * @param bool $reportGainedAttrs
     */
    private function reconcileCodeParent(
        array $codes,
        array $readCodes,
        string $parent,
        Diagnostic $template,
        array &$replaced,
        array &$added,
        bool $reportGainedAttrs,
    ): void {
        $codes = array_map(static fn (int $at, Code $node) => [$at, $node], array_keys($codes), array_values($codes));
        $count = count($codes);
        $cursor = 0;
        foreach ($readCodes as $actual) {
            if ($cursor >= $count) {
                break;
            }
            $target = $this->exactCodeAfter($codes, $actual, $cursor) ?? $cursor;
            for (; $cursor < $target; $cursor++) {
                $added[] = $this->codeLoss($template, $parent, $codes[$cursor][0], null);
            }
            [$at, $original] = $codes[$target];
            if ($reportGainedAttrs && $original->attrs === null && $actual->attrs !== null) {
                $added[] = $this->codeLoss($template, $parent, $at, null);
            }
            if (
                $original->attrs !== null && ($original->attrs != $actual->attrs
                || ($original->value === '' && $original->value !== $actual->value && $this->laterCodeHasAttrsIn($codes, $target)))
            ) {
                $added[] = $this->codeLoss($template, $parent, $at, 'attrs');
            }
            if ($original->value !== $actual->value) {
                $added[] = $this->codeLoss($template, $parent, $at, 'value');
            }
            $cursor = $target + 1;
        }
        for (; $cursor < $count; $cursor++) {
            $added[] = $this->codeLoss($template, $parent, $codes[$cursor][0], null);
        }
        foreach ($codes as [$at]) {
            $replaced[$parent . '/children/' . $at] = true;
        }
    }

    /**
     * @param list<array{int, \MarkupCarve\Carve\Ast\Node\Code}> $codes
     * @param int $cursor
     * @param \MarkupCarve\Carve\Ast\Node\Code $actual
     */
    private function exactCodeAfter(array $codes, Code $actual, int $cursor): ?int
    {
        for ($at = $cursor, $count = count($codes); $at < $count; $at++) {
            $node = $codes[$at][1];
            if ($node->value === $actual->value && $node->attrs == $actual->attrs) {
                return $at;
            }
        }

        return null;
    }

    /**
     * @param list<array{int, \MarkupCarve\Carve\Ast\Node\Code}> $codes
     * @param int $at
     */
    private function laterCodeHasAttrsIn(array $codes, int $at): bool
    {
        for ($next = $at + 1, $count = count($codes); $next < $count; $next++) {
            if ($codes[$next][1]->attrs !== null) {
                return true;
            }
        }

        return false;
    }

    private function codeLoss(Diagnostic $template, string $parent, int $at, ?string $field): Diagnostic
    {
        $path = $parent . '/children/' . $at;

        return new Diagnostic(
            new RecordCode($field === null ? 'structure-unspellable' : 'field-unspellable'),
            $template->severity,
            $template->channel,
            $field === null ? 'Carve source cannot spell a code node here' : "Carve source cannot spell field $field of a code node here",
            $field === null ? $path : $path . '/' . $field,
            $template->range,
            $template->file,
        );
    }

    private function lostTextNode(Diagnostic $template, string $path): Diagnostic
    {
        return new Diagnostic(
            new RecordCode('structure-unspellable'),
            $template->severity,
            $template->channel,
            'Carve source cannot spell a text node here',
            $path,
            $template->range,
            $template->file,
        );
    }

    private function emptyCodeFieldLoss(Diagnostic $entry, string $field): Diagnostic
    {
        return new Diagnostic(
            new RecordCode('field-unspellable'),
            $entry->severity,
            $entry->channel,
            "Carve source cannot spell field $field of a code node here",
            $entry->path . '/' . $field,
            $entry->range,
            $entry->file,
        );
    }

    private function laterCodeHasAttrs(Node $tree, string $path): bool
    {
        if (!preg_match('~^(.*)/(\\d+)$~', $path, $parts)) {
            return false;
        }
        for ($at = (int)$parts[2] + 1;; $at++) {
            $next = $this->nodeAt($tree, $parts[1] . '/' . $at);
            if (!$next instanceof Code) {
                return false;
            }
            if ($next->attrs !== null) {
                return true;
            }
        }
    }

    private function readbackCodeShifted(Node $tree, Node $readTree, string $path, Code $read): bool
    {
        if (!preg_match('~^(.*)/(\\d+)$~', $path, $parts)) {
            return false;
        }
        for ($at = (int)$parts[2] + 1;; $at++) {
            $later = $this->nodeAt($tree, $parts[1] . '/' . $at);
            if ($later === null) {
                return false;
            }
            if ($later instanceof Code && $later->value === $read->value && $later->attrs == $read->attrs) {
                return !$this->hasLaterMatchingReadbackCode($readTree, $parts[1], (int)$parts[2], $read);
            }
        }
    }

    private function hasLaterMatchingReadbackCode(Node $readTree, string $parent, int $at, Code $read): bool
    {
        for ($next = $at + 1;; $next++) {
            $later = $this->nodeAt($readTree, $parent . '/' . $next);
            if ($later === null) {
                return false;
            }
            if ($later instanceof Code && $later->value === $read->value && $later->attrs == $read->attrs) {
                return true;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Ast\Node $read
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     * @param array<string, bool> $paths
     * @param array<array-key, \MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private function lostEmptyCodeBefore(Node $tree, Node $read, Diagnostic $entry, array &$paths, array &$diagnostics): void
    {
        $path = $entry->path;
        if ($path === null || !preg_match('~^(.*)/(\\d+)$~', $path, $parts)) {
            return;
        }
        for ($at = (int)$parts[2] - 1; $at >= 0; $at--) {
            $previous = $parts[1] . '/' . $at;
            $node = $this->nodeAt($tree, $previous);
            if (!$node instanceof Code || $node->value !== '' || isset($paths[$previous])) {
                break;
            }
            $other = $this->nodeAt($read, $previous);
            if ($other instanceof Code && $other->value === '') {
                break;
            }
            $paths[$previous] = true;
            $diagnostics[] = new Diagnostic(
                new RecordCode('structure-unspellable'),
                $entry->severity,
                $entry->channel,
                'Carve source cannot spell a code node here',
                $previous,
                $entry->range,
                $entry->file,
            );
        }
    }

    private function withAbsorbedTextAttribute(WriteResult $written, Node $tree): WriteResult
    {
        $read = null;
        $diagnostics = $written->diagnostics;
        foreach ($diagnostics as $at => $entry) {
            if ($entry->code->value !== 'structure-unspellable' || $entry->path === null) {
                continue;
            }
            $owner = $this->nodeAt($tree, $entry->path);
            if ($owner === null) {
                continue;
            }
            $read ??= $this->compare->unpositioned($written->source);
            $readOwner = $this->nodeAt($read, $entry->path);
            if ($readOwner === null) {
                continue;
            }
            $absorbed = $this->oneAbsorbedText($owner, $readOwner, $entry->path);
            if ($absorbed === null) {
                continue;
            }
            [$path, $expected, $actual] = $absorbed;
            $normalized = $this->replaceAbsorbedText($owner, $expected, $actual);
            if (!$this->compare->readEquals($readOwner, $normalized)) {
                continue;
            }
            $diagnostics[$at] = new Diagnostic(
                new RecordCode(
                    'field-unspellable',
                ),
                $entry->severity,
                $entry->channel,
                'Carve source cannot spell the value field of a text node here',
                $path . '/value',
                $entry->range,
                $entry->file,
            );
        }

        return new WriteResult($written->source, $diagnostics);
    }

    /**
     * @return array{string, \MarkupCarve\Carve\Ast\Node\Text, \MarkupCarve\Carve\Ast\Node\Text}|null
     */
    private function oneAbsorbedText(Node $expected, Node $actual, string $path): ?array
    {
        $pending = [[$expected, $path]];
        $found = null;
        while ($pending !== []) {
            [$node, $at] = array_pop($pending);
            if ($node instanceof Text) {
                $other = $this->nodeAt($actual, substr($at, strlen($path)));
                $suffix = BraceBlock::of($node);
                if ($other instanceof Text && $suffix !== '' && $other->value === $node->value . $suffix) {
                    if ($found !== null) {
                        return null;
                    }
                    $found = [$at, $node, $other];
                }

                continue;
            }
            foreach ($this->nodeRead->childList($node) as $index => $child) {
                $pending[] = [$child, $at . '/children/' . $index];
            }
        }

        return $found;
    }

    private function replaceAbsorbedText(Node $node, Text $target, Text $actual): Node
    {
        if ($node === $target) {
            return $this->nodeRead->with($target, [
                'value' => $actual->value,
                'attrs' => $actual->attrs,
                'lang' => $actual->lang,
            ]);
        }
        $children = $this->nodeRead->childList($node);
        foreach ($children as $index => $child) {
            $children[$index] = $this->replaceAbsorbedText($child, $target, $actual);
        }

        return $children === [] ? $node : $this->nodeRead->withChildren($node, $children);
    }

    /**
     * C2-W-016, C2-W-124: the end of line takes the CR. If that leaves
     * a marker without its required body, its text node disappears too.
     */
    private function emptyMarkerOwner(Node $tree, string $path): ?Node
    {
        $suffix = '/children/0/children/0';
        if (!str_ends_with($path, $suffix)) {
            return null;
        }
        $body = $this->nodeAt($tree, substr($path, 0, -strlen($suffix)));
        if (!$body instanceof Footnote && !$body instanceof ListItem && !$body instanceof DefinitionDescription) {
            return null;
        }

        // Omitted siblings shift read-back indices. An attribute line
        // supplies marker content before the CR, so the marker survives.
        $first = $this->nodeRead->childList($body)[0] ?? null;

        if (!$first instanceof Paragraph || BraceBlock::of($first) !== '') {
            return null;
        }
        if ($body instanceof ListItem && $body->task !== null) {
            return $this->endsMarkerLine($first) ? $body : null;
        }

        return count($this->nodeRead->leafChildren($first)) === 1 ? $body : null;
    }

    private function endsMarkerLine(Heading|Paragraph $leaf): bool
    {
        $next = $leaf->children[1] ?? null;

        return $next === null || $next instanceof SoftBreak;
    }

    /**
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function carriageReturnLosses(Node $tree, string $path, Diagnostic $entry): array
    {
        $suffix = '/children/0';
        if (str_ends_with($path, $suffix)) {
            $parent = substr($path, 0, -strlen($suffix));
            $owner = $this->nodeAt($tree, $parent);
            if ($owner instanceof Heading && $this->endsMarkerLine($owner)) {
                return [
                    new Diagnostic(
                        new RecordCode('structure-unspellable'),
                        $entry->severity,
                        $entry->channel,
                        'Carve source cannot spell a heading node here',
                        $parent,
                        file: $entry->file,
                    ),
                ];
            }
        }

        $marker = $this->emptyMarkerOwner($tree, $path);
        if ($marker instanceof ListItem && $marker->task !== null) {
            // The checkbox becomes literal paragraph text, losing the task independently.
            $task = new Diagnostic(
                new RecordCode('field-unspellable'),
                $entry->severity,
                $entry->channel,
                'Carve source cannot spell the task field of a list_item node here',
                substr($path, 0, -strlen('/children/0/children/0')) . '/task',
                file: $entry->file,
            );

            return [$entry, $task];
        }

        return [$marker === null ? $entry : $this->lostTextNode($entry, $path)];
    }

    private function withLostTextShape(WriteResult $written, Node $tree): WriteResult
    {
        $candidates = [];
        foreach ($written->diagnostics as $at => $entry) {
            if ($entry->code->value !== 'field-unspellable' || $entry->path === null) {
                continue;
            }
            $end = strrpos($entry->path, '/');
            $path = $end === false ? '' : substr($entry->path, 0, $end);
            $node = $this->nodeAt($tree, $path);
            $value = str_ends_with($entry->path, '/value');
            if ($node instanceof Text && $node->value === ($value ? "\r" : '')) {
                $candidates[$at] = [$path, $node];
            }
        }
        if ($candidates === []) {
            return $written;
        }

        $read = null;
        $diagnostics = $written->diagnostics;
        foreach ($candidates as $at => [$path, $node]) {
            if ($node->value === "\r") {
                if (BraceBlock::of($node) !== '') {
                    continue;
                }
                $losses = $this->carriageReturnLosses($tree, $path, $diagnostics[$at]);
                $diagnostics[$at] = $losses[0];
                if (isset($losses[1])) {
                    $diagnostics[] = $losses[1];
                }

                continue;
            }
            $read ??= $this->compare->unpositioned($written->source);
            $other = $this->nodeAt($read, $path);
            if ($other instanceof Text && $other->value === $node->value) {
                continue;
            }
            $owner = $this->textSlotOwner($tree, $read, $path);
            if ($owner === null) {
                continue;
            }
            [$ownerPath, $ownerNode] = $owner;
            $entry = $diagnostics[$at];
            $type = $ownerNode->type()->value;
            $diagnostics[$at] = new Diagnostic(
                new RecordCode(
                    'structure-unspellable',
                ),
                $entry->severity,
                $entry->channel,
                "Carve source cannot spell a $type node here",
                $ownerPath,
                $entry->range,
                $entry->file,
            );
        }

        return new WriteResult($written->source, $diagnostics);
    }

    /**
     * @return array{string, \MarkupCarve\Carve\Ast\Node}|null
     */
    private function textSlotOwner(Node $tree, Node $read, string $textPath): ?array
    {
        $index = strrpos($textPath, '/');
        if ($index === false) {
            return null;
        }
        $slotPath = substr($textPath, 0, $index);
        $slotAt = strrpos($slotPath, '/');
        if ($slotAt === false) {
            return null;
        }
        $ownerPath = substr($slotPath, 0, $slotAt);
        $slot = substr($slotPath, $slotAt + 1);
        $owner = $this->nodeAt($tree, $ownerPath);
        $readOwner = $this->nodeAt($read, $ownerPath);
        if ($owner === null || $readOwner === null) {
            return null;
        }
        $expected = $this->nodeRead->nodes($owner, $slot);
        $actual = $this->nodeRead->nodes($readOwner, $slot);
        if ($expected === null || $actual === null || count($expected) === count($actual)) {
            return null;
        }

        return [$ownerPath, $owner];
    }
}
