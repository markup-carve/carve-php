<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\SimpleReferences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SimpleReferencesTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function supportedSource(): array
    {
        return [
            'adjacent definitions' => ["[a]: u\n[b]: path/to\n[a] [b] \n"],
            'separated definitions' => ["[a]: u\n\n[a]\n"],
            'definitions alone' => ["[a]: u\n"],
        ];
    }

    #[DataProvider('supportedSource')]
    public function testSupportedSourceMatchesFullRender(string $source): void
    {
        self::assertSame(Carve::render($source), (new SimpleReferences())->render($source));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherSource(): array
    {
        return [
            'unknown reference' => ["[a]: u\n[b]\n"],
            'duplicate definition' => ["[a]: u\n[a]: v\n[a]\n"],
            'other inline content' => ["[a]: u\n[a] text\n"],
            'unsafe destination' => ["[a]: x?y\n[a]\n"],
            'footnote definition' => ["[^a]: t\n[^a]\n"],
        ];
    }

    #[DataProvider('otherSource')]
    public function testOtherSourceFallsBack(string $source): void
    {
        self::assertNull((new SimpleReferences())->render($source));
    }
}
