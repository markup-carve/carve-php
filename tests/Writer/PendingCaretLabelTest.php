<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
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

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function splitOpeners(): array
    {
        return [
            'bracket alone' => ['^', '[[^]', '^\[[^][\^](u)'],
            'text before' => ['x^', '[[^] ', 'x^\[[^] [\^](u)'],
            'space before the pair' => ['^', '[ [^]', '^\[ [^][\^](u)'],
        ];
    }

    #[DataProvider('splitOpeners')]
    public function testOpenerInTwoTextsKeepsTheLink(string $before, string $after, string $expected): void
    {
        $link = new Link(children: [new Text('^')], href: 'u');
        $document = new Document(children: [new Paragraph(children: [new Text($before), new Text($after), $link])]);
        $result = Carve::writeWithDiagnostics($document);

        self::assertSame($expected . "\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
