<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-023, C2-A-122: a namespaced extension with a core source is written, also beside one whose source does not read
 * back. C2-W-134: the loss report is a list.
 */
final class NamespacedSourceAndListTest extends TestCase
{
    public function testNamespacedSourceBesideAnUnreadOne(): void
    {
        $result = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],'
            . '"children":[{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":['
            . self::item('kbd', 'a]') . ',' . self::item('wiki', 'a') . ']}]}',
        ));

        $this->assertSame("- %%\n- :wiki[a]\n", $result->source);
        $this->assertSame(
            ['/children/0/children/0', '/children/0/children/0/children/0/children/0'],
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $result->diagnostics),
        );
    }

    public function testResultDropsTheKeysOfAFilteredReport(): void
    {
        $entry = new Diagnostic(new RecordCode('structure-unspellable'), Severity::Warning, Channel::RenderLoss, 'x', '/children/0');

        $this->assertSame([$entry], (new WriteResult('', [3 => $entry]))->diagnostics);
    }

    private static function item(string $name, string $body): string
    {
        return '{"type":"list_item","children":[{"type":"paragraph","children":[{"type":"inline_extension","name":"x.y",'
            . '"version":"1","children":[],"fallback":[],"source":{"form":"inline","name":"' . $name . '","body":"' . $body . '"}}]}]}';
    }
}
