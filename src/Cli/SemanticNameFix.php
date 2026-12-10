<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Lint\SemanticNameForm;

/**
 * Rewrite the old semantic extension spelling using its parsed extent and the attached attribute chain.
 *
 * @internal
 */
final class SemanticNameFix
{
    /**
     * @var list<array{int, int}>
     */
    private array $unsafe = [];

    /**
     * @var array<int, list<int>> Brackets to escape, by the parent extension's start offset.
     */
    private array $brackets = [];

    /**
     * Brackets in literal text directly before a migrated form.
     *
     * @var array<int, list<int>>
     */
    private array $leadingBrackets = [];

    private SemanticNameForm $names;

    public function __construct(private string $source)
    {
        $this->names = new SemanticNameForm();
        $previous = null;
        foreach ((new NodeWalker(Carve::parse($source)))->walk() as $node) {
            if ($node instanceof Link && $node->refForm !== null && $node->href === null) {
                $this->mark($node);
            }
            if ($node instanceof InlineExtension && $this->startsWithFootnote($node)) {
                $this->mark($node);
            }
            if ($node instanceof InlineExtension) {
                $this->bracketsIn($node);
            }
            if ($previous instanceof Text && $node instanceof InlineExtension) {
                $this->bracketsBefore($previous, $node);
            }
            $previous = $node;
        }
    }

    private function startsWithFootnote(InlineExtension $extension): bool
    {
        $first = $extension->children[0] ?? null;

        return $first instanceof InlineFootnote && $first->pos !== null && $extension->pos !== null
            && $first->pos->startOffset === $extension->pos->startOffset + strlen($extension->name) + 2;
    }

    private function mark(Link|InlineExtension $node): void
    {
        $pos = $node->pos ?? null;
        if ($pos !== null) {
            $this->unsafe[] = [$pos->startOffset, $pos->endOffset];
        }
    }

    private function bracketsIn(InlineExtension $parent): void
    {
        $start = $parent->pos?->startOffset;
        if ($start === null) {
            return;
        }
        foreach ($parent->children as $index => $child) {
            $next = $parent->children[$index + 1] ?? null;
            if (
                !$child instanceof Text || !$next instanceof InlineExtension || !$this->names->isName($next->name)
                || $child->pos === null || $next->pos === null
                || $child->pos->endOffset !== $next->pos->startOffset
                || ($this->source[$child->pos->endOffset - 1] ?? '') !== ']'
            ) {
                continue;
            }
            for ($at = $child->pos->startOffset; $at < $child->pos->endOffset; $at++) {
                if (($this->source[$at] === '[' || $this->source[$at] === ']') && !$this->escaped($at)) {
                    $this->brackets[$start][] = $at;
                }
            }
        }
    }

    private function bracketsBefore(Text $text, InlineExtension $next): void
    {
        if (
            !$this->names->isName($next->name) || $text->pos === null || $next->pos === null
            || $text->pos->endOffset !== $next->pos->startOffset
            || ($this->source[$text->pos->endOffset - 1] ?? '') !== ']'
        ) {
            return;
        }
        for ($at = $text->pos->startOffset; $at < $text->pos->endOffset; $at++) {
            if (($this->source[$at] === '[' || $this->source[$at] === ']') && !$this->escaped($at)) {
                $this->leadingBrackets[$next->pos->startOffset][] = $at;
            }
        }
    }

    /**
     * @return array{int, int, string, string}|null
     */
    public function edit(ByteRange $range): ?array
    {
        $start = $range->startOffset;
        $end = $range->endOffset;
        foreach ($this->unsafe as [$from, $to]) {
            if ($start >= $from && $start < $to || $from >= $start && $from < $end) {
                return null;
            }
        }
        $old = substr($this->source, $start, $end - $start);
        if (preg_match('/^:([a-z]+)\[(.*)\]$/s', $old, $matches) !== 1) {
            return null;
        }
        $name = $matches[1];
        $body = $matches[2];
        foreach (array_reverse($this->brackets[$range->startOffset] ?? []) as $bracket) {
            $inside = $bracket - $range->startOffset - strlen($name) - 2;
            $body = substr_replace($body, '\\', $inside, 0);
        }
        $prefix = '';
        if ($start > 0 && $this->source[$start - 1] === '^' && !$this->escaped($start - 1)) {
            $start--;
            $prefix = '\\^';
        }
        if (str_starts_with($body, '^')) {
            $body = '\\' . $body;
        }
        $leading = '';
        $brackets = $this->leadingBrackets[$range->startOffset] ?? [];
        if ($brackets !== []) {
            $leading = substr($this->source, $brackets[0], $start - $brackets[0]);
            foreach (array_reverse($brackets) as $bracket) {
                $leading = substr_replace($leading, '\\', $bracket - $brackets[0], 0);
            }
            $start = $brackets[0];
        }
        [$tailEnd, $tail] = $this->attributes($end);

        return [$start, $tailEnd, $leading . $prefix . '[' . $body . ']{' . $name . '}' . $tail, 'deprecated-semantic-name-form'];
    }

    private function escaped(int $at): bool
    {
        $slashes = 0;
        for ($i = $at - 1; $i >= 0 && $this->source[$i] === '\\'; $i--) {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    /**
     * @return array{int, string}
     */
    private function attributes(int $at): array
    {
        $lineEnd = strpos($this->source, "\n", $at);
        $limit = $lineEnd === false ? strlen($this->source) : $lineEnd;
        $output = '';
        $detached = false;
        while (($this->source[$at] ?? '') === '{') {
            $next = AttributeParser::read($this->source, $at, $limit, new Attrs());
            if ($next < 0) {
                break;
            }
            $block = substr($this->source, $at, $next - $at);
            if ($block === '{}') {
                $detached = true;
            }
            $output .= ($detached ? '\\' : '') . ($detached ? $block : $this->renameKeys($block));
            $at = $next;
        }

        return [$at, $output];
    }

    private function renameKeys(string $block): string
    {
        $out = '';
        $quote = '';
        $length = strlen($block);
        for ($i = 0; $i < $length;) {
            $char = $block[$i];
            if ($quote !== '') {
                $out .= $char;
                if ($char === $quote) {
                    $slashes = 0;
                    for ($before = $i - 1; $before >= 0 && $block[$before] === '\\'; $before--) {
                        $slashes++;
                    }
                    if ($slashes % 2 === 0) {
                        $quote = '';
                    }
                }
                $i++;

                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                $out .= $char;
                $i++;

                continue;
            }
            if (
                ($char === '{' || $char === ' ')
                && preg_match('/\G(abbr|time|kbd|samp|var|cite|dfn|q)(?=[= }])/', $block, $match, 0, $i + 1) === 1
            ) {
                $key = $match[1];
                $out .= $char . strtoupper($key);
                $i += strlen($key) + 1;

                continue;
            }
            $out .= $char;
            $i++;
        }

        return $out;
    }
}
