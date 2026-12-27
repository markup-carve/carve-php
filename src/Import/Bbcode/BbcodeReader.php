<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

use LogicException;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\OffsetRange;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * Tags pair by name on a stack; unmatched delimiters stay literal text (C2-T-078).
 *
 * @internal
 */
final class BbcodeReader
{
    /**
     * @var string
     */
    private const TAG = '/\[(\/?)([a-z*]+)(?:=([^\]]*)|[ \t]+([^\]]*))?\]/iu';

    /**
     * @var array
     */
    /**
     * @var array<string, true>
     */
    private const VOID = ['hr' => true, '*' => true];

    /**
     * Structural tags have meaning only immediately inside their container.
     *
     * @var array<string, string>
     */
    private const PARENT = ['tr' => 'table', 'td' => 'tr', 'th' => 'tr'];

    /**
     * @var array<string, true>
     */
    private const INLINE_HOSTS = [
        'b' => true,
        'i' => true,
        'u' => true,
        's' => true,
        'strike' => true,
        'sup' => true,
        'sub' => true,
        'url' => true,
        'email' => true,
        'color' => true,
        'size' => true,
        'font' => true,
    ];

    private readonly BbcodeTag $root;

    /**
     * The open tags, the root first.
     *
     * @var array<int, \MarkupCarve\Carve\Import\Bbcode\BbcodeTag>
     */
    private array $stack;

    private int $at = 0;

    /**
     * The open depth of each unknown tag name.
     *
     * @var array<string, int>
     */
    private array $unknown = [];

    /**
     * @var list<\MarkupCarve\Carve\Import\Bbcode\UnknownTagChange>
     */
    private array $unknownChanges = [];

    private ?InputOffsets $offsets = null;

    private bool $hasInlineBlock = false;

    private readonly BbcodeTags $tags;

    /**
     * The findings of the read, in source order.
     *
     * @var array<int, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $diagnostics = [];

    /**
     * @var list<int> The input position at which each existing finding was reported.
     */
    private array $diagnosticEvents = [];

    /**
     * @param string $input The input with every line ending a line feed.
     * @param string $original The caller's input, which finding ranges locate.
     */
    public function __construct(
        private readonly string $input,
        private readonly string $original,
    ) {
        $this->tags = new BbcodeTags();
        $this->root = new BbcodeTag('', null, 0);
        $this->stack = [$this->root];
    }

    /**
     * @return array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag>
     */
    public function read(): array
    {
        $from = 0;
        while (
            $from !== null
            && preg_match(self::TAG, $this->input, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $from) === 1
        ) {
            $this->tag($match);
            $from = $this->nextTagFrom();
        }
        $this->text(substr($this->input, $this->at));
        for ($open = count($this->stack); $open > 1; $open--) {
            $this->unwindOne(strlen($this->input));
        }
        if ($this->hasInlineBlock) {
            $this->reportFlattenedBlocks();
        }

        return $this->root->children;
    }

    /**
     * C2-T-077: nothing in a protected tag is a tag, so the scan goes on at its closer; null where it has none.
     */
    private function nextTagFrom(): ?int
    {
        $name = $this->top()->name;
        if (!isset(BbcodeTags::VERBATIM[$name])) {
            return $this->at;
        }
        $closer = '/\[\/' . $name . '(?:=[^\]]*|[ \t]+[^\]]*)?\]/i';

        return preg_match($closer, $this->input, $match, PREG_OFFSET_CAPTURE, $this->at) === 1 ? $match[0][1] : null;
    }

    private function top(): BbcodeTag
    {
        return $this->stack[count($this->stack) - 1];
    }

    private function text(string $value): void
    {
        if ($value === '') {
            return;
        }
        $children = &$this->top()->children;
        $last = count($children) - 1;
        if ($last >= 0 && is_string($children[$last])) {
            $children[$last] .= $value;
        } else {
            $children[] = $value;
        }
    }

    /**
     * @param array<int, array{0: string|null, 1: int}> $match
     */
    private function tag(array $match): void
    {
        $whole = (string)$match[0][0];
        $slash = $match[1][0] === '/';
        $name = mb_strtolower((string)$match[2][0], 'UTF-8');
        $start = $match[0][1];
        $this->text(substr($this->input, $this->at, $start - $this->at));
        $this->at = $start + strlen($whole);
        if (!$this->tags->known($name)) {
            $this->unknownTag($name, $slash, $whole);

            return;
        }
        if ($slash) {
            $this->close($name, $whole, $start);
        } else {
            $this->open($name, $match[3][0] ?? $match[4][0], $start, $whole);
        }
    }

