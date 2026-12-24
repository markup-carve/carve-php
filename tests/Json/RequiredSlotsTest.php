<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\CodeGroup;
use MarkupCarve\Carve\Extension\ColorSwatch;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-038, C2-X-046: a registered extension node without a required slot is refused at the node.
 */
final class RequiredSlotsTest extends TestCase
{
    /**
     * @var list<array<string, string>>
     */
    private const TEXT = [['type' => 'text', 'value' => 'x']];

    /**
     * @var list<array<string, mixed>>
     */
    private const BLOCKS = [['type' => 'paragraph', 'children' => self::TEXT]];

    /**
     * @return array<string, array{string, array<string, mixed>|null, string}>
     */
    public static function refused(): array
    {
        $tab = self::node('carve.tab', ['title' => self::TEXT]);

        return [
            'color swatch' => ['carve.colorSwatch', null, '/children/0/children/0'],
            'details' => ['carve.details', null, '/children/0'],
            'details with a title' => ['carve.details', ['title' => self::TEXT], '/children/0'],
            'list table' => ['carve.listTable', null, '/children/0'],
            'list table without an item' => ['carve.listTable', ['rows' => []], '/children/0/slots/rows'],
            'code group' => ['carve.codeGroup', null, '/children/0'],
            'code group without a panel' => ['carve.codeGroup', ['panels' => []], '/children/0/slots/panels'],
            'tabs' => ['carve.tabs', null, '/children/0'],
            'a tab with a title' => ['carve.tabs', ['tabs' => [$tab]], '/children/0/slots/tabs/0'],
            'a tab' => ['carve.tabs', ['tabs' => [self::node('carve.tab', null)]], '/children/0/slots/tabs/0'],
        ];
    }

    /**
     * @param string $name
     * @param array<string, mixed>|null $slots
     * @param string $path
     */
    #[DataProvider('refused')]
    public function testAMissingSlotIsRefused(string $name, ?array $slots, string $path): void
    {
        try {
            Carve::validateTree(self::tree($name, $slots), self::registered());
            self::fail($name . ' must be refused');
        } catch (CarveTreeError $error) {
            self::assertSame([$path, TreeErrorReason::InvalidExtension], [$error->path, $error->reason]);
        }
    }

    public function testAnEmptySlotsObjectIsRefusedAtTheField(): void
    {
        foreach (['carve.details', 'carve.tabs'] as $name) {
            try {
                Carve::validateTree(self::tree($name, []), self::registered());
                self::fail($name . ' must be refused');
            } catch (CarveTreeError $error) {
                self::assertSame('/children/0/slots', $error->path);
            }
        }
    }

    public function testAnEmptyRequiredSlotAndAnUnregisteredExtensionAreAccepted(): void
    {
        $this->expectNotToPerformAssertions();
        Carve::validateTree(self::tree('carve.details', ['body' => []]), self::registered());
        Carve::validateTree(self::tree('carve.colorSwatch', ['value' => []]), self::registered());
        Carve::validateTree(self::tree('carve.colorSwatch', null));
        Carve::validateTree(self::tree('carve.details', null));
        // C2-X-004: another version than the registered one is an unknown extension.
        $details = '"name":"carve.details","version":"1"';
        $other = str_replace($details, '"name":"carve.details","version":"2"', self::tree('carve.details', null));
        Carve::validateTree($other, self::registered());
        // A host registration under a standard name requires only the slots it declares.
        Carve::validateTree(self::tree('carve.details', null), new Options(extensions: [new ExtensionDefinition('carve.details', '1')]));
    }

    private static function registered(): Options
    {
        $extensions = [];
        foreach ([CodeGroup::bundle(), ColorSwatch::bundle(), Details::bundle(), ListTable::bundle(), Tabs::bundle()] as $bundle) {
            array_push($extensions, ...$bundle->definitions());
        }

        return new Options(extensions: $extensions);
    }

    /**
     * @param string $name
     * @param array<string, mixed>|null $slots
     */
    private static function tree(string $name, ?array $slots): string
    {
        $declared = [
            'carve.codeGroup' => ['panels'],
            'carve.colorSwatch' => ['value'],
            'carve.details' => ['title', 'body'],
            'carve.listTable' => ['rows', 'caption'],
            'carve.tab' => ['title', 'body'],
            'carve.tabs' => ['tabs'],
        ];
        $extensions = [];
        foreach ($declared as $key => $names) {
            $extensions[] = ['name' => $key, 'version' => '1', 'required' => false, 'slots' => $names];
        }
        $node = self::node($name, $slots);
        if ($name === 'carve.colorSwatch') {
            $node = ['type' => 'paragraph', 'children' => [['type' => 'inline_extension', 'fallback' => self::TEXT] + $node]];
        }

        return json_encode(
            ['type' => 'document', 'astVersion' => '3.0', 'extensions' => $extensions, 'children' => [$node]],
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @param string $name
     * @param array<string, mixed>|null $slots
     *
     * @return array<string, mixed>
     */
    private static function node(string $name, ?array $slots): array
    {
        return ['type' => 'block_extension', 'name' => $name, 'version' => '1', 'children' => [], 'fallback' => self::BLOCKS]
            + ($slots === null ? [] : ['slots' => (object)$slots]);
    }
}
