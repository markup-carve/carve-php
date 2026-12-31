<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\UnusedExtensionList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a line ending in front of the content of a heading leaves it, also where its CR and its line feed stand in two
 * nodes (carve#8958).
 */
final class HeadingSplitLineEnd8958Test extends TestCase
{
    /**
     * @var string
     */
    private const CR = '{"type":"text","value":"\r"}';

    /**
     * @var string
     */
    private const LF_A = '{"type":"text","value":"\na"}';

    /**
     * @var string
     */
    private const BLANK = '{"type":"text","value":" "}';

    /**
     * @var string
     */
    private const SOFT = '{"type":"soft_break"}';

    /**
     * @var string
     */
    private const A = '{"type":"text","value":"a"}';

    /**
     * @param array<string> $inlines
     * @param array<string> $losses
     * @param string $source
     */
    #[DataProvider('headings')]
    public function testTheHeadingReadsBack(array $inlines, array $losses, string $source = "== a\n"): void
    {
        [$written, $reports] = self::written(...$inlines);

        $this->assertSame($source, $written);
        $this->assertSame([...UnusedExtensionList::losses(implode(',', $inlines), 'field /extensions'), ...$losses], $reports);
        $this->assertInstanceOf(Heading::class, Carve::parse($written)->children[0] ?? null);
    }

    /**
     * @return iterable<string, array{0: array<string>, 1: array<string>, 2?: string}>
     */
    public static function headings(): iterable
    {
        yield 'ticket' => [[self::caps(self::CR), self::LF_A], ['structure /0', 'field /0/0/value', 'field /1/value']];
        yield 'line feed in small caps' => [
            [self::CR, self::caps(self::LF_A)],
            ['field /0/value', 'structure /1', 'field /1/0/value'],
        ];

        yield 'line feed in a fallback' => [
            [self::CR, self::extension(self::LF_A)],
            ['field /0/value', 'structure /1', 'field /1/fallback/0/value'],
        ];

        yield 'both nested' => [
            [self::caps(self::extension(self::CR)), self::caps(self::LF_A)],
            ['structure /0', 'structure /0/0', 'field /0/0/fallback/0/value', 'structure /1', 'field /1/0/value'],
        ];

        yield 'two line endings' => [
            [self::caps(self::CR), self::caps('{"type":"text","value":"\n\r"}'), self::LF_A],
            ['structure /0', 'field /0/0/value', 'structure /1', 'field /1/0/value', 'field /2/value'],
        ];

        yield 'content behind the line feed at its level' => [
            [self::caps(self::CR), '{"type":"text","value":"\n"}', '{"type":"strong","children":[' . self::A . ']}'],
            ['structure /0', 'field /0/0/value', 'field /1/value'],
            "== *a*\n",
        ];

        yield 'blank in one text' => [['{"type":"text","value":"\r \na"}'], ['field /0/value']];
        yield 'blank behind the CR' => [
            ['{"type":"text","value":"\r "}', self::LF_A],
            ['field /0/value', 'field /1/value'],
        ];

        yield 'blank between the two' => [
            [self::caps(self::CR), self::BLANK, '{"type":"text","value":" \na"}'],
            ['structure /0', 'field /0/0/value', 'field /2/value'],
        ];

        yield 'soft break behind small caps' => [
            [self::caps(self::CR), self::SOFT, self::A],
            ['structure /0', 'field /0/0/value', 'structure /1'],
        ];

        yield 'soft break in small caps' => [
            [self::CR, self::caps(self::SOFT), self::A],
            ['field /0/value', 'structure /1', 'structure /1/0'],
        ];

        yield 'soft break behind a ruby without content' => [
            [self::CR, '{"type":"ruby","pairs":[]}', self::SOFT, self::A],
            ['field /0/value', 'structure /1', 'structure /2'],
        ];

        yield 'soft break directly behind a CR that a ruby stands in front of' => [
            ['{"type":"ruby","pairs":[]}', self::CR, self::SOFT, self::A],
            ['structure /0', 'field /1/value', 'structure /2'],
        ];

        yield 'soft break behind a CR of the second line' => [
            ['{"type":"text","value":"\r \n\r"}', self::SOFT, self::A],
            ['field /0/value', 'structure /1'],
        ];

        yield 'soft break behind small caps without content' => [
            [self::CR, self::caps(), self::SOFT, self::A],
            ['field /0/value', 'structure /1', 'structure /2'],
        ];

        yield 'the first of two CRs is text' => [
            [self::caps('{"type":"text","value":"\r\r"}'), self::LF_A],
            ['structure /0', 'field /0/0/value', 'field /1/value'],
            "== \r\r\n   a\n",
        ];

        yield 'a CR in front of content is text' => [[self::caps(self::CR), self::A], ['structure /0'], "== \ra\n"];
    }

    /**
     * C2-W-057: a heading without content is left out and reported.
     */
    public function testAHeadingWithoutContentIsReported(): void
    {
        $this->assertSame(["\n", ['field /extensions', 'structure ']], self::written(self::caps(self::CR), '{"type":"text","value":"\n"}'));
    }

    /**
     * A CR and a blank in front of small caps read back as a heading, so they stay.
     */
    public function testACrThatKeepsTheHeadingStays(): void
    {
        [$source] = self::written('{"type":"text","value":"\r "}', self::caps('{"type":"text","value":"\n"}'));

        $this->assertSame("== \r \n", $source);
        $this->assertInstanceOf(Heading::class, Carve::parse($source)->children[0] ?? null);
    }

    /**
     * @return array{string, array<string>} The source, and the losses at their paths below the heading.
     */
    private static function written(string ...$inlines): array
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],'
            . '"children":[{"type":"heading","level":2,"children":[' . implode(',', $inlines) . ']}]}',
        ));

        return [
            $written->source, array_map(
                static fn (Diagnostic $entry): string => strstr($entry->code->value, '-', true) . ' '
                . str_replace('/children', '', (string)preg_replace('~^/children/0~', '', (string)$entry->path)),
                $written->diagnostics,
            ),
        ];
    }

    private static function caps(string ...$inlines): string
    {
        return '{"type":"small_caps","children":[' . implode(',', $inlines) . ']}';
    }

    private static function extension(string ...$inlines): string
    {
        return '{"type":"inline_extension","name":"x.y","version":"1","children":[],"fallback":[' . implode(',', $inlines) . ']}';
    }
}
