<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-124: a pair without content is one loss, wherever it stands and whatever empty nodes it holds (carve#8772).
 */
final class EmptyPairHosts8772Test extends TestCase
{
    /**
     * @param array<string, mixed> $block
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('shapes')]
    public function testReportsThePairAlone(array $block, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Opts::doc(['type' => 'document', 'astVersion' => '3.0', 'children' => [$block]]));

        self::assertSame($source, $written->source);
        self::assertSame(
            array_map(static fn (string $path): string => 'structure-unspellable /children/0' . $path, $losses),
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, list<string>}>
     */
    public static function shapes(): iterable
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $node = static fn (string $type, array ...$children): array => ['type' => $type, 'children' => $children];
        $quote = static fn (array ...$caption): array => $node('block_quote', $node('paragraph', $text('q')))
            + ['caption' => $node('caption', $node('paragraph', ...$caption))];
        $empty = $node('emphasis', $text(''));
        $nested = $node('strong', $empty);
        $inCaption = '/caption/children/0/children/0';

        yield 'CC-9147' => [$node('paragraph', $text('a'), $nested, $text('b')), "ab\n", ['/children/1']];
        yield 'CC-9148' => [
            $node('paragraph', $node('strong', $text('x'), $empty + ['lang' => 'fr'])), "*x*\n", ['/children/0/children/1'],
        ];

        yield 'small caps between empty pairs' => [
            $node('paragraph', $node('strong', $empty, $node('small_caps', $empty))), "\n", ['/children/0'],
        ];

        yield 'a caption with an empty text in a pair' => [$quote($empty), "> q\n", ['/caption', $inCaption]];
        yield 'a caption with a nested pair' => [$quote($nested), "> q\n", ['/caption', $inCaption]];
        yield 'a caption with a language at the pair' => [$quote($empty + ['lang' => 'fr']), "> q\n", ['/caption', $inCaption]];
        yield 'a caption with a pair in small caps' => [
            $quote($node('small_caps', $nested)), "> q\n", ['/caption', $inCaption, $inCaption . '/children/0'],
        ];

        $hosts = [
            'link' => [['href' => 'u'], '[](u)'],
            'span' => [['attrs' => ['classes' => ['k']]], '[]{.k}'],
            'inline_footnote' => [[], '^[]'],
        ];
        foreach ($hosts as $type => [$fields, $spelling]) {
            $host = static fn (array ...$children): array => $node('paragraph', $text('a'), $node($type, ...$children) + $fields);
            $source = "a$spelling\n";

            yield "$type around a pair without children" => [$host($node('strong')), $source, ['/children/1/children/0']];
            yield "$type around a nested pair" => [$host($node('strong', $node('strong'))), $source, ['/children/1/children/0']];
            yield "$type with an empty text before the pair" => [
                $host($text(''), $node('strong')), $source, ['/children/1', '/children/1/children/1'],
            ];

            yield "$type with an empty text between pairs" => [
                $host($node('strong'), $text(''), $node('strong')), $source,
                ['/children/1', '/children/1/children/0', '/children/1/children/2'],
            ];
        }

        // C2-I-089: a note in a note does not read back, which is a loss beside that of the pair.
        foreach (['no children' => $node('strong'), 'an empty text' => $node('strong', $text(''))] as $what => $pair) {
            yield "a note in a note around a pair with $what" => [
                $node('paragraph', $text('a'), $node('inline_footnote', $node('inline_footnote', $pair))),
                "a^[^[]]\n",
                ['/children/1/children/0', '/children/1/children/0/children/0'],
            ];

            foreach (['collapsed', 'shortcut'] as $form) {
                $reference = ['key' => 'k', 'namespace' => 'link', 'refForm' => $form, 'href' => '/u'];

                yield "a $form reference around a pair with $what" => [
                    $node('paragraph', $text('a'), $node('link', $pair) + $reference),
                    "a\n",
                    ['/children/1', '/children/1/children/0'],
                ];
            }
        }
    }
}
