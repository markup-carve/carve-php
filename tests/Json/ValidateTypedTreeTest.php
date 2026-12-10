<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TypedTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * `validateTree()` of a readonly tree refuses as `validateTree()` of its JSON does: same reason, pointer and message.
 */
final class ValidateTypedTreeTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function trees(): array
    {
        $text = '{"type":"text","value":"a"}';

        return [
            'valid' => ['{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[' . $text . ']}]}', false],
            'duplicate node id' => [
                '{"type":"document","astVersion":"3.0","id":"x","children":[{"type":"paragraph","id":"x","children":[' . $text . ']}]}',
                false,
            ],
            'unknown required extension' => [
                '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.req","version":"1","required":true,"slots":[]}],'
                . '"children":[]}',
                false,
            ],
            'required extension of another version' => [
                '{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.tabs","version":"9","required":true,"slots":[]}],'
                . '"children":[]}',
                true,
            ],
            'required extension implemented' => [
                '{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.tabs","version":"1","required":true,"slots":[]}],'
                . '"children":[]}',
                true,
            ],
            'duplicate extension declaration' => [
                '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.a","version":"1","required":false,"slots":[]},'
                . '{"name":"x.a","version":"1","required":false,"slots":[]}],"children":[]}',
                false,
            ],
        ];
    }

    #[DataProvider('trees')]
    public function testReadonlyTreeRefusesAsItsJson(string $json, bool $tabs): void
    {
        $options = $tabs ? new Options(extensions: array_values(Standard::definitions('carve.tabs') ?? [])) : null;
        $root = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(stdClass::class, $root);

        $this->assertSame($this->outcome(static fn () => Carve::validateTree($json, $options)), $this->outcome(
            static fn () => Carve::validateTree(TypedTree::document($root), $options),
        ));
    }

    /**
     * @param \Closure(): void $call
     */
    private function outcome(Closure $call): string
    {
        try {
            $call();
        } catch (CarveTreeError $error) {
            return $error->reason->value . ' ' . $error->path . ' ' . $error->getMessage();
        }

        return 'ok';
    }
}
