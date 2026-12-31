<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: the extension list of a supplied document is lost with a report (carve#8935).
 */
final class ExtensionListLoss8935Test extends TestCase
{
    /**
     * @var string
     */
    private const HI = '[{"type":"paragraph","children":[{"type":"text","value":"hi"}]}]';

    /**
     * @return iterable<string, array{string, string, list<string>}> The root fields, the children and the losses.
     */
    public static function trees(): iterable
    {
        $list = '"extensions":[' . self::item('org.example.notes') . '],';
        $loss = 'field-unspellable /extensions';
        $used = '[{"type":"paragraph","children":[{"type":"text","value":"hi","data":{"org.example.notes":{"a":1}}}]}]';

        yield 'a list' => [$list, self::HI, [$loss]];
        yield 'no list' => ['', self::HI, []];
        yield 'an empty list' => ['"extensions":[],', self::HI, []];
        yield 'standard names' => ['"extensions":[' . self::item('carve.source') . ',' . self::item('carve.style') . '],', self::HI, []];
        yield 'annotation ranges' => ['"extensions":[' . self::item('carve.range') . '],', self::HI, []];
        yield 'another version of annotation ranges' => ['"extensions":[' . self::item('carve.range', '2') . '],', self::HI, [$loss]];
        yield 'a standard name and another' => [
            '"extensions":[' . self::item('carve.source') . ',' . self::item('org.example.notes') . '],',
            self::HI,
            [$loss],
        ];

        yield 'beside another field of the root' => [$list . '"lang":"de",', self::HI, [$loss, 'field-unspellable /lang']];
        yield 'root data has the report, as in CC-8780' => [
            $list . '"data":{"org.example.notes":{"a":1}},',
            self::HI,
            ['field-unspellable /data/org.example.notes'],
        ];

        yield 'data of a node has the report' => [
            $list,
            $used,
            ['field-unspellable /children/0/children/0/data'],
        ];

        yield 'one of two is used' => [
            '"extensions":[' . self::item('org.example.notes') . ',' . self::item('org.example.other') . '],',
            $used,
            [$loss, 'field-unspellable /children/0/children/0/data'],
        ];
    }

    /**
     * @param string $fields
     * @param string $children
     * @param list<string> $losses
     */
    #[DataProvider('trees')]
    public function testListIsReported(string $fields, string $children, array $losses): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0",' . $fields . '"children":' . $children . '}');
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame("hi\n", $written->source);
        $this->assertEqualsCanonicalizing($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    public function testWriteThrowsOnTheList(): void
    {
        $tree = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[' . self::item('org.example.notes')
            . '],"lang":"de","children":' . self::HI . '}',
        );
        try {
            Carve::write($tree);
            $this->fail('The list is lost without an error.');
        } catch (CarveWriteError $error) {
            $this->assertCount(2, $error->diagnostics);
        }
    }

    public function testParsedTreeReportsNoList(): void
    {
        $options = new Options(extensions: [Details::bundle()]);
        $source = "::: details [A]\nx\n:::\n";
        $tree = Carve::parse($source, $options);

        $this->assertNotSame([], $tree->extensions ?? []);
        $written = Carve::writeWithDiagnostics($tree, $options);
        $this->assertSame([], $written->diagnostics);
        $this->assertSame($written->source, Carve::write($tree, $options));
        $this->assertEquals($tree->extensions, Carve::parse($written->source, $options)->extensions);
    }

    private static function item(string $name, string $version = '1'): string
    {
        return '{"name":"' . $name . '","version":"' . $version . '","required":false,"slots":[]}';
    }
}
