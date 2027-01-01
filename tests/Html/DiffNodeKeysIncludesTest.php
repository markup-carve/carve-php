<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\Typed\Diff\DiffNodeKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The blocks of an expanded include read in their place, and a move across its border is still a change.
 */
final class DiffNodeKeysIncludesTest extends TestCase
{
    /**
     * @var string
     */
    private const INSIDE = '{"type":"include","path":"a.crv","file":"a.crv","children":[%s]}';

    /**
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function trees(): iterable
    {
        $one = '{"type":"paragraph","children":[{"type":"text","value":"one"}]}';
        $two = '{"type":"paragraph","children":[{"type":"text","value":"two"}]}';

        yield 'no include' => [$one . ',' . $two, $one . ',' . $two, true, true];
        yield 'no include, another text' => [$one, $two, false, false];
        yield 'same include' => [$one . ',' . sprintf(self::INSIDE, $two), $one . ',' . sprintf(self::INSIDE, $two), true, true];
        yield 'moved into the include' => [$one . ',' . sprintf(self::INSIDE, $two), sprintf(self::INSIDE, $one . ',' . $two), true, false];
        yield 'another text in the include' => [sprintf(self::INSIDE, $one), sprintf(self::INSIDE, $two), false, false];
    }

    #[DataProvider('trees')]
    public function testIncludes(string $old, string $next, bool $placed, bool $inFiles): void
    {
        $keys = new DiffNodeKeys(placesIncludes: true);
        $this->assertSame($placed, $keys->equal($this->tree($old), $this->tree($next)));
        $this->assertSame($inFiles, (new DiffNodeKeys(placesIncludes: true))->equalInFiles($this->tree($old), $this->tree($next)));
    }

    private function tree(string $blocks): Document
    {
        return Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[' . $blocks . ']}');
    }
}
