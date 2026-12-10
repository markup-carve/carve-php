<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeErrorReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * carve-php#6758: a schema error under nested extension slots is refused in time linear in the tree.
 */
final class NestedSlotDecodeRefusalTest extends TestCase
{
    /**
     * @var int
     */
    private const LEVELS = 33;

    public function testASchemaErrorUnderNestedSlotsIsRefusedPromptly(): void
    {
        $leaf = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'f']]];
        $node = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 5]]];
        for ($i = 0; $i < self::LEVELS; $i++) {
            $node = [
                'type' => 'block_extension',
                'name' => 'ex.box',
                'version' => '1',
                'children' => [],
                'fallback' => [$leaf],
                'slots' => ['s' => [$node]],
            ];
        }
        $json = (string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'ex.box', 'version' => '1', 'required' => false, 'slots' => ['s']]],
            'children' => [$node],
        ]);

        $start = microtime(true);
        try {
            Carve::decodeTree($json);
            $this->fail('the tree was accepted');
        } catch (CarveTreeError $e) {
            $this->assertSame(TreeErrorReason::InvalidValue, $e->reason);
            $this->assertStringStartsWith('$', $e->getMessage(), 'a schema refusal');
            $expected = '/children/0' . str_repeat('/slots/s/0', self::LEVELS) . '/children/0/value';
            $this->assertSame($expected, $e->path);
        }
        // Doubling per level made this take hours; linear work takes milliseconds.
        $this->assertLessThan(10.0, microtime(true) - $start);
    }

    /**
     * @return array<string, array{\stdClass|array<string>}>
     */
    public static function nonScalarTypes(): array
    {
        return ['object' => [new stdClass()], 'array' => [['paragraph']]];
    }

    /**
     * A slot item whose `type` is not a scalar is refused as a schema error, not a PHP error.
     *
     * @param \stdClass|array<string> $type
     */
    #[DataProvider('nonScalarTypes')]
    public function testANonScalarTypeInASlotIsRefused(stdClass|array $type): void
    {
        $json = (string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'ex.box', 'version' => '1', 'required' => false, 'slots' => ['s']]],
            'children' => [
                [
                    'type' => 'block_extension',
                    'name' => 'ex.box',
                    'version' => '1',
                    'children' => [],
                    'fallback' => [['type' => 'paragraph', 'children' => []]],
                    'slots' => ['s' => [['type' => $type]]],
                ],
            ],
        ]);

        try {
            Carve::decodeTree($json);
            $this->fail('the tree was accepted');
        } catch (CarveTreeError $e) {
            $this->assertSame(TreeErrorReason::InvalidValue, $e->reason);
            $this->assertStringStartsWith('$', $e->getMessage(), 'a schema refusal');
            $this->assertSame('/children/0/slots/s/0', $e->path);
        }
    }
}
