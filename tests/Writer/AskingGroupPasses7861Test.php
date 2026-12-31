<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7861: the first write places the lint escape (C2-W-146) of a group beside risky ones, and the lint round
 * does not read the source again for it.
 */
final class AskingGroupPasses7861Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function documents(): iterable
    {
        $risky = "Editorial markup: {+added+}, {-deleted text-},\n{~old~>new~}, and an {#editorial note#}.\n\n";
        $plain = "A raw block passes content through to a named format unchanged:\n";
        $note = "See[^n].\n\n[^n]: A note.\n\n";
        $asking = [
            'a tilde run' => ["~~~yaml\nkey: value\n~~~", "\\~~~yaml\nkey: value\n~~~"],
            'a table line' => ['| a', '\\| a'],
            'a strong opener' => ['a *b', 'a \\*b'],
            'a tag' => ['x <b>y</b>', 'x \\<b>y\\</b>'],
        ];
        foreach ($asking as $name => [$source, $written]) {
            yield "$name, beside plain groups" => ["$risky\n$source\n\n$plain", "$risky$written\n\n$plain", 3];
            yield "$name, beside a note" => ["$risky\n$note$source\n\n$plain", "$risky$note$written\n\n$plain", 5];
            yield "$name, risky groups above two thirds" => ["$risky\n$note$source\n", "$risky$note$written\n", 5];
        }
    }

    #[DataProvider('documents')]
    public function testTheFirstWritePlacesTheEscape(string $source, string $expected, int $reads): void
    {
        $session = new WriteSession(new TextWriteContext());

        self::assertSame($expected, $session->format($source));
        self::assertSame($reads, $session->compare->positionedReads);
        self::assertSame($expected, (new WriteSession(new TextWriteContext()))->format($expected));
    }
}
