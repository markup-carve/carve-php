<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\UnusedExtensionList;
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
        $wiki = [
            'type' => 'inline_extension',
            'name' => 'carve.wiki',
            'version' => '1',
            'props' => ['target' => 'a'],
            'children' => [],
            'fallback' => [$text('different')],
            'source' => ['form' => 'inline', 'name' => 'wiki', 'body' => 'a'],
        ];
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
            'blank at the end' => [[$text('a'), $caps($text('*b* '))], 'a*b*', [$lost . '1']],
            'blank before a break behind it' => [
                [$caps($text('*b* ')), $break, $text('x')],
                "\\*b*\nx",
                [$lost . '0'],
            ],
            'blank before a break in it' => [[$text('a '), $caps($break), $text('b')], "a\nb", [$lost . '1']],
            'blank kept by a link' => [
                [['type' => 'link', 'href' => '/u', 'children' => [$caps($text('a '))]]],
                '[a ](/u)',
                [$lost . '0/children/0'],
            ],
            'blank kept by a hard break' => [
                [$caps($text('a ')), ['type' => 'hard_break'], $text('b')],
                "a \\\nb",
                [$lost . '0'],
            ],
            'two blank texts at the end' => [
                [$caps($text('a '), $text(' '))],
                'a',
                [$lost . '0'],
            ],
            'source behind a comment' => [
                [$text('AD'), ['type' => 'comment', 'form' => 'braced', 'value' => 'x'], $caps($wiki)],
                'AD{% x %}different',
                [$lost . '2', $lost . '2/children/0'],
            ],
            'source behind a letter, nested' => [
                [$text('AD'), $caps($caps($wiki))],
                'ADdifferent',
                [$lost . '1', $lost . '1/children/0', $lost . '1/children/0/children/0'],
            ],
            'only a blank' => [[$caps($text(' '))], '', [$lost . '0', $value . '0/children/0/value']],
            'only a blank beside an empty strong' => [
                [['type' => 'strong', 'children' => []], $caps($text(' '))],
                '',
                [$lost . '0', $lost . '1', $value . '1/children/0/value'],
            ],
            'CR inside a line' => [[$text('a\\'), $text("\r"), $text('b')], "a\\\rb", []],
            'CR at a line end' => [
                [$text('a\\'), $text("\r"), $break, $text('b')],
                "a\\\\\r\nb",
                [$value . '1/value'],
            ],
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
            'extensions' => [['name' => 'carve.wiki', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => [['type' => 'paragraph', 'children' => $children]],
        ], JSON_THROW_ON_ERROR)));

        self::assertSame($expected . "\n", $written->source);
        $list = UnusedExtensionList::losses((string)json_encode($children), 'field-unspellable /extensions', 'carve.wiki');
        self::assertSame([...$list, ...$losses], array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }
}
