<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use Closure;
use MarkupCarve\Carve\Node;

/**
 * GFM's extended autolinks in literal text (the 0.1 writer rule PART 11 section 8i, carve#7068): the `:` of a bare
 * `http://`, `https://` or `ftp://`, the `.` of a bare `www.` and the `@` of a bare address would turn text into a link.
 * The decision reads the inline line as a whole, so a URL split across nodes is caught as well. Ported from carve-js
 * `src/export/markdown-autolinks.ts`; offsets are bytes, and every character tested is ASCII.
 *
 * @internal
 */
final class MarkdownAutolinks
{
    /**
     * The delimiter runs the writer spells as Markdown; their characters stand in the line between their text and the rest.
     *
     * @var array<string, true>
     */
    private const DELIMITED = ['emphasis' => true, 'strong' => true, 'strike' => true, 'delete' => true];

    /**
     * GFM links nothing in link text, so a link's text is one boundary of the line.
     *
     * @var array<string, true>
     */
    private const OPAQUE = ['link' => true, 'image' => true, 'autolink' => true];

    private string $view = '';

    /**
     * @var array<array{0: \MarkupCarve\Carve\Node, 1: int, 2: int}>
     */
    private array $spots = [];

    /**
     * @param \Closure(\MarkupCarve\Carve\Node): ?string $literal
     * @param \Closure(\MarkupCarve\Carve\Node): ?array<\MarkupCarve\Carve\Node> $flattened
     */
    private function __construct(private Closure $literal, private Closure $flattened)
    {
    }

    /**
     * Whether `$value` holds a `:`, `.` or `@` that could open an autolink, with plain substring tests on the hot path.
     *
     * @param string $value
     *
     * @return bool
     */
    public static function isCandidate(string $value): bool
    {
        return str_starts_with($value, '.') || str_contains($value, 'w.') || str_contains($value, '@')
            || (str_contains($value, ':') && preg_match('~:(?://|/?$)~D', $value) === 1);
    }

    /**
     * The byte positions of `$list`'s literal text that need an escape, by node. The line view keeps the literal text
     * and stands a boundary character in for every mark or element the writer spells, and for every node whose text
     * GFM never links (code, links and images).
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param \Closure(\MarkupCarve\Carve\Node): ?string $literal
     * @param \Closure(\MarkupCarve\Carve\Node): ?array<\MarkupCarve\Carve\Node> $flattened
     *
     * @return array<int, array<int, true>>|null Positions by the `spl_object_id` of their node.
     */
    public static function escapes(array $list, Closure $literal, Closure $flattened): ?array
    {
        $line = new self($literal, $flattened);
        if (!$line->hasCandidate($list)) {
            return null;
        }
        foreach ($list as $node) {
            $line->addInline($node);
        }
        $escapes = [];
        foreach ($line->spots as [$node, $local, $global]) {
            if (self::opensAutolink($line->view, $global)) {
                $escapes[spl_object_id($node)][$local] = true;
            }
        }

        return $escapes === [] ? null : $escapes;
    }

    /**
     * Whether any literal of `$list` could take part in a bare autolink, so plain prose skips the line view.
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     *
     * @return bool
     */
    private function hasCandidate(array $list): bool
    {
        foreach ($list as $node) {
            $value = $node->type === 'text' || $node->type === 'literal_inline'
                ? Exporter::str($node->f['value'] ?? '') : ($this->literal)($node);
            if ($value !== null ? self::isCandidate($value) : $this->hasCandidate(($this->flattened)($node) ?? $node->children ?? [])) {
                return true;
            }
        }

        return false;
    }

    private function addLiteral(Node $node, string $value): void
    {
        // A symbol keeps its colons: 0.1 wrote `:name:` as it stands.
        if ($node->type !== 'symbol' && self::isCandidate($value)) {
            preg_match_all('/[:.@]/', $value, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [, $at]) {
                $this->spots[] = [$node, $at, strlen($this->view) + $at];
            }
        }
        $this->view .= $value;
    }

