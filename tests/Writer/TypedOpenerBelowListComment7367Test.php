<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-154, C2-W-155, C2-W-005: a typed-opener paragraph below a list whose last block is followed by comment lines or
 * carries a caption (carve#7367).
 */
final class TypedOpenerBelowListComment7367Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function spellings(): array
    {
        return [
            'table and a blank-separated comment (CC-2813)' => [
                " . q\n   | x |\n\n%% x\n ---toml\n",
                " . q\n\n   | x |\n\n   %% x\n\n ---toml\n",
            ],
            'description ending in a table (CC-2814)' => [
                " :: t\n : q\n   | x |\n\n %% x\n ---toml\n",
                " :: t\n : q\n\n   | x |\n\n   %% x\n\n ---toml\n",
            ],
            'nested list ending in a table' => [
                " - a\n   - q\n     | x |\n\n %% x\n ---toml\n",
                " - a\n   - q\n\n     | x |\n\n     %% x\n\n ---toml\n",
            ],
            'blank line between two comments' => [
                " - q\n   | x |\n   %% x\n\n   %% y\n ---toml\n",
                " - q\n\n   | x |\n   %% x\n\n   %% y\n\n ---toml\n",
            ],
            'tight comment after a table (CC-1658)' => [
                "- | x |\n  %% x\n---toml\n",
                "- | x |\n  %% x\n---toml\n",
            ],
            'tight comment after a closed code block' => [
                "- q\n\n  ```\n  c\n  ```\n  %% x\n---toml\n",
                "- q\n\n  ```\n  c\n  ```\n  %% x\n---toml\n",
            ],
            'captioned table' => [
                "- q\n  | x |\n  ^ cap\n---toml\n",
                "- q\n\n  | x |\n  ^ cap\n---toml\n",
            ],
            'captioned table and a tight comment' => [
                "- q\n  | x |\n  ^ cap\n  %% x\n---yaml\n",
                "- q\n\n  | x |\n  ^ cap\n  %% x\n---yaml\n",
            ],
        ];
    }

    #[DataProvider('spellings')]
    public function testWritesTheSpellingThatReadsBack(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
        self::assertSame(
            EngineOracleFixture::load('TypedOpenerBelowListComment7367Test/shapes')[$source],
            self::shape(Carve::encodeTree(Carve::parse($expected))),
        );
        self::assertSame($expected, Carve::format($expected));
    }

    /**
     * @return mixed
     */
    private static function shape(string $json): mixed
    {
        return self::strip(json_decode($json, true));
    }

    private static function strip(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        unset($value['pos'], $value['srcByteLength']);

        return array_map(self::strip(...), $value);
    }
}