    private function unknownTag(string $name, bool $slash, string $whole): void
    {
        $depth = $this->unknown[$name] ?? 0;
        if ($slash) {
            if ($depth === 0) {
                $this->text($whole);
            } else {
                $this->unknownChanges[] = new UnknownTagChange($name, $depth);
                $this->unknown[$name] = $depth - 1;
            }

            return;
        }
        $this->unknownChanges[] = new UnknownTagChange($name, $depth);
        $this->unknown[$name] = $depth + 1;
        $this->addDiagnostic(new Diagnostic(
            new RecordCode(
                'import-element-mapped',
            ),
            Severity::Warning,
            Channel::RenderLoss,
            'BBCode tag [' . $name . '] has no counterpart; its content is kept',
            foreignType: 'bbcode:' . $name,
        ));
    }

    private function addDiagnostic(Diagnostic $diagnostic): void
    {
        $this->diagnostics[] = $diagnostic;
        $this->diagnosticEvents[] = $this->at;
    }

    private function loss(BbcodeTag $tag, string $foreignType, string $message): void
    {
        $end = (int)strpos($this->input, ']', $tag->start) + 1;
        $offsets = $this->offsets ??= new InputOffsets($this->input, $this->original);
        $this->addDiagnostic(new Diagnostic(
            new RecordCode(
                'import-attribute-dropped',
            ),
            Severity::Warning,
            Channel::RenderLoss,
            $message,
            range: (new OffsetRange())($offsets->original($tag->start), $offsets->original($end)),
            foreignType: $foreignType,
        ));
    }

    private function close(string $name, string $whole, int $start): void
    {
        $open = $this->lastOpen($name);
        if ($open <= 0) {
            $this->text($whole);

            return;
        }
        for ($depth = count($this->stack) - 1; $depth > $open; $depth--) {
            $this->unwindForCloser($start);
        }
        $closed = array_pop($this->stack);
        if ($closed === null) {
            return;
        }
        if ($closed->literal) {
            $this->restoreLiteral($closed, $this->top(), $this->at);

            return;
        }
        if (isset(BbcodeTags::PLAIN[$closed->name])) {
            $this->loss($closed, 'bbcode:' . $closed->name, 'Dropped BBCode ' . $closed->name . ' styling');
        }
        if ($closed->name === 'quote' && $closed->value !== null) {
            foreach ((new QuoteAttribution($closed->value))->dropped as $field) {
                $this->loss($closed, 'bbcode:quote', 'Dropped unsupported quote field ' . $field->field);
            }
        }
        if ($closed->name === 'img' && $this->tags->isImageSize($closed->value)) {
            $this->loss($closed, 'bbcode:img', 'Dropped BBCode image dimensions');
        }
        if ($closed->name === 'spoiler' && $closed->value !== null) {
            $this->loss($closed, 'bbcode:spoiler', 'Dropped BBCode spoiler title');
        }
    }

    private function open(string $name, ?string $raw, int $start, string $whole): void
    {
        if (isset(self::PARENT[$name]) && $this->top()->name !== self::PARENT[$name]) {
            $tag = new BbcodeTag($name, $raw, $start, count($this->diagnostics), true, count($this->unknownChanges));
            $this->top()->children[] = $tag;
            $this->stack[] = $tag;

            return;
        }
        if ($name === '*') {
            if ($this->top()->name === '*') {
                array_pop($this->stack);
            }
            if ($this->top()->name !== 'list') {
                $this->text($whole);

                return;
            }
        }
        $tag = new BbcodeTag(
            $name,
            $name === 'quote' ? $raw : $this->unquote($raw),
            $start,
            count($this->diagnostics),
            false,
            count($this->unknownChanges),
        );
        if (isset(BbcodeTags::BLOCK[$name])) {
            foreach ($this->stack as $ancestor) {
                if (isset(self::INLINE_HOSTS[$ancestor->name])) {
                    $this->hasInlineBlock = true;

                    break;
                }
            }
        }
        $this->top()->children[] = $tag;
        if (!isset(self::VOID[$name]) || $name === '*') {
            $this->stack[] = $tag;
        }
    }

