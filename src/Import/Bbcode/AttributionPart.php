<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * One part of a quote attribution: a `key=value` field, a quoted text or a bare word.
 *
 * @internal
 */
final class AttributionPart
{
    /**
     * @var string
     */
    private const KEY = '/\G[A-Za-z_][A-Za-z0-9_-]*=/';

    /**
     * ASCII whitespace only, so every engine splits an attribution at the same places.
     *
     * @var string
     */
    private const SPACE = " \t\n\r\f";

    /**
     * @param string|null $key The field name, null for a text.
     * @param string $text The field value or the text.
     * @param bool $quoted
     * @param int $index The position among the parts.
     */
    public function __construct(
        public readonly ?string $key,
        public readonly string $text,
        public readonly bool $quoted,
        public readonly int $index,
    ) {
    }

    /**
     * @return array<int, self>
     */
    public static function split(string $text): array
    {
        $parts = [];
        $length = strlen($text);
        for ($at = 0; $at < $length;) {
            if (str_contains(self::SPACE, $text[$at])) {
                $at++;

                continue;
            }
            [$parts[], $at] = self::at($text, $at, count($parts));
        }

        return $parts;
    }

    /**
     * @return array{self, int}
     */
    private static function at(string $text, int $at, int $index): array
    {
        if (preg_match(self::KEY, $text, $key, 0, $at) === 1) {
            $from = $at + strlen($key[0]);
            $close = self::quotedEnd($text, $from);
            if ($close === null) {
                $to = $from + strcspn($text, self::SPACE, $from);

                return [new self(substr($key[0], 0, -1), substr($text, $from, $to - $from), false, $index), $to];
            }

            return [new self(substr($key[0], 0, -1), substr($text, $from + 1, $close - $from - 1), false, $index), $close + 1];
        }
        $close = self::quotedEnd($text, $at);
        if ($close !== null) {
            return [new self(null, substr($text, $at + 1, $close - $at - 1), true, $index), $close + 1];
        }
        $to = $at + strcspn($text, self::SPACE, $at);

        return [new self(null, substr($text, $at, $to - $at), false, $index), $to];
    }

    private static function quotedEnd(string $text, int $from): ?int
    {
        $quote = $text[$from] ?? '';
        if ($quote !== '"' && $quote !== "'") {
            return null;
        }
        $close = strpos($text, $quote, $from + 1);

        return $close === false ? null : $close;
    }
}
