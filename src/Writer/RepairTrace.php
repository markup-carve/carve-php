<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * Source positions of the text characters and inline nodes in a bare writer candidate.
 * The temporary markers are removed before the candidate is read back.
 *
 * @internal
 */
final class RepairTrace
{
    public ?CellPairFragments $fragments = null;

    /**
     * @var array<int, int> Each punctuation character as `owner()` reads it: its text node and offset in one integer.
     */
    private array $text = [];

    /**
     * @var array<int, string>
     */
    private array $textNodes = [];

    /**
     * @var array<int, string> The path of each inline node, as `packPath()` writes it.
     */
    private array $nodePaths = [];

    /**
     * @var array<int, string>
     */
    private array $nodeTypes = [];

    /**
     * @var array<string, int>
     */
    private array $compactTypeIds = [];

    /**
     * @var list<string>
     */
    private array $compactTypeNames = [];

    /**
     * @var array<string, string> `packPath()` of the paths an inline node still to be traced may extend, by path.
     */
    private array $packed = [];

    /**
     * @var array<string, array<string>> The paths in `$packed` made from each path's form, by that path.
     */
    private array $packedFrom = [];

    /**
     * @param array<string, array<int, true>> $escapes Text paths and byte offsets escaped by prior rounds.
     * @param bool $mark
     * @param string $marker A byte sequence absent from the unmarked candidate.
     * @param bool $punctuation Whether to trace punctuation owners.
     */
    public function __construct(
        private array $escapes = [],
        private bool $mark = true,
        private string $marker = '',
        private bool $punctuation = true,
    ) {
    }

    /**
     * @var array<string, array{int, int}> Paragraph line and byte column before any inline markup.
     */
    public array $paragraphStarts = [];

    public function recordFragments(State $state): void
    {
        if ($state->wrapPoints !== []) {
            $this->fragments = new CellPairFragments($state);
        }
    }

    /**
     * Adds an escape that every write of the rounds places, whatever the rounds asked for.
     */
    public function escapeAt(string $path, int $at): void
    {
        $this->escapes[$path][$at] = true;
        $this->repaired = true;
    }

    /**
     * Whether the write placed a backslash of C2-W-125 itself, as a glued backtick or a text prefix.
     */
    public bool $repaired = false;

    /**
     * @param string $value
     * @param string $path
     * @param int $next The code point written after the text, -1 at the end of its leaf.
     * @param int $from Where `$value` starts in the text node: a fragment of a continued cell starts later.
     * @param bool $inCell
     * @param array<int, mixed> $pairs The C2-W-146 pair escapes of the text, by offset in `$value`.
     * @param array<int, bool> $escaped Set to whether a backslash was written before each offset of `$value`.
     * @param bool $quoted A directly spelled fence title keeps backslashes before spaces.
     */
    public function bareText(
        string $value,
        string $path,
        int $next = -1,
        int $from = 0,
        bool $inCell = false,
        array $pairs = [],
        array &$escaped = [],
        bool $quoted = false,
    ): string {
        $out = '';
        $escaped = [];
        // Keep line endings after the final marker. The block writer decides whether a
        // terminal empty line is retained by looking at the last emitted byte.
        $bodyLength = strlen(rtrim($value, "\r\n"));
        if ($bodyLength === 0) {
            return $value;
        }
        $nodeId = count($this->textNodes);
        if ($this->mark) {
            $this->textNodes[] = $path;
            $out .= $this->marker . 's' . $nodeId . "\x02";
        }
        $quotes = null;
        for ($at = 0; $at < $bodyLength; $at++) {
            $char = $value[$at];
            // C2-W-098: in a cell every pipe takes a backslash; that is its spelling, not an escape of the rounds.
            $asked = isset($this->escapes[$path][$from + $at]) || ($inCell && $char === Shape::PIPE) || isset($pairs[$at]);
            if ($asked) {
                $out .= '\\';
                $escaped[$at] = true;
            }
            // C2-W-097: a literal backslash is written as two before ASCII punctuation, a space or a line end, also where
            // the next character is another node's; that is its spelling, not an escape of the rounds. An asked escape
            // of the backslash is that second backslash (carve-js `doubleLastBackslash`).
            if (
                $char === Atom::ESCAPE && !$asked && !$quoted && self::doubled($value, $at, $next, $inCell)
                && !($quotes ??= new QuotedBraceCursor())->contains($value, $at)
            ) {
                $out .= '\\';
                $escaped[$at] = true;
            }
            if ($this->mark && $this->punctuation && Text::isPunct($char)) {
                $id = count($this->text);
                $this->text[] = $nodeId << 32 | ($from + $at);
                $out .= $this->marker . 't' . $id . "\x02";
            }
            $out .= $char;
        }

        if ($this->mark) {
            $out .= $this->marker . 'f' . $nodeId . "\x02";
        }

        return $out . substr($value, $bodyLength);
    }