    private function flattened(BbcodeTag $tag): Diagnostic
    {
        $end = (int)strpos($this->input, ']', $tag->start) + 1;
        $offsets = $this->offsets ??= new InputOffsets($this->input, $this->original);

        return new Diagnostic(
            new RecordCode(
                'import-element-mapped',
            ),
            Severity::Warning,
            Channel::RenderLoss,
            'BBCode [' . $tag->name . '] inside an inline tag is flattened; its text is kept',
            range: (new OffsetRange())($offsets->original($tag->start), $offsets->original($end)),
            foreignType: 'bbcode:' . $tag->name,
        );
    }

    private function reportFlattenedBlocks(): void
    {
        /** @var list<array{\MarkupCarve\Carve\Import\Bbcode\BbcodeTag, bool, bool}> $pending */
        $pending = [];
        foreach (array_reverse($this->root->children) as $child) {
            if ($child instanceof BbcodeTag) {
                $pending[] = [$child, false, false];
            }
        }
        $mapped = [];
        while ($pending !== []) {
            [$tag, $inline, $flattened] = array_pop($pending);
            $nowMapped = $inline && isset(BbcodeTags::BLOCK[$tag->name]) && !$flattened;
            if ($nowMapped) {
                $mapped[] = [$tag->start, $this->flattened($tag)];
            }
            foreach (array_reverse($tag->children) as $child) {
                if ($child instanceof BbcodeTag) {
                    $pending[] = [$child, $inline || isset(self::INLINE_HOSTS[$tag->name]), $flattened || $nowMapped];
                }
            }
        }
        $this->mergeMapped($mapped);
    }

    /**
     * @param list<array{int, \MarkupCarve\Carve\Diagnostics\Diagnostic}> $mapped
     */
    private function mergeMapped(array $mapped): void
    {
        if ($mapped === []) {
            return;
        }
        $ordered = [];
        $at = 0;
        foreach ($mapped as [$position, $diagnostic]) {
            while (($this->diagnosticEvents[$at] ?? PHP_INT_MAX) <= $position) {
                $ordered[] = $this->diagnostics[$at++];
            }
            $ordered[] = $diagnostic;
        }
        while (isset($this->diagnostics[$at])) {
            $ordered[] = $this->diagnostics[$at++];
        }
        $this->diagnostics = $ordered;
    }

    private function unwindForCloser(int $end): void
    {
        $open = array_pop($this->stack);
        if ($open === null || $open->name === '*') {
            return;
        }
        $parent = $this->top();
        if (in_array($open->name, ['list', 'table', 'tr', 'td', 'th'], true)) {
            $this->restoreLiteral($open, $parent, $end);

            return;
        }
        $at = array_search($open, $parent->children, true);
        if ($at === false) {
            return;
        }
        $end = (int)strpos($this->input, ']', $open->start) + 1;
        array_splice($parent->children, $at, 1, [substr($this->input, $open->start, $end - $open->start), ...$open->children]);
    }

    /**
     * An unclosed tag is literal text again, and its content stays in place.
     */
    private function unwindOne(int $end): void
    {
        $open = array_pop($this->stack);
        if ($open === null || $open->name === '*') {
            return;
        }
        $this->restoreLiteral($open, $this->top(), $end);
    }

    /**
     * Restore a refused or unclosed tag's complete source and discard findings from its speculative children.
     *
     * @throws \LogicException
     */
    private function restoreLiteral(BbcodeTag $open, BbcodeTag $parent, int $end): void
    {
        $at = array_search($open, $parent->children, true);
        if ($at === false) {
            return;
        }
        array_splice($this->diagnostics, $open->diagnosticStart);
        array_splice($this->diagnosticEvents, $open->diagnosticStart);
        for ($count = count($this->unknownChanges); $count > $open->unknownStart; $count--) {
            $change = array_pop($this->unknownChanges);
            if ($change === null) {
                throw new LogicException('Unknown tag change log is empty');
            }
            if ($change->previousDepth === 0) {
                unset($this->unknown[$change->name]);
            } else {
                $this->unknown[$change->name] = $change->previousDepth;
            }
        }
        array_splice($parent->children, $at, 1, [substr($this->input, $open->start, $end - $open->start)]);
    }

    private function lastOpen(string $name): int
    {
        for ($index = count($this->stack) - 1; $index >= 0; $index--) {
            if ($this->stack[$index]->name === $name) {
                return $index;
            }
        }

        return -1;
    }

    private function unquote(?string $value): ?string
    {
        if ($value === null || strlen($value) < 2) {
            return $value;
        }
        $quote = $value[0];

        return ($quote === '"' || $quote === "'") && $value[-1] === $quote ? substr($value, 1, -1) : $value;
    }
}
