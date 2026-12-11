<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * Internal engine type.
 *
 * @internal
 */
final class MarkdownDialectInlineParser implements InlineParserInterface
{
    private ?string $indexedLine = null;

    private int $lastBracket = -1;

    private int $lastBrace = -1;

    /**
     * Parsed inline HTML and its assessments by source body.
     *
     * @var array<string, array{string, array<array{type: string, line: int, parent: int|null,
     *   denied?: bool, url?: string|null, label?: string}>}>
     */
    private array $inlineCache = [];

    public function __construct(
        private readonly bool $gfm,
        private readonly bool $attributes,
        private readonly bool $notes,
        private readonly bool $math,
        private readonly bool $highlight,
        private readonly bool $superscript,
        private readonly FootnoteRefParser $footnotes,
        private readonly ?GfmReferences $references,
        private readonly MarkdownDialect $dialect,
    ) {
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('[\[\^\{]');
    }

    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        $line = $cursor->getLine();
        $at = $cursor->getBytePosition();
        $this->index($line);
        $char = $line[$at] ?? '';
        if ($char === '^' && $this->notes && ($line[$at + 1] ?? '') === '[') {
            return $this->note($context, $line, $at);
        }
        if ($char === '[' && $this->attributes) {
            return $this->span($context, $line, $at);
        }
        if ($char === '{' && $this->attributes) {
            return $this->glued($context, $line, $at);
        }

        return false;
    }

    private function index(string $line): void
    {
        if ($this->indexedLine === $line) {
            return;
        }
        $this->indexedLine = $line;
        $lastBracket = strrpos($line, ']');
        $lastBrace = strrpos($line, '}');
        $this->lastBracket = $lastBracket === false ? -1 : $lastBracket;
        $this->lastBrace = $lastBrace === false ? -1 : $lastBrace;
    }

    private function note(InlineParserContext $context, string $line, int $at): bool
    {
        $end = $this->bracketEnd($line, $at + 1);
        if ($end === null) {
            return false;
        }
        $body = substr($line, $at + 2, $end - $at - 2);
        [$bodyHtml, $assessments] = $this->inlineHtml($body, $context);
        $html = '<span data-carve-import-note="">' . $bodyHtml . '</span>';
        $context->getContainer()->appendChild(new MarkdownDialectInline($html, false, $assessments, substr_count($body, "\n")));
        $context->getCursor()->advanceBy(mb_strlen(substr($line, $at, $end - $at + 1), 'UTF-8'));

        return true;
    }

    private function span(InlineParserContext $context, string $line, int $at): bool
    {
        $end = $this->bracketEnd($line, $at);
        if ($end === null || ($line[$end + 1] ?? '') !== '{') {
            return false;
        }
        $listEnd = $this->listEnd($line, $end + 1);
        if ($listEnd === null) {
            return false;
        }
        $payload = substr($line, $end + 1, $listEnd - $end);
        if ($this->dialect->attributes($payload) === null) {
            return false;
        }
        $body = substr($line, $at + 1, $end - $at - 1);
        if ($body === '' || $body[0] === '^') {
            return false;
        }
        [$bodyHtml, $assessments] = $this->inlineHtml($body, $context);
        $html = '<span>' . $bodyHtml . '</span>' . self::marker($payload);
        $context->getContainer()->appendChild(new MarkdownDialectInline($html, true, $assessments, substr_count($body, "\n")));
        $context->getCursor()->advanceBy(mb_strlen(substr($line, $at, $listEnd - $at + 1), 'UTF-8'));

        return true;
    }

    private function glued(InlineParserContext $context, string $line, int $at): bool
    {
        $last = $context->getContainer()->lastChild();
        $previous = $at > 0 ? $line[$at - 1] : '';
        if ($last === null || !str_contains('*_~`)>]}', $previous)) {
            return false;
        }
        $end = $this->listEnd($line, $at);
        if ($end === null) {
            return false;
        }
        $payload = substr($line, $at, $end - $at + 1);
        if (
            $this->dialect->attributes($payload) === null
            || (trim(substr($payload, 1, -1)) === '' && (!$last instanceof MarkdownDialectInline || !$last->span))
        ) {
            return false;
        }
        $context->getContainer()->appendChild(new MarkdownDialectInline(
            self::marker($payload),
            $last instanceof MarkdownDialectInline && $last->span,
        ));
        $context->getCursor()->advanceBy(mb_strlen($payload, 'UTF-8'));

        return true;
    }

    private static function marker(string $payload): string
    {
        return '<span data-carve-import-attrs="' . Sink::escape($payload) . '"></span>';
    }

    private function bracketEnd(string $line, int $open): ?int
    {
        if ($this->lastBracket <= $open) {
            return null;
        }
        $depth = 0;
        $length = strlen($line);
        for ($i = $open; $i < $length; $i++) {
            $char = $line[$i];
            if ($char === '\\') {
                $i++;

                continue;
            }
            if ($char === '`') {
                $i = self::codeEnd($line, $i);

                continue;
            }
            if ($char === '[') {
                if (self::exceedsDepth(++$depth)) {
                    return null;
                }
            } elseif ($char === ']' && --$depth === 0) {
                return $i;
            } elseif ($char !== ']') {
                continue;
            }
        }

        return null;
    }

    private static function exceedsDepth(int $depth): bool
    {
        return $depth > 32;
    }

    private static function codeEnd(string $line, int $open): int
    {
        $size = strspn($line, '`', $open);
        $next = strpos($line, str_repeat('`', $size), $open + $size);

        return $next === false ? $open + $size - 1 : $next + $size - 1;
    }

    private function listEnd(string $line, int $open): ?int
    {
        if ($this->lastBrace <= $open) {
            return null;
        }
        $quote = '';
        $escaped = false;
        for ($i = $open + 1, $length = strlen($line); $i < $length; $i++) {
            $char = $line[$i];
            if ($char === "\n" || $char === "\r") {
                return null;
            }
            if ($quote !== '') {
                if (!$escaped && $char === $quote) {
                    $quote = '';
                }
                $escaped = !$escaped && $char === '\\';
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '{') {
                return null;
            } elseif ($char === '}') {
                return $i;
            }
        }

        return null;
    }

    /**
     * @return array{string, array<array{type: string, line: int, parent: int|null, denied?: bool, url?: string|null, label?: string}>}
     */
    private function inlineHtml(string $body, InlineParserContext $context): array
    {
        if ($body === '') {
            return ['', []];
        }
        if (isset($this->inlineCache[$body])) {
            return $this->inlineCache[$body];
        }
        if (count($this->inlineCache) >= 1024) {
            $this->inlineCache = [];
        }
        $this->references?->author($context);
        $sink = new Sink($body, $this->dialect);
        $html = MarkdownHtml::html(
            $body,
            $this->gfm,
            $sink,
            math: $this->math,
            highlight: $this->highlight,
            superscript: $this->superscript,
            attributes: $this->attributes,
            inlineFootnotes: $this->notes,
            abbreviations: $this->gfm,
            references: $context->getReferenceMap(),
            footnoteLabels: $this->gfm ? $this->footnotes->labelsFor($context->getContainer()) : [],
            outerReferences: $this->references,
        );
        if (preg_match('/\A<p>(.*)<\/p>\s*\z/s', $html, $match) === 1) {
            return $this->inlineCache[$body] = [$match[1], $sink->assessments];
        }

        return $this->inlineCache[$body] = [Sink::escape($body), $sink->assessments];
    }
}
