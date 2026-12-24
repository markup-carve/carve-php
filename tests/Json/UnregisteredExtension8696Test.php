<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Without a registration a reader applies the AST schema and no rule of the catalog (carve#8696), and an empty optional
 * field of an extension node is an extension failure (carve#8695).
 */
final class UnregisteredExtension8696Test extends TestCase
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
     * @return array<string, array{array<string, mixed>}>
     */
    public static function accepted(): array
    {
        return [
            'carve.details without its body' => [self::node('carve.details', [])],
            'an unknown prop' => [self::node('carve.details', ['slots' => ['body' => self::BLOCKS], 'props' => ['zz' => 'x']])],
            'carve.tab outside carve.tabs' => [self::tab()],
            'carve.tab in another extension' => [self::node('carve.details', ['slots' => ['body' => [self::tab()]]])],
        ];
    }

    /**
     * @param array<string, mixed> $node
     */
    #[DataProvider('accepted')]
    public function testAnUnknownExtensionIsAccepted(array $node): void
    {
        self::assertNull(self::refusal($node, null));
    }

    public function testTheRegisteredExtensionIsRefused(): void
    {
        $refused = ['/children/0', TreeErrorReason::InvalidExtension];

        self::assertSame($refused, self::refusal(self::node('carve.details', []), self::registered()));
        self::assertSame($refused, self::refusal(self::tab(), self::registered()));
    }

    public function testTheSchemaRefusesTabsWithoutARegistration(): void
    {
        $titled = self::node('carve.tab', ['slots' => ['title' => self::TEXT]]);
        foreach (
            [
                '/children/0' => [],
                '/children/0/slots/tabs' => ['slots' => ['tabs' => []]],
                '/children/0/slots/tabs/0' => ['slots' => ['tabs' => [$titled]]],
            ] as $path => $fields
        ) {
            foreach ([null, self::registered()] as $options) {
                self::assertSame([$path, TreeErrorReason::InvalidExtension], self::refusal(self::node('carve.tabs', $fields), $options));
            }
        }
    }

    public function testAnEmptyOptionalFieldIsAnExtensionFailure(): void
    {
        $slots = ['slots' => ['body' => self::BLOCKS]];
        foreach (['slots' => new stdClass(), 'props' => new stdClass(), 'payload' => [], 'resourceIds' => []] as $field => $empty) {
            foreach ([null, self::registered()] as $options) {
                self::assertSame(
                    ['/children/0/' . $field, TreeErrorReason::InvalidExtension],
                    self::refusal(self::node('carve.details', [$field => $empty] + $slots), $options),
                );
            }
        }
        self::assertSame(
            ['/children/0/attrs', TreeErrorReason::InvalidValue],
            self::refusal(self::node('carve.details', ['attrs' => new stdClass()] + $slots), null),
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param \MarkupCarve\Carve\Options|null $options
     *
     * @return array{string, \MarkupCarve\Carve\Json\TreeErrorReason}|null
     */
    private static function refusal(array $node, ?Options $options): ?array
    {
        $declared = [];
        foreach (['carve.details' => ['title', 'body'], 'carve.tab' => ['title', 'body'], 'carve.tabs' => ['tabs']] as $name => $slots) {
            $declared[] = ['name' => $name, 'version' => '1', 'required' => false, 'slots' => $slots];
        }
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'extensions' => $declared, 'children' => [$node]];
        try {
            Carve::validateTree(json_encode($tree, JSON_THROW_ON_ERROR), $options);
        } catch (CarveTreeError $error) {
            return [$error->path, $error->reason];
        }

        return null;
    }

    private static function registered(): Options
    {
        return new Options(extensions: array_values([...Details::bundle()->definitions(), ...Tabs::bundle()->definitions()]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function tab(): array
    {
        return self::node('carve.tab', ['slots' => ['title' => self::TEXT, 'body' => self::BLOCKS]]);
    }

    /**
     * @param string $name
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function node(string $name, array $fields): array
    {
        return $fields + ['type' => 'block_extension', 'name' => $name, 'version' => '1', 'children' => [], 'fallback' => self::BLOCKS];
    }
}
