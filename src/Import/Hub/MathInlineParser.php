<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Node\Block\AbstractBlock;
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
     * @var \WeakReference<\League\CommonMark\Parser\Cursor>|null
     */
    private ?WeakReference $cursor = null;

    private TickRuns $runs;

    /**
     * The byte offsets of the line endings in the cursor's text.
     *
     * @var array<int>
     */
    private array $breaks = [];

    public function __construct(private readonly SourceIndents $indents)
    {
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
        $value = $this->withIndents($raw, $start, $display, $inlineContext->getContainer());
        $inlineContext->getContainer()->appendChild(new Math($display ? self::displayValue($value) : $value, $display));

        return true;
    }

    /**
     * The body with the indent of its lines. Where both delimiters stand alone on their line, each line loses up to the
     * indent of the opener, as in a math block.
     */
    private function withIndents(string $raw, int $start, bool $display, AbstractBlock $block): string
    {
        $end = $block->getEndLine();
        if ($end === null || !str_contains($raw, "\n")) {
            return $raw;
        }
        // Link definitions before the text belong to the same block, so its lines count from the end.
        $first = $end - count($this->breaks) - ($block instanceof Heading ? 1 : 0);
        $before = TickRuns::firstAtLeast($this->breaks, $start);
        $line = $first + $before;
        $opensLine = $start === ($before === 0 ? 0 : $this->breaks[$before - 1] + 1);
        $width = $display && $opensLine && preg_match('/^[ \t]*\n(?:[\s\S]*\n)?[ \t]*$/D', $raw) === 1 ? $this->indents->width($line) : 0;
        $lines = explode("\n", $raw);
        foreach ($lines as $at => $text) {
            if ($at > 0) {
                $lines[$at] = $this->indents->dedented($line + $at, $width) . $text;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Indexes the backtick runs and lines of the cursor's text once, so a lookup is a binary search, not a scan.
     */
    private function index(Cursor $cursor): void
    {
        if ($this->cursor !== null && $this->cursor->get() === $cursor) {
            return;
        }
        $this->cursor = WeakReference::create($cursor);
        $this->runs = new TickRuns($cursor->getLine());
        preg_match_all('/\n/', $cursor->getLine(), $matches, PREG_OFFSET_CAPTURE);
        $this->breaks = array_column($matches[0], 1);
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
                $close = $this->runs->closer($at + $run, $run);
                if ($close === null) {
                    $chars++;
                    $at += $run;
                } else {
                    $spans++;
                    $content = TickRuns::content(substr($text, $at + $run, $close - $at - $run));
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