    /**
     * The offsets of `$value` where `bareText()` writes a backslash no round asked for.
     *
     * @return array<int, true>
     */
    public static function ownSpelling(string $value, int $next, bool $inCell): array
    {
        $own = [];
        $bodyLength = strlen(rtrim($value, "\r\n"));
        $marks = $inCell ? Atom::ESCAPE . Shape::PIPE : Atom::ESCAPE;
        for ($at = strcspn($value, $marks); $at < $bodyLength; $at += 1 + strcspn($value, $marks, $at + 1)) {
            if ($value[$at] === Shape::PIPE || self::doubled($value, $at, $next, $inCell)) {
                $own[$at] = true;
            }
        }

        return $own;
    }

    /**
     * Whether the literal backslash at `$at` is written as two (C2-W-097).
     */
    public static function doubled(string $value, int $at, int $next, bool $inCell): bool
    {
        // Trace markers stop before trailing CR and LF. A lone CR is still a neighbor (C2-B-010).
        $after = isset($value[$at + 1]) ? ord($value[$at + 1]) : $next;

        if ($after === 13 && isset($value[$at + 1])) {
            $following = isset($value[$at + 2]) ? ord($value[$at + 2]) : $next;

            return $following === 10 || ($following === -1 && !$inCell);
        }

        return $after === -1 || $after === 10 || $after === 32 || ($after >= 0 && $after < 0x80 && Text::isPunct(chr($after)));
    }

    public function inlineNode(string $source, string $path, string $type): string
    {
        // A marker after a terminal break hides its newline from the block writer.
        // Breaks have no paired boundary to probe, so they need no node span.
        if (!$this->mark || $type === 'soft_break' || $type === 'hard_break') {
            return $source;
        }
        if (!$this->punctuation) {
            $id = $this->compactTypeIds[$type] ?? null;
            if ($id === null) {
                $id = count($this->compactTypeNames);
                $this->compactTypeIds[$type] = $id;
                $this->compactTypeNames[] = $type;
            }

            return $this->marker . 'n' . $id . "\x02" . $source;
        }
        $id = count($this->nodePaths);
        $this->nodePaths[] = $this->packedPath($path);
        // Nodes are traced inside out, so no later node extends the paths below this one.
        foreach ($this->packedFrom[$path] ?? [] as $below) {
            unset($this->packed[$below], $this->packedFrom[$below]);
        }
        unset($this->packedFrom[$path]);
        $this->nodeTypes[] = $type;

        return $this->marker . 'n' . $id . "\x02" . $source . $this->marker . 'e' . $id . "\x02";
    }

