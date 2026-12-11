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
     * C2-T-077: the inline tags that flatten a block tag inside them; a list item or a table cell hosts blocks again.
     *
     * @var array<string, bool>
     */
    private const BLOCK_HOSTS = [
        'b' => false,
        'i' => false,
        'u' => false,
        's' => false,
        'strike' => false,
        'sup' => false,
        'sub' => false,
        'url' => false,
        'email' => false,
        'color' => false,
        'size' => false,
        'font' => false,
        '*' => true,
        'td' => true,
        'th' => true,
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

    private readonly BbcodeTags $tags;

    /**
     * The findings of the read, in source order.
     *
     * @var array<int, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $diagnostics = [];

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
        preg_match_all(self::TAG, $this->input, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            $this->tag($match);
        }
        $this->text(substr($this->input, $this->at));
        for ($open = count($this->stack); $open > 1; $open--) {
            $this->unwindOne(strlen($this->input));
        }

        return $this->root->children;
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
        $top = $this->top();
        if (isset(BbcodeTags::VERBATIM[$top->name]) && !($slash && $name === $top->name)) {
            return;
        }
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
        $this->diagnostics[] = new Diagnostic(
            new RecordCode(
                'import-element-mapped',
            ),
            Severity::Warning,
            Channel::RenderLoss,
            'BBCode tag [' . $name . '] has no counterpart; its content is kept',
            foreignType: 'bbcode:' . $name,
        );
    }

    private function loss(BbcodeTag $tag, string $foreignType, string $message): void
    {
        $end = (int)strpos($this->input, ']', $tag->start) + 1;
        $offsets = $this->offsets ??= new InputOffsets($this->input, $this->original);
        $this->diagnostics[] = new Diagnostic(
            new RecordCode(
                'import-attribute-dropped',
            ),
            Severity::Warning,
            Channel::RenderLoss,
            $message,
            range: (new OffsetRange())($offsets->original($tag->start), $offsets->original($end)),
            foreignType: $foreignType,
        );
    }

    private function close(string $name, string $whole, int $start): void
    {
        $open = $this->lastOpen($name);
        if ($open <= 0) {
            $this->text($whole);

            return;
        }
        for ($depth = count($this->stack) - 1; $depth > $open; $depth--) {
            $this->unwindOne($start);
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
        if (isset(BbcodeTags::BLOCK[$name]) && $this->flattens()) {
            $this->flattened($tag, $whole);
        }
        $this->top()->children[] = $tag;
        if (!isset(self::VOID[$name]) || $name === '*') {
            $this->stack[] = $tag;
        }
    }

    /**
     * Whether a block tag opened now is flattened into an inline tag and is the outermost block flattened there.
     */
    private function flattens(): bool
    {
        $inline = false;
        foreach ($this->stack as $open) {
            $hostsBlocks = self::BLOCK_HOSTS[$open->name] ?? null;
            if ($hostsBlocks !== null) {
                $inline = !$hostsBlocks;
            } elseif ($inline && isset(BbcodeTags::BLOCK[$open->name])) {
                return false;
            }
        }

        return $inline;
    }

    private function flattened(BbcodeTag $tag, string $whole): void
    {
        $offsets = $this->offsets ??= new InputOffsets($this->input, $this->original);
        $this->diagnostics[] = new Diagnostic(
            new RecordCode(
                'import-element-mapped',
            ),
            Severity::Warning,
            Channel::RenderLoss,
            'BBCode [' . $tag->name . '] inside an inline tag is flattened; its text is kept',
            range: (new OffsetRange())($offsets->original($tag->start), $offsets->original($tag->start + strlen($whole))),
            foreignType: 'bbcode:' . $tag->name,
        );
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
