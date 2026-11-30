<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use WeakReference;

/**
 * Opt-in dollar math with the 0.1 rules (carve#7155): `$$x$$` is display math anywhere in a paragraph, `$x$` inline
 * math whose body neither starts nor ends with whitespace and whose closer no digit follows. Code spans and escapes in
 * the body hide their dollars; a body that is one code span is the span's content; a bare-number body stays text.
 */
final class MathInlineParser implements InlineParserInterface
{
    /**
     * @var \WeakReference<\League\CommonMark\Parser\Cursor>|null
     */
    private ?WeakReference $cursor = null;

    /**
     * Run length => the byte offsets of the backtick runs of that length, in order; indexed once per cursor.
     *
     * @var array<int, array<int>>
     */
    private array $runs = [];

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::string('$');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $this->index($cursor);
        $text = $cursor->getLine();
        $start = $cursor->getBytePosition();
        $display = ($text[$start + 1] ?? '') === '$';
        $open = $start + ($display ? 2 : 1);
        $first = $text[$open] ?? '';
        if ($first === '' || $first === '$' || (!$display && self::whitespace(self::charAt($text, $open)))) {
            return false;
        }
        $body = $this->body($text, $open, $display);
        if ($body === null) {
            return false;
        }
        [$end, $code] = $body;
        $raw = substr($text, $open, $end - $open);
        $length = $end - $start + ($display ? 2 : 1);
        $cursor->advanceBy(mb_strlen(substr($text, $start, $length), 'UTF-8'));
        if ($code !== null) {
            $inlineContext->getContainer()->appendChild(new Math($code, $display));

            return true;
        }
        if (!$display && preg_match('/^[\d.,]+$/', $raw) === 1) {
            $inlineContext->getContainer()->appendChild(new Text(substr($text, $start, $length)));

            return true;
        }
        $inlineContext->getContainer()->appendChild(new Math($display ? self::displayValue($raw) : $raw, $display));

        return true;
    }

    /**
     * Indexes the backtick runs of the cursor's text once, so a code span closer is a binary search, not a scan.
     */
    private function index(Cursor $cursor): void
    {
        if ($this->cursor !== null && $this->cursor->get() === $cursor) {
            return;
        }
        $this->cursor = WeakReference::create($cursor);
        $this->runs = [];
        preg_match_all('/`+/', $cursor->getLine(), $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $offset]) {
            $this->runs[strlen($run)][] = $offset;
        }
    }

    /**
     * The byte offset of the closer and, when the body is one code span, that span's content.
     *
     * @return array{int, string|null}|null
     */
    private function body(string $text, int $at, bool $display): ?array
    {
        $length = strlen($text);
        $last = '';
        $spans = 0;
        $chars = 0;
        $content = null;
        while ($at < $length) {
            $char = $text[$at];
            if ($char === '$') {
                if (!$display && self::whitespace($last)) {
                    return null;
                }
                if ($display) {
                    return ($text[$at + 1] ?? '') === '$' ? [$at, $spans === 1 && $chars === 0 ? $content : null] : null;
                }
                if (ctype_digit($text[$at + 1] ?? '')) {
                    return null;
                }

                return [$at, $spans === 1 && $chars === 0 ? $content : null];
            }
            if ($char === '`') {
                $run = strspn($text, '`', $at);
                $close = $this->codeSpanEnd($at + $run, $run);
                if ($close === null) {
                    $chars++;
                    $at += $run;
                } else {
                    $spans++;
                    $content = self::codeContent(substr($text, $at + $run, $close - $at - $run));
                    $at = $close + $run;
                }
                $last = '`';

                continue;
            }
            $chars++;
            $character = self::charAt($text, $at);
            $at += strlen($character);
            $last = $character;
            if ($character === '\\' && preg_match('/[!-\/:-@\[-`{-~]/', $text[$at] ?? '') === 1) {
                $last = $text[$at];
                $at++;
            }
        }

        return null;
    }

    /**
     * The start of the first backtick run exactly `$run` long at or after `$from`, as CommonMark closes a code span.
     */
    private function codeSpanEnd(int $from, int $run): ?int
    {
        $runs = $this->runs[$run] ?? [];
        $low = 0;
        $high = count($runs);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($runs[$middle] < $from) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $runs[$low] ?? null;
    }

    /**
     * CommonMark's code span content: line endings as spaces, one padding space stripped from both ends.
     */
    private static function codeContent(string $value): string
    {
        $value = (string)preg_replace('/\r\n|\r|\n/', ' ', $value);
        if (strlen($value) > 2 && $value[0] === ' ' && $value[-1] === ' ' && trim($value, ' ') !== '') {
            return substr($value, 1, -1);
        }

        return $value;
    }

    /**
     * A display body loses its edge line endings, then one padding space per side as a 0.1 code span did.
     */
    private static function displayValue(string $value): string
    {
        $trimmed = (string)preg_replace('/^[ \t]*(?:\r\n|\r|\n)|(?:\r\n|\r|\n)[ \t]*$/', '', $value);

        return preg_match('/^ [\s\S]*[^ ][\s\S]* $/', $trimmed) === 1 ? substr($trimmed, 1, -1) : $trimmed;
    }

    private static function charAt(string $text, int $at): string
    {
        return preg_match('/./su', $text, $match, 0, $at) === 1 ? $match[0] : ($text[$at] ?? '');
    }

    /**
     * A JavaScript `\s`.
     */
    private static function whitespace(string $char): bool
    {
        return $char === ''
            || preg_match('/^[\s\x{00a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]$/u', $char) === 1;
    }
}
