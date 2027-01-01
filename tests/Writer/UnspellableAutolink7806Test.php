<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-124: a loss is reported at the node that did not read back, so a lost autolink has no second report for its text.
 */
final class UnspellableAutolink7806Test extends TestCase
{
    /**
     * @param string $href
     * @param string $text
     * @param array<string> $losses
     */
    #[DataProvider('autolinks')]
    public function testOneReportNamesTheLoss(string $href, string $text, array $losses): void
    {
        $tree = [

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => [['type' => 'autolink', 'href' => $href, 'text' => $text]]],
            ],
        ];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        self::assertSame($losses, array_map(
            static fn ($entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function autolinks(): array
    {
        $node = ['structure-unspellable /children/0/children/0'];

        return [
            'relative path' => ['/x', 'b', $node],
            'fragment' => ['#fn1', 'b', $node],
            'no mail address' => ['mailto:x', 'b', $node],
            'another text' => ['https://a.b', 'b', ['field-unspellable /children/0/children/0/text']],
            'another text of an address' => ['mailto:a@b.c', 'b', ['field-unspellable /children/0/children/0/text']],
            'the address' => ['mailto:a@b.c', 'a@b.c', []],
        ];
    }
}
