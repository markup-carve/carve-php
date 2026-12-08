<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Layout;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\LayoutReader;
use PHPUnit\Framework\TestCase;
use stdClass;

final class LayoutRecordTest extends TestCase
{
    public function testAnEmptyOptionSpellingStaysAnObject(): void
    {
        $record = Carve::parseWithLayout("{{ a.crv }}\n")->layout->toArray();
        $record['nodes'][0]['optionSpelling'] = new stdClass();

        $read = (new LayoutReader())->json((string)json_encode($record));
        $again = (new LayoutReader())->json((string)json_encode($read));

        self::assertSame('{}', json_encode($again->toArray()['nodes'][0]['optionSpelling']));
    }

    public function testASidecarLeavesOutWhatItDoesNotSet(): void
    {
        $sidecar = new Layout([new LayoutNode('/children/0', bare: false)]);

        self::assertSame(['nodes' => [['path' => '/children/0', 'bare' => false]]], $sidecar->toArray());
        self::assertSame("1. a\n2. b\n", Carve::write(Carve::parse("1. a\n2. b\n"), null, $sidecar));
    }

    public function testTheParseRecordEncodesAsBefore(): void
    {
        $source = "- a\n\n  b\n\n> q\n";

        self::assertSame(
            json_encode(Engine::parseWithLayout($source)->layout),
            json_encode(Carve::parseWithLayout($source)->layout),
        );
    }
}
