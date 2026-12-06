<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotImageHeadingReferenceFollowTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function images(): iterable
    {
        yield 'self reference' => ['# ![x][]', "= ![x](#x)\n", []];
        yield 'quoted self reference' => ['> # ![x][]', "> = ![x](#x)\n", []];
        yield 'authored definition wins' => ["# ![x][]\n\n[x]: /u", "= ![x](/u)\n", []];
        yield 'prefix changes heading label' => [
            '# lead ![x][]',
            "= lead ![x][]\n",
            ['An unresolved Djot image reference loses its image element.'],
        ];
    }

    #[DataProvider('images')]
    public function testImageAltParticipatesInImplicitHeadingReferences(
        string $input,
        string $source,
        array $messages,
    ): void {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($source, $result->source);
        self::assertSame($messages, array_map(static fn ($d): string => $d->message, $result->diagnostics));
    }
}
