<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaskTermIndent6608Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'ticket reproduction' => ["- [ ] :: m\n q\n", "- [ ] :: m\n\n  q\n"],
            'description before paragraph' => [
                "- [x] :: m\n      : d\n\n      q\n",
                "- [x] :: m\n      : d\n\n  q\n",
            ],
            'item attributes' => [
                "-{#x} :: m\n      : d\n\n      q\n",
                "-{#x} :: m\n      : d\n\n  q\n",
            ],
            'task item in a footnote' => [
                "Text.[^1]\n\n[^1]: - [ ] :: m\n            : d\n\n        q\n",
                "Text.[^1]\n\n[^1]: - [ ] :: m\n            : d\n\n        q\n",
            ],
        ];
    }

    #[DataProvider('sources')]
    public function testLaterBlockUsesTheItemColumn(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::format($input));
        self::assertSame($expected, Carve::write(Carve::parse($input)));
    }
}
