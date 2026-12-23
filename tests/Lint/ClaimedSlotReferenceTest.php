<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-032, C2-W-107: a reference that only a slot of a claimed extension keeps resolves against the claimed document.
 */
final class ClaimedSlotReferenceTest extends TestCase
{
    /**
     * @var array
     */
    private const EXTENSIONS = ['carve.term', 'carve.indexTerm', 'carve.wiki', 'carve.spoiler'];

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function documents(): array
    {
        $heading = "= A :term[B]\n\n";

        return [
            'CC-8477' => [$heading . "</#A> :index[</#A>]\n", []],
            'no such heading' => [$heading . "</#A-B> :index[</#A-B>]\n", ['broken-crossref@14', 'broken-crossref@29']],
            'authored id' => ["{#A}\n= Q :term[B]\n\n:index[</#A>]\n", []],
            'below an emphasis' => [$heading . ":index[*</#A>*]\n", []],
            'heading reference' => [$heading . ":index[[x][A]]\n", []],
            'link definition' => [$heading . ":index[[x][k]]\n\n[k]: /u\n", []],
            'image definition' => [$heading . ":index[![x][k]]\n\n[k]: /u\n", []],
            'no definition' => [$heading . ":index[[x][k]]\n", ['unresolved-reference-link@21']],
            'footnote' => [$heading . ":index[[^n]]\n\n[^n]: t\n", []],
            'claim inside a claim (#7721)' => [":spoiler[[:wiki[X|a]][ref]]\n\n[ref]: https://e.x/\n", []],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $expected
     */
    #[DataProvider('documents')]
    public function testLint(string $source, array $expected): void
    {
        $found = array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . '@' . $entry->range?->startOffset,
            Engine::lint($source, ['extensions' => self::EXTENSIONS]),
        );

        self::assertSame($expected, $found);
    }
}
