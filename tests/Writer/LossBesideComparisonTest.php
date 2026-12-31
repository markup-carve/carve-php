<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\UnusedExtensionList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a loss in one place leaves the source and the reports of every other place as they are.
 */
final class LossBesideComparisonTest extends TestCase
{
    /**
     * @var string
     */
    private const EMPTIED = '{"type":"paragraph","children":[{"type":"strong","children":[]}]}';

    /**
     * @var string A block extension without a source, whose fallback is written, with a filled slot.
     */
    private const SLOTTED = '{"type":"block_extension","name":"x.y","version":"1","children":[],"fallback":['
        . '{"type":"paragraph","children":[{"type":"text","value":"f"}]}],"slots":{"body":['
        . '{"type":"paragraph","children":[{"type":"text","value":"s"}]}]}}';

    /**
     * C2-I-026: the characters on both sides of a comment decide the form of the pair.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function pairs(): array
    {
        return [
            'letter before' => ['D', 'strong', '', 'D{% x %}{*b*}'],
            'letter before an emphasis' => ['D', 'emphasis', '', 'D{% x %}{/b/}'],
            'letter behind' => ['', 'strong', 'D', '{*b*}{% x %}D'],
            'letters on both sides' => ['é', 'strong', 'é', 'é{% x %}{*b*}{% x %}é'],
            'blank before' => ['D ', 'strong', '', 'D {% x %}*b*'],
            'mark before' => ['*', 'strong', '', '*{% x %}*b*'],
        ];
    }

    #[DataProvider('pairs')]
    public function testAPairBesideAComment(string $before, string $type, string $behind, string $line): void
    {
        $comment = '{"type":"comment","form":"braced","value":"x"}';
        $children = [];
        if ($before !== '') {
            array_push($children, self::text($before), $comment);
        }
        $children[] = sprintf('{"type":"%s","children":[%s]}', $type, self::text('b'));
        if ($behind !== '') {
            array_push($children, $comment, self::text($behind));
        }
        $paragraph = '{"type":"paragraph","children":[' . implode(',', $children) . ']}';

        self::assertWrites($paragraph, $line . "\n", []);
        self::assertWrites(self::EMPTIED . ',' . $paragraph, "\n\n\n" . $line . "\n", ['/children/0/children/0']);
        self::assertWrites($paragraph . ',' . self::SLOTTED, $line . "\n\nf\n", ['/children/1']);
    }

    public function testALossBesideAnExtensionWithSlots(): void
    {
        $note = '{"type":"paragraph","children":[{"type":"inline_footnote","children":[' . self::text('a')
            . ',{"type":"inline_footnote","children":[' . self::text('b') . ']}]}]}';

        self::assertWrites($note . ',' . self::SLOTTED, "^[a^[b]]\n\nf\n", ['/children/0/children/0/children/1', '/children/1']);
    }

    public function testTheFieldsOfASlotAreReported(): void
    {
        $slot = '{"type":"paragraph","children":[{"type":"image","src":"u","alt":"a","longDescription":['
            . '{"type":"paragraph","children":[' . self::text('l') . ']}]}]}';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(self::document(
            str_replace('{"type":"paragraph","children":[' . self::text('s') . ']}', $slot, self::SLOTTED),
        )));

        self::assertSame(
            ['/children/0', '/children/0/slots/body/0/children/0/longDescription'],
            array_map(static fn (Diagnostic $entry): string => $entry->path, $written->diagnostics),
        );
    }

    public function testAnExtensionInsideAnotherAndAlone(): void
    {
        $options = Opts::of(['extensions' => ['carve.spoiler', 'carve.wiki']]);
        $lines = ['*:spoiler[:wiki[*b*]]*', ':wiki[*b*]', '^[a^[b]]'];
        foreach ([$lines, [$lines[1], $lines[0], $lines[2]]] as $order) {
            $json = Carve::encodeTree(Carve::parse(implode("\n\n", [$order[0], $order[1], 'n']), $options));
            $note = '{"type":"inline_footnote","children":[' . self::text('a')
                . ',{"type":"inline_footnote","children":[' . self::text('b') . ']}]}';
            $tree = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $tree['children'][2]['children'] = [json_decode($note, true, 512, JSON_THROW_ON_ERROR)];
            $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

            self::assertSame(implode("\n\n", $order) . "\n", $written->source);
            self::assertSame(
                ['/children/2/children/0/children/1'],
                array_map(static fn (Diagnostic $entry): string => $entry->path, $written->diagnostics),
            );
        }
    }

    private static function document(string $children): string
    {
        return '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.y","version":"1","required":false,"slots":["body"]}],'
            . '"children":[' . $children . ']}';
    }

    private static function text(string $value): string
    {
        return '{"type":"text","value":"' . $value . '"}';
    }

    /**
     * @param string $children The JSON of the blocks of the document.
     * @param string $source
     * @param list<string> $lost The path of each `structure-unspellable`.
     */
    private static function assertWrites(string $children, string $source, array $lost): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(self::document($children)));

        self::assertSame($source, $written->source);
        self::assertSame(
            [
                ...UnusedExtensionList::losses($children, 'field-unspellable /extensions'),
                ...array_map(static fn (string $path): string => 'structure-unspellable ' . $path, $lost),
            ],
            array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }
}
