<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-175, C2-W-006, C2-W-117: the content of small caps is written as it is without them, and only they are lost.
 */
final class SmallCapsContent8612Test extends TestCase
{
    /**
     * @return array<string, array{list<array<string, mixed>>, string, list<string>}>
     */
    public static function trees(): array
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $caps = static fn (array ...$children): array => ['type' => 'small_caps', 'children' => $children];
        $break = ['type' => 'soft_break'];
        $lost = 'structure-unspellable /children/0/children/';
        $value = 'field-unspellable /children/0/children/';

        return [
            'strong' => [[$caps($text('*b*'))], '\\*b*', [$lost . '0']],
            'extension' => [[$text('a '), $caps($text(':wiki[x]'))], 'a \\:wiki[x]', [$lost . '1']],
            'extension behind a mark' => [[$text('q#'), $caps($text(':wiki[x]')), $text('z')], 'q#\\:wiki[x]z', [$lost . '1']],
            'nested' => [[$caps($caps($text('*b*')))], '\\*b*', [$lost . '0', $lost . '0/children/0']],
            'heading' => [[$caps($text('# h'))], '\\# h', [$lost . '0']],
            'code run' => [[$caps($text('`')), $text('a`')], '\\`a\\`', [$lost . '0']],
            'in a link' => [
                [['type' => 'link', 'href' => '/u', 'children' => [$caps($text('*b*'))]]],
                '[\\*b*](/u)',
                [$lost . '0/children/0'],
            ],
            // carve#8416: an empty text beside other text is no loss.
            'empty text behind a strong' => [
                [['type' => 'strong', 'children' => [$text('x')]], $text(''), $caps($text('b'))],
                '{*x*}b',
                [$lost . '2'],
            ],
            'empty text behind an emphasis' => [
                [['type' => 'emphasis', 'children' => [$text('x')]], $text(''), $caps($text('b'))],
                '{/x/}b',
                [$lost . '2'],
            ],
            'blank at the end' => [[$text('a'), $caps($text('*b* '))], 'a*b*', [$lost . '1', $value . '1/children/0/value']],
            'blank before a break behind it' => [
                [$caps($text('*b* ')), $break, $text('x')],
                "\\*b*\nx",
                [$lost . '0', $value . '0/children/0/value'],
            ],
            'blank before a break in it' => [[$text('a '), $caps($break), $text('b')], "a \nb", [$value . '0/value', $lost . '1']],
            'only a blank' => [[$caps($text(' '))], '', [$lost . '0', $value . '0/children/0/value']],
            'only a break' => [[$caps($break)], '', [$lost . '0']],
        ];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @param string $expected
     * @param list<string> $losses
     */
    #[DataProvider('trees')]
    public function testWritesTheContentAsWithoutSmallCaps(array $children, string $expected, array $losses): void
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