    /**
     * The marked text with the backslashes `$respelled` adds to or drops from its decoded `$source`, its markers kept;
     * null where the two differ in more than backslashes. An added backslash stands before the marker of the character
     * it escapes, as `bareText()` writes one.
     */
    public function respelled(string $marked, string $source, string $respelled): ?string
    {
        if ($this->marker === '') {
            return $respelled;
        }
        $out = '';
        $pending = '';
        $length = strlen($marked);
        $j = 0;
        $k = 0;
        for ($at = 0; $at < $length;) {
            if (substr_compare($marked, $this->marker, $at, strlen($this->marker)) === 0) {
                $token = $this->markerAt($marked, $at);
                if ($token === null) {
                    return null;
                }
                if ($token[strlen($this->marker)] === 't') {
                    $pending .= $token;
                } else {
                    $out .= $token;
                }
                $at += strlen($token);

                continue;
            }
            $step = ($marked[$at] ?? '') === ($source[$j] ?? '')
                ? self::step($marked[$at], $respelled[$k] ?? '', $pending)
                : null;
            if ($step === null) {
                return null;
            }
            [$append, $taken, $written, $pending] = $step;
            $out .= $append;
            $at += $taken;
            $j += $taken;
            $k += $written;
        }
        $rest = substr($respelled, $k);

        return self::settled($source, $j, $pending, $rest) ? $out . $rest : null;
    }

    /**
     * One step of `respelled()` on the source character `$char` against the respelled byte `$next`: keep it behind the
     * pending text markers, add a backslash before it, or drop it (a backslash, only where no text marker waits).
     *
     * @return array{string, int, int, string}|null What to append, source and respelled bytes used, the pending markers.
     */
    private static function step(string $char, string $next, string $pending): ?array
    {
        if ($char === $next) {
            return [$pending . $char, 1, 1, ''];
        }
        if ($next === Atom::ESCAPE) {
            return ['\\', 0, 1, $pending];
        }

        return $char === Atom::ESCAPE && $pending === '' ? ['', 1, 0, ''] : null;
    }

    /**
     * Whether the walk of `respelled()` used up its source and left only added backslashes behind.
     */
    private static function settled(string $source, int $j, string $pending, string $rest): bool
    {
        return $j === strlen($source) && $pending === '' && trim($rest, Atom::ESCAPE) === '';
    }

    /**
     * The whole marker that starts at `$at`, its closing byte included; null where it does not close.
     */
    private function markerAt(string $marked, int $at): ?string
    {
        $close = strpos($marked, "\x02", $at + strlen($this->marker));

        return $close === false || $close === $at + strlen($this->marker) ? null : substr($marked, $at, $close + 1 - $at);
    }

    /**
     * The `source` of `decode()` alone, without the positions of its markers.
     */
    public function source(string $marked): string
    {
        if ($this->marker === '' || !str_contains($marked, $this->marker)) {
            return $marked;
        }

        return preg_replace('/' . preg_quote($this->marker, '/') . '[tnesf][0-9]+\x02/', '', $marked) ?? $this->decode($marked)['source'];
    }

    /**
     * Whether the source of the marked text starts with a caret; the text behind the first character is not read.
     */
    public function startsWithCaret(string $marked): bool
    {
        $at = 0;
        $width = strlen($this->marker);
        while ($width > 0 && substr_compare($marked, $this->marker, $at, $width) === 0) {
            $token = $this->markerAt($marked, $at);
            if ($token === null) {
                break;
            }
            $at += strlen($token);
        }

        return ($marked[$at] ?? '') === Atom::CARET;
    }

