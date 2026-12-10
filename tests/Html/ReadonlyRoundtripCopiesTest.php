<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-215 with C2-N-092: under `roundtrip` the copies of a definition that holds a note mark carry the carriers of
 * their uses on the readonly path, as the engine's expansion pass leaves them.
 */
final class ReadonlyRoundtripCopiesTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function copies(): array
    {
        $notes = "\n\n[^n]: Note\n\n[^m]: Other\n";
        $twice = "{\$s}: [^n]\n\n{{ \$s }} and {{ \$s }}." . $notes;

        return [
            'CC-2371' => [$twice, 'source'],
            'CC-2371 parsed' => [$twice, 'parsed'],
            'CC-2371 decoded' => [$twice, 'decoded'],
            'mark moved out of a link' => ["{\$s}: a [^n] b\n\nSee [x {{ \$s }}](/u) and {{ \$s }}." . $notes, 'source'],
            'single element' => ["{\$s}: *x [^n]*\n\n{{ \$s }} and {{ \$s }}." . $notes, 'source'],
            'block use' => ["{\$s}: a [^n]\n\n{{ \$s }}\n\nThen {{ \$s }}." . $notes, 'source'],
            'use inside a copy' => ["{\$s}: p {{ \$q }} [^n]\n\n{\$q}: *q [^m]*\n\n{{ \$s }} and {{ \$s }}." . $notes, 'source'],
            'definition with attributes' => ["{\$s .c}: [^n] y\n\n- {{ \$s }}\n- {{ \$s }}" . $notes, 'decoded'],
        ];
    }

    #[DataProvider('copies')]
    public function testCopiesCarryTheirCarriers(string $source, string $form): void
    {
        $options = new Options(roundtrip: true);
        $input = match ($form) {
            'source' => $source,
            'parsed' => Carve::parse($source),
            default => Carve::decodeTree(Carve::encodeTree(Carve::parse($source))),
        };
        $html = new ReadonlyHtml();
        $readonly = is_string($input) ? $html->ofSource($input, $options, true) : $html->result($input, $options);
        self::assertNotNull($readonly);
        $engine = Engine::renderWithDiagnostics(is_string($input) ? $input : TypedSources::input($input), $options);
        self::assertSame($engine->html, $readonly->html);
        self::assertStringContainsString('data-carve-snippet="2:', $readonly->html);
    }
}
