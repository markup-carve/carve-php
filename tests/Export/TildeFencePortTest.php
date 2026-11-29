<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.17 markdown-fence-info-backticks.
 */
final class TildeFencePortTest extends TestCase
{
    public function testTildeLanguageIsSeparatedFromTheFence(): void
    {
        $tree = Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '2.0',
            'children' => [
                ['type' => 'code_block', 'syntax' => '~x', 'title' => [['type' => 'text', 'value' => 'a`b']], 'value' => "body\n"],
                ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'after']]],
            ],
        ]));

        self::assertSame("~~~ ~x \"a`b\"\nbody\n~~~\n\nafter\n", Carve::writeTo('markdown', $tree));
    }
}
