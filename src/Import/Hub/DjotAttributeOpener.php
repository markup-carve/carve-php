<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Block attribute runs read with the djot.js attribute state machine. A line whose run is still open opens a block
 * in djot.js, so it is no lazy continuation of a paragraph.
 *
 * @internal
 */
final class DjotAttributeOpener
{
    /**
     * @var string A run in the djot.js attribute grammar.
     */
    private const RUN = '\{(?:\s+|#[^\]\[~!@#$%^&*(){}`,.<>\\\\|=+\/?\s]*+(?=[\s}])|\.[\w:-]*+(?=[\s}])'
        . '|[\w:-]++=(?:[\w:-]++(?=[\s}])|"(?:[^"\\\\]|\\\\.)*+")|%[^%}]*+(?:%|(?=\})))*+\}';

    /**
     * @var string The bytes besides white space that end an id.
     */
    private const NOT_ID = '][~!@#$%^&*(){}`,.<>\\|=+/?';

    /**
     * @var string An id, outside quoted values and comments.
     */
    private const ID = '/(?:"(?:[^"\\\\]|\\\\.)*+"|\\\\.|%[^%}]*+%?)(*SKIP)(*FAIL)|(?<![^\s{%])#([^\]\[~!@#$%^&*(){}`,.<>\\\\|=+\/?'
        . DjotHtmlRenderer::JS_SPACE . ']++)(?=[\s}]|\z)/su';

    /**
     * The attributes with each `#id` the library refuses as `id="..."`: it reads ASCII ids only (carve-php#6592).
     */
    public static function spellIds(string $attributes): string
    {
        if (!str_contains($attributes, '#')) {
            return $attributes;
        }

        return preg_replace_callback(self::ID, static fn (array $match): string => preg_match('/\A[\w:-]+\z/', $match[1]) === 1
            ? $match[0]
            : 'id="' . str_replace('"', '\\"', $match[1]) . '"', $attributes) ?? $attributes;
    }

    /**
     * Where the run at `$at` ends when an id of it holds a quote, which the library reads as the start of a value.
     */
    public static function quotedIdEnd(string $text, int $at): ?int
    {
        return preg_match('/\G\{(?=(?:[^{}"%]|%[^%}]*+%|"(?:[^"\\\\]|\\\\.)*+")*?#[^\s{}"\']*["\'])/s', $text, offset: $at) === 1
            && preg_match('/\G' . self::RUN . '/s', $text, $run, 0, $at) === 1
            ? $at + strlen($run[0]) - 1 : null;
    }

    public function afterQuotedRun(string $text, int $at): ?int
    {
        if (preg_match('/\G' . self::RUN . '/s', $text, $run, 0, $at) !== 1 || !str_contains($run[0], '="')) {
            return null;
        }

        return $at + strlen($run[0]);
    }

    public static function opens(string $line): bool
    {
        if (!str_starts_with($line, '{') || str_starts_with(ltrim(substr($line, 1), " \t"), '%')) {
            return false;
        }

        return self::feed([$line]) === null;
    }

    /**
     * A percent sign inside an id refuses the whole attribute run in djot.js.
     */
    public function percentIdRunEnd(string $line): ?int
    {
        if (($line[0] ?? '') !== '{') {
            return null;
        }
        $state = 'scan';
        $length = strlen($line);
        for ($at = 1; $at < $length; $at++) {
            $char = $line[$at];
            if ($state === 'id' && $char === '%') {
                return $this->refusedRunEnd($line, $at);
            }
            $state = self::step($state, $char);
            if ($state === 'fail' || $state === 'done') {
                return null;
            }
        }

        return null;
    }

    private function refusedRunEnd(string $line, int $from): int
    {
        $quoted = false;
        $escaped = false;
        $length = strlen($line);
        for ($at = $from; $at < $length; $at++) {
            $char = $line[$at];
            if ($escaped) {
                $escaped = false;
            } elseif ($quoted && $char === '\\') {
                $escaped = true;
            } elseif ($char === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && $char === '}') {
                return $at + 1;
            }
        }

        return $length;
    }

    /**
     * Whether the run over these lines, later lines without their indentation, closes on the last character.
     *
     * @param array<string> $lines
     */
    public static function closes(array $lines): bool
    {
        return preg_match('/\A' . self::RUN . '\z/s', rtrim(implode("\n", $lines))) === 1;
    }

    /**
     * The byte offset of the closing brace, -1 on a failure, null while the run is open. djot.js feeds each line
     * ending too, which ends a class or id and fails a key without a value.
     *
     * @param array<string> $lines
     */
    private static function feed(array $lines): ?int
    {
        $text = implode("\n", array_map(static fn (string $line): string => rtrim($line, "\r\n"), $lines));
        if (!str_starts_with($text, '{')) {
            return -1;
        }
        $state = 'scan';
        $text .= "\n";
        $length = strlen($text);
        for ($pos = 1; $pos < $length; $pos++) {
            $state = self::step($state, $text[$pos]);
            if ($state === 'done') {
                return $pos;
            }
            if ($state === 'fail') {
                return -1;
            }
        }

        return null;
    }

    private static function step(string $state, string $c): string
    {
        return match ($state) {
            'scan' => self::scan($c),
            'comment' => self::comment($c),
            'id' => self::name($c, !str_contains(self::NOT_ID, $c) && !ctype_space($c), 'id'),
            'class' => self::name($c, self::isKey($c), 'class'),
            'key' => $c === '=' ? 'value' : self::key($c, 'key'),
            'value' => $c === '"' ? 'quoted' : self::key($c, 'bare'),
            'bare' => self::name($c, self::isKey($c), 'bare'),
            'quoted' => self::quoted($c),
            default => 'quoted',
        };
    }

    private static function scan(string $c): string
    {
        return match ($c) {
            ' ', "\t", "\n" => 'scan',
            '}' => 'done',
            '#' => 'id',
            '%' => 'comment',
            '.' => 'class',
            default => self::key($c, 'key'),
        };
    }

    private static function comment(string $c): string
    {
        return match ($c) {
            '%' => 'scan',
            '}' => 'done',
            default => 'comment',
        };
    }

    private static function quoted(string $c): string
    {
        return match ($c) {
            '"' => 'scan',
            '\\' => 'escaped',
            default => 'quoted',
        };
    }

    private static function key(string $c, string $state): string
    {
        return self::isKey($c) ? $state : 'fail';
    }

    private static function isKey(string $c): bool
    {
        return ctype_alnum($c) || $c === '_' || $c === ':' || $c === '-';
    }

    private static function name(string $c, bool $inName, string $state): string
    {
        if ($inName) {
            return $state;
        }
        if ($c === '}') {
            return 'done';
        }

        return $c === ' ' || $c === "\t" || $c === "\n" ? 'scan' : 'fail';
    }
}