    /**
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>,
     *     compactNodes: string,
     *     nodeTypes: list<string>
     * }
     */
    public function decode(string $marked): array
    {
        $source = '';
        $text = [];
        $nodes = [];
        $ranges = [];
        $compactNodes = '';
        if ($this->marker === '') {
            return [
                'source' => $marked,
                'text' => $text,
                'paths' => [],
                'nodes' => $nodes,
                'ranges' => $ranges,
                'compactNodes' => '',
                'nodeTypes' => [],
            ];
        }
        $length = strlen($marked);
        for ($at = 0; $at < $length;) {
            $next = strpos($marked, $this->marker, $at);
            if ($next === false) {
                $source .= substr($marked, $at);

                break;
            }
            if ($next > $at) {
                $source .= substr($marked, $at, $next - $at);
                $at = $next;
            }
            $kindAt = $at + strlen($this->marker);
            $kind = $marked[$kindAt] ?? '';
            $close = strpos($marked, "\x02", $kindAt + 1);
            if ($close === false) {
                $source .= $marked[$at];
                $at++;

                continue;
            }
            $digits = substr($marked, $kindAt + 1, $close - $kindAt - 1);
            if ($digits === '' || strspn($digits, '0123456789') !== strlen($digits)) {
                $source .= $marked[$at];
                $at++;

                continue;
            }
            $id = (int)$digits;
            $place = strlen($source);
            if ($kind === 't' && isset($this->text[$id])) {
                $text[$place] = $this->text[$id];
            } elseif ($kind === 'n' && !$this->punctuation && isset($this->compactTypeNames[$id])) {
                $compactNodes .= pack('N3', $place >> 32, $place & 0xFFFFFFFF, $id);
            } elseif ($kind === 'n' && isset($this->nodePaths[$id])) {
                $nodes[$id] = [$this->nodePaths[$id], $this->nodeTypes[$id], $place, -1];
            } elseif ($kind === 'e' && isset($nodes[$id])) {
                $nodes[$id][3] = $place;
            } elseif ($kind === 's' && isset($this->textNodes[$id])) {
                // A text written in fragments, as a continued cell, starts at its first fragment.
                $ranges[$this->textNodes[$id]] ??= [$place, -1];
            } elseif ($kind === 'f' && isset($this->textNodes[$id], $ranges[$this->textNodes[$id]])) {
                $ranges[$this->textNodes[$id]][1] = $place;
            } else {
                $source .= $marked[$at];
                $at++;

                continue;
            }
            $at = $close + 1;
        }

        return [
            'source' => $source,
            'text' => $text,
            'paths' => $this->textNodes,
            'nodes' => $nodes,
            'ranges' => $ranges,
            'compactNodes' => $compactNodes,
            'nodeTypes' => $this->compactTypeNames,
        ];
    }

    /**
     * A node path in the form the candidate's `nodes` hold it: each `/children/` as one byte, as deep inline nesting
     * makes these paths long. One path maps to one form and back, so forms compare and key as the paths do.
     */
    public static function packPath(string $path): string
    {
        if (str_contains($path, "\x01") || str_starts_with($path, "\x02")) {
            return "\x02" . $path;
        }

        return str_replace('/children/', "\x01", $path);
    }

    /**
     * `packPath()` from the form of the parent, so a deep nest does not rewrite the whole path at every node.
     */
    private function packedPath(string $path): string
    {
        if (isset($this->packed[$path])) {
            return $this->packed[$path];
        }
        $cut = strrpos($path, '/children/');
        // A parent that ends in `/children` shares the slash with the last `/children/`, which `str_replace()` would
        // not match there.
        if (
            $cut === false || str_contains($path, "\x01") || str_starts_with($path, "\x02")
            || str_ends_with(substr($path, 0, $cut), '/children')
        ) {
            return $this->packed[$path] = self::packPath($path);
        }

        $parent = substr($path, 0, $cut);
        $this->packedFrom[$parent][] = $path;

        return $this->packed[$path] = $this->packedPath($parent) . "\x01" . substr($path, $cut + 10);
    }

    public static function unpackPath(string $packed): string
    {
        return str_starts_with($packed, "\x02") ? substr($packed, 1) : str_replace("\x01", '/children/', $packed);
    }

    /**
     * The text node path and the offset in its value of the punctuation character at a place of a candidate.
     *
     * @param array{text: array<int, int>, paths: array<int, string>} $candidate
     * @param int $place
     *
     * @return array{string, int}|null
     */
    public static function owner(array $candidate, int $place): ?array
    {
        $code = $candidate['text'][$place] ?? null;

        return $code === null ? null : [$candidate['paths'][$code >> 32], $code & 0xFFFFFFFF];
    }
}
