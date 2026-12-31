<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Block attribute runs read with the djot.js attribute state machine.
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
     * Whether the run over these lines, later lines without their indentation, closes on the last character.
     *
     * @param array<string> $lines
     */
    public static function closes(array $lines): bool
    {
        return preg_match('/\A' . self::RUN . '\z/s', rtrim(implode("\n", $lines))) === 1;
    }

    /**
     * Feeds the state machine to its end, its failure or the end of the text.
     *
     * @return array{string, int} The state and the offset it was reached at.
     */
    public static function advance(string $state, string $text, int $at): array
    {
        $length = strlen($text);
        for (; $at < $length; $at++) {
            $space = $state === 'id' && $text[$at] > "\x7F" ? DjotAttributeGroup::spaceWidth($text, $at) : 0;
            if ($space > 0) {
                $state = 'scan';
                $at += $space - 1;

                continue;
            }
            $state = self::step($state, $text[$at]);
            if ($state === 'done' || $state === 'fail') {
                break;
            }
        }

        return [$state, $at];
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
