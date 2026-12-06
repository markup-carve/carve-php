<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotNestedStartList7506Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'nested bullet' => ["- a\n\n- - s\n- b\n", "- a\n- - s\n- b\n"],
            'nested ordered' => ["- a\n\n- 1. s\n- b\n", "- a\n- . s\n- b\n"],
            'blank after nested item' => ["- a\n\n- - s\n\n- b\n", "- a\n- - s\n- b\n"],
            'paragraph after nested list' => ["- a\n\n- - s\n\n  p\n- b\n", "- a\n- - s\n\n  p\n- b\n"],
            'ordinary blank remains loose' => ["- a\n\n- b\n", "- a\n\n- b\n"],
            'paragraph after nested list then sibling' => ["- - s\n\n  p\n\n- b\n", "- - s\n\n  p\n\n- b\n"],
            'list-looking continuation is text' => ["- a\n  - n\n\n- b\n", "- a\n  \\- n\n\n- b\n"],
            'list-looking code remains loose' => ["- ```\n\n  - x\n    ```\n\n- b\n", "- ```\n\n  - x\n  ```\n\n- b\n"],
        ];
    }

    #[DataProvider('examples')]
    public function testNestedStartSpacing(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
