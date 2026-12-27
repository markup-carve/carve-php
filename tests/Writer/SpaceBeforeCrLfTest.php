<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-022: a no-break space before a CR and a line feed has no spelling, and must not become a hard break unreported.
 */
final class SpaceBeforeCrLfTest extends TestCase
{
    /**
     * @var string
     */
    private const SPACE = '{"type":"non_breaking_space"}';

    /**
     * @return iterable<string, array{string, string, list<string>}> What stands behind `a` and a no-break space.
     */
    public static function lineEnds(): iterable
    {
        yield 'CR and line feed' => ['{"type":"text","value":"\r\nb"}', "a\u{A0}\r\nb\n", ['field-unspellable /2/value']];
        yield 'CR, a blank and line feed' => ['{"type":"text","value":"\r \nb"}', "a\u{A0}\r\nb\n", ['field-unspellable /2/value']];
        yield 'an empty text before them' => [
            '{"type":"text","value":""},{"type":"text","value":"\r\nb"}',
            "a\u{A0}\r\nb\n",
            ['field-unspellable /3/value'],
        ];

        yield 'two texts' => [
            '{"type":"text","value":"\r"},{"type":"text","value":"\nb"}',
            "a\u{A0}\nb\n",
            ['field-unspellable /2/value', 'field-unspellable /3/value'],
        ];

        yield 'small caps' => [
            '{"type":"small_caps","children":[{"type":"text","value":"\r\nb"}]}',
            "a\u{A0}\r\nb\n",
            ['structure-unspellable /2', 'field-unspellable /2/children/0/value'],
        ];
    }

    /**
     * @param string $behind
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('lineEnds')]
    public function testANoBreakSpaceBeforeALineEndingIsWrittenAsTheCharacter(string $behind, string $source, array $losses): void
    {
        $paragraph = '{"type":"paragraph","children":[{"type":"text","value":"a"},' . self::SPACE . ',' . $behind . ']}';
        $this->assertWrite($paragraph, '/children/0/children', $source, ['structure-unspellable /1', ...$losses]);
        self::assertStringNotContainsString('<br>', Carve::render($source));
    }

    public function testTheBackslashBeforeTheSpaceIsWrittenAsTheFormatterWritesIt(): void
    {
        $paragraph = '{"type":"paragraph","children":[{"type":"text","value":"[x](u) a\\\\"},' . self::SPACE
            . ',{"type":"text","value":"\r\nb"}]}';
        $source = "\\[x](u) a\\\u{A0}\r\nb\n";
        $this->assertWrite($paragraph, '/children/0/children', $source, ['structure-unspellable /1', 'field-unspellable /2/value']);
        self::assertSame(str_replace("\r", '', $source), Carve::format($source));
    }

    /**
     * @param string $block
     * @param string $below The path that the losses start from.
     * @param string $source
     * @param list<string> $losses
     */
    private function assertWrite(string $block, string $below, string $source, array $losses): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[' . $block . ']}');
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame($source, $result->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . substr((string)$entry->path, strlen($below)),
            $result->diagnostics,
        ));
    }
}
