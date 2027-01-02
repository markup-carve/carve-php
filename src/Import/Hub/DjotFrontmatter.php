<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * A leading Djot site envelope is source metadata, outside the HTML bridge. It is masked to keep source offsets.
 *
 * @internal
 */
final class DjotFrontmatter
{
    /**
     * @var string
     */
    private const ENVELOPE = '/\A\x{FEFF}?---(?:[ \t]+yaml)?[ \t]*(?:\r\n?|\n)'
        . '(?:(?!---[ \t]*(?:[\r\n]|\z))[^\r\n]*+(?:\r\n?|\n))*+---[ \t]*(?:\r\n?|\n|\z)/iu';

    /**
     * @var string
     */
    private const YAML_KEY = '/^(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|[^\s\-\[{"\'#][^:\r\n]*):(?:[ \t]|$)/u';

    /**
     * @var string
     */
    private const YAML_COLLECTION = '/^(?:[-?](?:[ \t].*|$)|\{(?:.*:.*)?\}|\[.*\])(?:[ \t]*#.*)?$/u';

    /**
     * The input with a mapping-shaped envelope blanked out, and the envelope's value; null without one.
     *
     * @return array{body: string, value: string}|null
     */
    public static function split(string $input): ?array
    {
        if (!str_starts_with(ltrim($input, "\u{FEFF}"), '---') || preg_match(self::ENVELOPE, $input, $match) !== 1) {
            return null;
        }
        $envelope = $match[0];
        $lines = preg_split('/\r\n?|\n/', $envelope) ?: [];
        if (end($lines) === '') {
            array_pop($lines);
        }
        $opener = (string)array_shift($lines);
        array_pop($lines);
        if (preg_match('/---[ \t]+yaml[ \t]*$/i', $opener) !== 1 && !self::metadata($lines)) {
            return null;
        }

        return [
            'body' => preg_replace('/[^\r\n]/u', ' ', $envelope) . substr($input, strlen($envelope)),
            'value' => $lines === [] ? '' : implode("\n", $lines) . "\n",
        ];
    }

    /**
     * A bare `---` is also a thematic break; only a mapping, collection or comment-only body makes it metadata.
     *
     * @param array<string> $lines
     */
    private static function metadata(array $lines): bool
    {
        $comments = false;
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '') {
                continue;
            }
            if (str_starts_with($trimmed, '#')) {
                $comments = true;

                continue;
            }

            return preg_match(self::YAML_KEY, $trimmed) === 1 || preg_match(self::YAML_COLLECTION, $trimmed) === 1;
        }

        return $comments;
    }
}
