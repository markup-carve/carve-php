<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-089: a note closes only where it does so with every caret pair open, and a caret pair that opens takes no tail.
 */
final class NoteBehindTail7806Test extends TestCase
{
    /**
     * @param string $source
     * @param string $paragraph The paragraph, each note mark as its number in braces.
     */
    #[DataProvider('sources')]
    public function testTheNotes(string $source, string $paragraph): void
    {
        $html = explode("\n", Carve::render($source . "\n"))[0];

        self::assertSame($paragraph, preg_replace('~<a id="fnref\d+"[^>]*><sup>(\d+)</sup></a>~', '{$1}', $html));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        yield 'destination with a backtick' => ['^[^[](`)]^[^[](`)]`', '<p>{1}^[{2}(<code>)]</code></p>'];
        yield 'text pairs behind it' => ['^[^[](`)]^[[[^x][[]]`]', '<p>{1}^[[[^x][[]]`]</p>'];
        yield 'footnote label with a backtick' => ['^[[^`]`]]', '<p>{1}</p>'];
        yield 'tail without an opener in it' => ['^[^[a](u)]^[^[b](u)]', '<p>{1}{2}</p>'];
        yield 'nested caret pairs' => ['^[a ^[b] c]^[d]', '<p>{1}{2}</p>'];
    }
}
