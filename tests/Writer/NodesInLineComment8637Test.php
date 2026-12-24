<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-024, C2-W-117, C2-W-124: each node that a line comment takes has its own loss (carve#8637).
 */
final class NodesInLineComment8637Test extends TestCase
{
    /**
     * @var string
     */
    private const QUOTED = '[{"type":"text","value":"q"},{"type":"comment","form":"line","value":"hi"}]';

    /**
     * @var string
     */
    private const CODE = '{"type":"code","value":"x"}';

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function paragraphs(): iterable
    {
        $strong = '{"type":"strong","children":' . self::QUOTED . '}';
        $losses = ['structure-unspellable 0', 'field-unspellable 0/children/1/value', 'structure-unspellable 1'];

        yield 'a strong, then a code span' => [$strong . ',' . self::CODE, "{*q %% hi*}`x`\n", $losses];
        yield 'a link, then a code span' => [
            '{"type":"link","href":"u","children":' . self::QUOTED . '},' . self::CODE,
            "[q %% hi](u)`x`\n",
            $losses,
        ];

        yield 'a strong, then a mention' => [$strong . ',{"type":"mention","kind":"user","target":"m"}', "{*q %% hi*}@m\n", $losses];
        yield 'a strong, then an image over two lines' => [
            $strong . ',{"type":"image","src":"u","alt":"i\nj"}',
            "{*q %% hi*}![i\nj](u)\n",
            $losses,
        ];

        yield 'a strong, then a strong' => [
            $strong . ',{"type":"strong","children":[{"type":"text","value":"b"}]}',
            "{*q %% hi*}*b*\n",
            [...$losses, 'field-unspellable 1/children/0/value'],
        ];

        $text = '{"type":"text","value":"a"},{"type":"comment","form":"line","value":"x"},';
        $end = '{"type":"hard_break"},{"type":"text","value":"b"}';

        yield 'a hard break' => [$text . $end, "a %% x\\\nb\n", ['field-unspellable 1/value', 'structure-unspellable 2']];
        yield 'a code span and a hard break' => [
            $text . self::CODE . ',' . $end,
            "a %% x`x`\\\nb\n",
            ['field-unspellable 1/value', 'structure-unspellable 2', 'structure-unspellable 3'],
        ];

        yield 'a second comment with a line feed' => [
            $text . self::CODE . ',{"type":"comment","form":"line","value":"y\nz"}',
            "a %% x`x` %% y z\n",
            ['field-unspellable 1/value', 'structure-unspellable 2', 'structure-unspellable 3'],
        ];

        yield 'a strong that ends in a comment with a line feed' => [
            '{"type":"strong","children":[{"type":"comment","form":"line","value":"c\nz"}]}',
            "{* %% c z*}\n",
            ['structure-unspellable 0', 'field-unspellable 0/children/0/value'],
        ];

        yield 'a soft break ends the comment' => [
            $text . '{"type":"soft_break"},' . self::CODE,
            "a %% x\n`x`\n",
            [],
        ];

        $slash = '{"type":"text","value":"a"},{"type":"comment","form":"line","value":"z\\\\"},';

        yield 'a line feed in a text ends the line of a comment that ends in a backslash' => [
            $slash . '{"type":"text","value":"\nb"},' . $end,
            "a %% z\\\nb\\\nb\n",
            ['field-unspellable 2/value'],
        ];

        $image = '{"type":"image","src":"u","alt":"i\nj"}';

        yield 'so does a line feed in an image' => [
            $slash . $image . ',' . $end,
            "a %% z\\![i\nj](u)\\\nb\n",
            ['field-unspellable 1/value', 'structure-unspellable 2'],
        ];

        $behind = [
            'an image' => [$image, "![i\nj](u)"],
            'math' => ['{"type":"math","display":false,"value":"i\nj"}', "$`i\nj`"],
            'a braced comment' => ['{"type":"comment","form":"braced","value":"i\nj"}', "{% i\nj %}"],
        ];
        foreach ($behind as $name => [$node, $source]) {
            yield "a strong that ends on the second line of $name" => [
                '{"type":"strong","children":[' . $text . $node . ',{"type":"text","value":"z"}]}',
                "*a %% x{$source}z*\n",
                ['field-unspellable 0/children/1/value', 'structure-unspellable 0/children/2'],
            ];
        }

        $long = str_repeat('y', 40_000);

        yield 'a second comment with 40,000 characters' => [
            $text . '{"type":"comment","form":"line","value":"' . $long . '"}',
            "a %% x %% $long\n",
            ['field-unspellable 1/value', 'structure-unspellable 2'],
        ];
    }

    /**
     * @param string $children
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('paragraphs')]
    public function testEachNodeHasALoss(string $children, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[' . $children . ']}]}',
        ));

        self::assertSame($source, $written->source);
        self::assertSame($losses, array_map(
            static fn ($entry): string => $entry->code->value . ' ' . substr((string)$entry->path, strlen('/children/0/children/')),
            $written->diagnostics,
        ));
    }
}
