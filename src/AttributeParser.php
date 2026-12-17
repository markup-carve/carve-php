<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Generated\Tables;

/**
 * Reads one attribute block `{...}` (C2-I-028 to C2-I-034, attribute-block.json).
 *
 * @internal
 */
final class AttributeParser
{
    /**
     * A read that failed.
     *
     * @var int
     */
    public const FAILED = -1;

    /**
     * A read that failed only because the input ended, so a longer input could still hold a block.
     *
     * @var int
     */
    public const RAN_OUT = -2;

    /**
     * Reads a block whose `{` stands at `$pos`. Returns the offset after `}`, `FAILED` or `RAN_OUT`.
     *
     * @param string $s
     * @param int $pos
     * @param int $limit Exclusive end of the line.
     * @param \MarkupCarve\Carve\Attrs $into
     * @param bool $allowEmpty False fails a block that holds no part (C2-I-040).
     * @param \MarkupCarve\Carve\AttributeMemo|null $memo
     *
     * @return int
     */
    public static function read(
        string $s,
        int $pos,
        int $limit,
        Attrs $into,
        bool $allowEmpty = true,
        ?AttributeMemo $memo = null,
    ): int {
        $i = $pos + 1;
        $parts = 0;
        $staged = new Attrs();
        $index = new AttributeKeyIndex();
        while (true) {
            $i += strspn($s, ' ', $i, max(0, $limit - $i));
            if ($i >= $limit) {
                $result = self::RAN_OUT;

                break;
            }
            if ($s[$i] === '}') {
                $result = $parts === 0 && !$allowEmpty ? self::FAILED : $i + 1;

                break;
            }
            if ($parts > 0 && $s[$i - 1] !== ' ') {
                $result = self::FAILED;

                break;
            }
            $i = self::part($s, $i, $limit, $staged, $memo, $index);
            if ($i < 0) {
                $result = $i;

                break;
            }
            $parts++;
        }
        if ($memo !== null && $memo->needsReplay($result, $limit)) {
            // Discard each part immediately. Collecting replayed keys would repeat duplicate checks.
            $memo->replay($s, fn (int $at): int => self::part($s, $at, $limit, new Attrs(), $memo));
        }
        if ($result > 0) {
            $into->merge($staged);
        }

        return $result;
    }

    /**
     * @param string $s
     * @param int $i
     * @param int $limit
     * @param \MarkupCarve\Carve\Attrs $a
     * @param \MarkupCarve\Carve\AttributeMemo|null $memo
     * @param \MarkupCarve\Carve\AttributeKeyIndex|null $index
     *
     * @return int
     */
    private static function part(
        string $s,
        int $i,
        int $limit,
        Attrs $a,
        ?AttributeMemo $memo,
        ?AttributeKeyIndex $index = null,
    ): int {
        $c = $s[$i];
        if ($c === '#' || $c === '.') {
            $n = strspn($s, Tables::ATTR_NAME_CHARS, $i + 1, $limit - $i - 1);
            if ($n === 0) {
                return $i + 1 >= $limit ? self::RAN_OUT : self::FAILED;
            }
            $name = substr($s, $i + 1, $n);
            if ($c === '#') {
                $a->id = $name;
                $a->idRange = [$i, $i + 1 + $n];
            } else {
                $a->classes[] = $name;
            }

            return $i + 1 + $n;
        }
        if ($c === ':') {
            return self::language($s, $i + 1, $limit, $a);
        }
        if (strspn($c, Tables::ATTR_KEY_FIRST) === 0) {
            return self::FAILED;
        }
        $n = 1 + strspn($s, Tables::ATTR_KEY_REST, $i + 1, $limit - $i - 1);
        $key = substr($s, $i, $n);
        $j = $i + $n;
        if ($j < $limit && $s[$j] === '=') {
            $value = '';
            $j = self::value($s, $j + 1, $limit, $value, $memo);
            if ($j < 0) {
                return $j;
            }
            self::key($a, $key, $value, $index);
            if (strtolower($key) === 'id') {
                $a->idRange = [$i, $j];
            }

            return $j;
        }
        // C2-I-031: a bare key does not start with `_`.
        if ($c === '_') {
            return $j >= $limit ? self::RAN_OUT : self::FAILED;
        }
        self::key($a, $key, '', $index);

        return $j;
    }

