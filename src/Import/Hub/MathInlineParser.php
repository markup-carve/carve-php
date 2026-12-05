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
 *
 * @internal
 */
final class MathInlineParser implements InlineParserInterface
{
    /**
     * The input lines before CommonMark removes paragraph continuation indent.
     *
     * @var array<string>
     */
    private array $sourceLines;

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

    public function __construct(string $source)
    {
        $this->sourceLines = preg_split('/\r\n|\r|\n/', $source) ?: [];
    }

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
        $value = $display ? self::displayValue($this->sourceFirstLine($raw, $text, $start, $inlineContext)) : $raw;
        $inlineContext->getContainer()->appendChild(new Math($value, $display));

        return true;
    }

    /**
     * CommonMark drops paragraph continuation indent before inline parsing. Restore the first math content line from
     * the source, after the enclosing quote or list prefix, so displayValue sees the same edge spaces as micromark.
     */
    private function sourceFirstLine(string $raw, string $text, int $at, InlineParserContext $context): string
    {
        $firstBreak = strpos($raw, "\n");
        $end = $firstBreak === false ? false : strpos($raw, "\n", $firstBreak + 1);
        $blockLine = $context->getContainer()->getStartLine();
        if ($firstBreak === false || $blockLine === null) {
            return $raw;
        }
        $line = $blockLine - 1 + substr_count(substr($text, 0, $at), "\n");
        $opener = $this->sourceLines[$line] ?? '';
        $content = $this->sourceLines[$line + 1] ?? '';
        $previousBreak = strrpos(substr($text, 0, $at), "\n");
        $begin = $previousBreak === false ? 0 : $previousBreak + 1;
        $visible = substr($text, $begin, $at + 2 + $firstBreak - $begin);
        if (!str_ends_with($opener, $visible)) {
            return $raw;
        }
        $removed = substr($opener, 0, strlen($opener) - strlen($visible));
        $prefix = self::contentPrefix($removed, $content);
        if (strlen($content) < $prefix) {
            return $raw;
        }
        $source = substr($content, $prefix);
        $parsed = $end === false ? substr($raw, $firstBreak + 1) : substr($raw, $firstBreak + 1, $end - $firstBreak - 1);
        $leading = strspn($source, " \t");
        if ($end === false) {
            if (!str_starts_with(substr($source, $leading), $parsed . '$$')) {
                return $raw;
            }
            $source = substr($source, 0, $leading + strlen($parsed));
        } elseif (ltrim($source, " \t") !== ltrim($parsed, " \t")) {
            return $raw;
        }

        return substr($raw, 0, $firstBreak + 1) . $source . ($end === false ? '' : substr($raw, $end));
    }

    /**
     * Finds the structural quote or list prefix without counting extra opener indent as formula indent.
     */
    private static function contentPrefix(string $removed, string &$content): int
    {
        $prefix = trim($removed) === '' ? 0 : strlen($removed);
        if (preg_match('/^(?:[ \t]*>[ \t]?)+[ \t]*$/', $removed) === 1) {
            $prefix = strlen(rtrim($removed, " \t")) + (strpbrk(substr($removed, -1), " \t") !== false ? 1 : 0);
        }
        if (preg_match('/(?:^|[ \t])(?:[-+*]|[0-9]+[.)])[ \t]*$/', $removed) === 1) {
            $initialSpaces = strspn($content, ' ');
            if ($initialSpaces < $prefix && ($content[$initialSpaces] ?? '') === "\t") {
                $content = self::expandIndent($content);
            }
            if (strspn($content, ' ') < $prefix) {
                $prefix = 0;
            }
        }

        return $prefix;
    }

    /**
     * A list continuation tab uses CommonMark's four-column stop before the math value is read.
     */
    private static function expandIndent(string $line): string
    {
        $spaces = '';
        $at = 0;
        while (($line[$at] ?? '') === ' ' || ($line[$at] ?? '') === "\t") {
            $spaces .= $line[$at] === ' ' ? ' ' : str_repeat(' ', 4 - strlen($spaces) % 4);
            $at++;
        }

        return $spaces . substr($line, $at);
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
