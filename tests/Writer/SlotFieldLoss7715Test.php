<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7715 (C2-W-117): a field loss in the slot of an extension without a source hides no other loss.
 */
final class SlotFieldLoss7715Test extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function slots(): array
    {
        $image = '{"type":"image","src":"u","alt":"a","longDescription":[{"type":"paragraph","children":[]}]}';

        return [
            'no field' => ['{"type":"paragraph","children":[{"type":"text","value":"q"}]}', []],
            'a long description' => [
                '{"type":"paragraph","children":[' . $image . ']}',
                ['field-unspellable /children/1/slots/body/0/children/0/longDescription'],
            ],
            'a direction' => [
                '{"type":"paragraph","dir":"rtl","children":[{"type":"text","value":"q"}]}',
                ['field-unspellable /children/1/slots/body/0/dir'],
            ],
        ];
    }

    /**
     * @param string $slot
     * @param list<string> $losses
     */
    #[DataProvider('slots')]
    public function testTheNestedNoteIsReportedBesideTheSlot(string $slot, array $losses): void
    {
        $tree = json_decode('{"type":"document","astVersion":"3.0",'
            . '"extensions":[{"name":"x.y","version":"1","required":false,"slots":["body"]}],"children":['
            . '{"type":"paragraph","children":[{"type":"text","value":"d "},{"type":"inline_footnote","children":['
            . '{"type":"inline_footnote","children":[{"type":"text","value":"b"}]}]}]},'
            . '{"type":"block_extension","name":"x.y","version":"1","children":[],'
            . '"fallback":[{"type":"paragraph","children":[{"type":"text","value":"f"}]}],'
            . '"slots":{"body":[' . $slot . ']}}]}', true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($tree);
        $result = Writer::writeWithDiagnostics($tree);

        self::assertSame("d ^[^[b]]\n\nf\n", $result->source);
        self::assertSame(
            ['structure-unspellable /children/0/children/1/children/0', 'structure-unspellable /children/1', ...$losses],
            array_map(static fn (Diagnostic $d): string => $d->code->value . ' ' . $d->path, $result->diagnostics),
        );
    }
}