    /**
     * C2-I-030: a language tag is empty or runs of letters and digits joined by single hyphens.
     *
     * @param string $s
     * @param int $i
     * @param int $limit
     * @param \MarkupCarve\Carve\Attrs $a
     *
     * @return int
     */
    private static function language(string $s, int $i, int $limit, Attrs $a): int
    {
        $start = $i;
        while (true) {
            $n = strspn($s, Tables::ATTR_LANGUAGE_TAG_CHARS, $i, $limit - $i);
            if ($n === 0) {
                if ($i !== $start) {
                    return $i >= $limit ? self::RAN_OUT : self::FAILED;
                }

                break;
            }
            $i += $n;
            if ($i < $limit && $s[$i] === '-') {
                $i++;

                continue;
            }

            break;
        }
        $a->lang = substr($s, $start, $i - $start);

        return $i;
    }

    /**
     * @param string $s
     * @param int $i
     * @param int $limit
     * @param string $value
     * @param \MarkupCarve\Carve\AttributeMemo|null $memo
     *
     * @return int
     */
    private static function value(string $s, int $i, int $limit, string &$value, ?AttributeMemo $memo): int
    {
        if ($i >= $limit) {
            return self::RAN_OUT;
        }
        $q = $s[$i];
        if ($q === '"' || $q === "'") {
            return self::quoted($s, $i, $limit, $value);
        }
        $failure = $memo?->failure($i, $limit);
        if ($failure !== null) {
            return $failure;
        }
        $n = strcspn($s, Tables::ATTR_UNQUOTED_VALUE_EXCLUDED, $i, $limit - $i);
        if ($n === 0) {
            return self::FAILED;
        }
        $value = substr($s, $i, $n);
        $memo?->unquoted($value, $i);

        return $i + $n;
    }

    /**
     * C2-I-033: a backslash before ASCII punctuation is dropped, before anything else it stays. Returns the offset
     * after the closing quote, or `RAN_OUT` when the input ends inside the value.
     *
     * @param string $s
     * @param int $i
     * @param int $limit
     * @param string $value
     *
     * @return int
     */
    public static function quoted(string $s, int $i, int $limit, string &$value): int
    {
        $q = $s[$i];
        $i++;
        $out = '';
        while ($i < $limit) {
            $n = strcspn($s, $q . '\\', $i, $limit - $i);
            $out .= substr($s, $i, $n);
            $i += $n;
            if ($i >= $limit) {
                return self::RAN_OUT;
            }
            if ($s[$i] === $q) {
                $value = $out;

                return $i + 1;
            }
            if ($i + 1 < $limit && ctype_punct($s[$i + 1])) {
                $out .= $s[$i + 1];
                $i += 2;

                continue;
            }
            $out .= '\\';
            $i++;
        }

        return self::RAN_OUT;
    }

    /**
     * C2-I-042: `id` and `class` keys fold in, a class value splits at spaces and tabs.
     *
     * @param \MarkupCarve\Carve\Attrs $a
     * @param string $key
     * @param string $value
     * @param \MarkupCarve\Carve\AttributeKeyIndex|null $index
     *
     * @return void
     */
    private static function key(Attrs $a, string $key, string $value, ?AttributeKeyIndex $index): void
    {
        $lower = strtolower($key);
        if ($lower === 'id') {
            $a->id = $value;

            return;
        }
        if ($lower === 'class') {
            // C2-I-042: one character class, linear; class values are short, not a hot path.
            foreach (preg_split('/[ \t]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
                $a->classes[] = $class;
            }

            return;
        }
        $a->setKey($key, $value, $index);
    }

    /**
     * Reads a glued run of blocks at `$pos`. Returns the end offset, or the result of the first read when it fails.
     *
     * @param string $s
     * @param int $pos
     * @param int $limit
     * @param \MarkupCarve\Carve\Attrs $into
     * @param bool $allowEmpty C2-I-040: `{}` counts in the run behind a bracket pair.
     * @param \MarkupCarve\Carve\AttributeMemo|null $memo
     *
     * @return int
     */
    public static function readRun(
        string $s,
        int $pos,
        int $limit,
        Attrs $into,
        bool $allowEmpty = false,
        ?AttributeMemo $memo = null,
    ): int {
        $end = self::FAILED;
        $index = new AttributeKeyIndex();
        while ($pos < $limit && $s[$pos] === '{') {
            $probe = new Attrs();
            $next = self::read($s, $pos, $limit, $probe, $allowEmpty, $memo);
            if ($next < 0) {
                return $end === self::FAILED ? $next : $end;
            }
            $into->merge($probe, $index);
            $end = $next;
            $pos = $next;
        }

        return $end;
    }
}
