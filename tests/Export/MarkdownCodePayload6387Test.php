<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6387: Markdown export keeps every line of a fenced code payload.
 */
final class MarkdownCodePayload6387Test extends TestCase
{
    public function testBlankCodePayloadLinesSurviveExport(): void
    {
        foreach (['', 'js', 'text'] as $language) {
            for ($before = 0; $before < 5; $before++) {
                for ($middle = 0; $middle < 6; $middle++) {
                    for ($after = 0; $after < 5; $after++) {
                        $content = str_repeat("\n", $before) . "x\n" . str_repeat("\n", $middle) . 'y' . str_repeat("\n", $after);
                        $source = "```$language\n$content\n```\n";
                        self::assertSame($source, Carve::writeTo('markdown', Carve::parse($source)), $source);
                    }
                }
            }
        }
    }
}
