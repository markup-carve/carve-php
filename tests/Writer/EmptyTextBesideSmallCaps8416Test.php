<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-040, C2-W-069: an empty text beside the text of small caps is no loss, and the pair before it is braced.
 */
final class EmptyTextBesideSmallCaps8416Test extends TestCase
{
    /**
     * @return array<string, array{list<array<string, mixed>>, string, list<string>}>
     */
    public static function trees(): array
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $caps = static fn (array ...$children): array => ['type' => 'small_caps', 'children' => $children];
        $strong = ['type' => 'strong', 'children' => [$text('x')]];
        $emphasis = ['type' => 'emphasis', 'children' => [$text('x')]];
        $lost = 'structure-unspellable /children/0/children/';

        return [
            'strong' => [[$strong, $text(''), $caps($text('b'))], '{*x*}b', [$lost . '2']],
            'emphasis' => [[$emphasis, $text(''), $caps($text('b'))], '{/x/}b', [$lost . '2']],
            'nested small caps' => [
                [$strong, $text(''), $caps($caps($text('b')))],
                '{*x*}b',
                [$lost . '2', $lost . '2/children/0'],
            ],
            'behind the small caps' => [[$caps($text('b')), $text(''), $strong], 'b{*x*}', [$lost . '0']],
            'small caps with a pair first' => [
                [$text('a '), $caps($strong), $text(''), $text('b')],
                'a {*x*}b',
                [$lost . '1'],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @param string $expected
     * @param list<string> $losses
     */
    #[DataProvider('trees')]
    public function testKeepsThePair(array $children, string $expected, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => $children]],
        ], JSON_THROW_ON_ERROR)));

        self::assertSame($expected . "\n", $written->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }
}