    private function addInline(Node $node): void
    {
        $value = ($this->literal)($node);
        if ($value !== null) {
            $this->addLiteral($node, $value);

            return;
        }
        if ($node->type === 'soft_break' || $node->type === 'hard_break') {
            $this->view .= "\n";

            return;
        }
        if ($node->type === 'comment') {
            return;
        }
        $flat = ($this->flattened)($node);
        $children = isset(self::OPAQUE[$node->type]) ? null : $node->children;
        if ($flat !== null) {
            foreach ($flat as $child) {
                $this->addInline($child);
            }
        } elseif ($children === null) {
            $this->view .= '~';
        } else {
            $delimited = isset(self::DELIMITED[$node->type]);
            $this->view .= $delimited ? '*' : '<';
            foreach ($children as $child) {
                $this->addInline($child);
            }
            $this->view .= $delimited ? '*' : '>';
        }
    }

    private static function opensAutolink(string $line, int $offset): bool
    {
        return match ($line[$offset]) {
            ':' => self::opensSchemeAutolink($line, $offset),
            '.' => self::opensWwwAutolink($line, $offset),
            default => self::opensEmailAutolink($line, $offset),
        };
    }

    /**
     * U1: the `:` of `http://`, `https://` or `ftp://` not after an ASCII letter.
     *
     * @param string $line
     * @param int $offset
     *
     * @return bool
     */
    private static function opensSchemeAutolink(string $line, int $offset): bool
    {
        if (substr($line, $offset + 1, 2) !== '//') {
            return false;
        }
        $from = max(0, $offset - 5);
        if (preg_match('/(?:https?|ftp)$/iD', substr($line, $from, $offset - $from), $scheme) !== 1) {
            return false;
        }

        return !self::isAsciiLetter(self::byteAt($line, $offset - strlen($scheme[0]) - 1));
    }

    /**
     * U2: the `.` of `www.` not after an ASCII letter or digit.
     *
     * @param string $line
     * @param int $offset
     *
     * @return bool
     */
    private static function opensWwwAutolink(string $line, int $offset): bool
    {
        $from = max(0, $offset - 3);
        if (substr($line, $from, $offset - $from) !== 'www') {
            return false;
        }

        return !ctype_alnum(self::byteAt($line, $offset - 4));
    }

    /**
     * E1: a local part of `[A-Za-z0-9._+-]`, then labels of `[A-Za-z0-9_-]` joined by periods, at least one period, and
     * a last character that is neither `-` nor `_`. Walked character by character: the line can hold many addresses.
     *
     * @param string $line
     * @param int $offset
     *
     * @return bool
     */
    private static function opensEmailAutolink(string $line, int $offset): bool
    {
        $before = self::byteAt($line, $offset - 1);
        if ($before === '' || strspn($before, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._+-') !== 1) {
            return false;
        }
        $at = $offset + 1;
        $length = strlen($line);
        $periods = 0;
        while ($at < $length) {
            if (self::isDomainCharacter($line[$at])) {
                $at++;

                continue;
            }
            if ($line[$at] === '.' && $at > $offset + 1 && self::isDomainCharacter(self::byteAt($line, $at + 1))) {
                $periods++;
                $at++;

                continue;
            }

            break;
        }

        return $periods > 0 && $line[$at - 1] !== '_' && $line[$at - 1] !== '-';
    }

    private static function isDomainCharacter(string $ch): bool
    {
        return $ch !== '' && ($ch === '_' || $ch === '-' || ctype_alnum($ch));
    }

    private static function isAsciiLetter(string $ch): bool
    {
        return $ch !== '' && ctype_alpha($ch);
    }

    private static function byteAt(string $line, int $at): string
    {
        return $at >= 0 && $at < strlen($line) ? $line[$at] : '';
    }
}
