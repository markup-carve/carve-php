<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-125, case eight: the caret of a link label behind a `^[` that stays text takes no backslash, whatever else in the
 * paragraph takes one.
 */
final class PendingCaretLabelTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'attribute opener' => ['\{#^[[^](u)'],
            'attribute opener and a space' => ['\{#x ^[[^](u)'],
            'class opener' => ['\{.a^[[^](u)'],
            'closed attribute shape' => ['{#x} ^[[^](u)'],
            'strong' => ['*{#^[[^](u)*'],
            'heading' => ['= ^[[^](u)'],
            'escaped note opener' => ['\[x](y) ^\[[\^](u)'],
            'smart quote' => ['"{#^[[^]()"'],
        ];
    }

    #[DataProvider('sources')]
    public function testFormatKeepsTheCaret(string $source): void
    {
        self::assertSame($source . "\n", Carve::format($source . "\n"));
    }
}
