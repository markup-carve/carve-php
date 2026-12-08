<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Node;

/**
 * The exports on the engine tree with an option map, for the CLI and the public exporters.
 *
 * @internal
 */
final class Exports
{
    /**
     * @param string $target
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $tree
     * @param array<string, mixed> $options The export options, plus `roundtrip` for Markdown and `useColors` for ANSI.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public static function run(string $target, Node|array $tree, array $options): ExportResult
    {
        $roundtrip = false;
        $colors = true;
        if ($target === 'markdown') {
            $roundtrip = $options['roundtrip'] ?? false;
            if (!is_bool($roundtrip)) {
                throw new CarveOptionError('roundtrip', 'not a boolean');
            }
            unset($options['roundtrip']);
        }
        if ($target === 'ansi') {
            $colors = array_key_exists('useColors', $options) ? $options['useColors'] : true;
            if (!is_bool($colors)) {
                throw new CarveOptionError('useColors', 'not a boolean');
            }
            unset($options['useColors']);
        }
        $x = Exporter::start($target, $tree, $options);
        $output = $x->write(static fn (): string => $target === 'markdown'
            ? Markdown::export($x, $roundtrip)
            : Text::export($x, $target === 'ansi'));
        if (!$colors) {
            $output = (string)preg_replace('/\e\[[0-9;]*m/', '', $output);
        }

        return $x->finish($output, ($options['strictLosses'] ?? false) === true);
    }
}
