<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-124: a line of a line block names each node that does not read back, and no other (carve#8712, carve#8731).
 */
final class LineBlockLosses8712Test extends TestCase
{
    /**
     * @param list<list<\MarkupCarve\Carve\Ast\InlineContent>> $lines
     * @param string $source
     * @param list<string> $losses The paths below the line block, without `children`.
     */
    #[DataProvider('blocks')]
    public function testNamesTheLostNodes(array $lines, string $source, array $losses): void
    {
        $block = new LineBlock(array_map(static fn (array $nodes): Line => new Line($nodes), $lines));
        $written = Carve::writeWithDiagnostics(new Document([$block]));
        $found = array_map(static function (Diagnostic $entry): string {
            self::assertSame('structure-unspellable', $entry->code->value);

            return str_replace('/children/', '/', substr((string)$entry->path, strlen('/children/0')));
        }, $written->diagnostics);

        self::assertSame(["::: |\n" . $source . "\n:::\n", $losses], [$written->source, $found]);
    }

    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\LineBlock): \MarkupCarve\Carve\Ast\BlockContent $host
     * @param string $path
     */
    #[DataProvider('hosts')]
    public function testNamesTheLostNodesInEachHost(Closure $host, string $path): void
    {
        $block = new LineBlock([new Line([new Strong([new Text('a'), new SoftBreak(), new Text('b')])])]);
        $written = Carve::writeWithDiagnostics(new Document([$host($block)]));

        self::assertSame(
            [$path . '/children/0/children/0', $path . '/children/0/children/0/children/1'],
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    /**
     * @return iterable<string, array{\Closure(\MarkupCarve\Carve\Ast\Node\LineBlock): \MarkupCarve\Carve\Ast\BlockContent, string}>
     */
    public static function hosts(): iterable
    {
        yield 'div' => [static fn (LineBlock $block): Div => new Div([$block]), '/children/0/children/0'];
        yield 'list item' => [
            static fn (LineBlock $block): ListNode => new ListNode(
                [new ListItem([$block])],
                new ListNodeMarkerBullet(BulletChar::Hyphen),
                ListSpacing::Tight,
            ),
            '/children/0/children/0/children/0',
        ];

        yield 'description' => [
            static fn (LineBlock $block): DefinitionList => new DefinitionList([
                new DefinitionTerm([new Text('t')]),
                new DefinitionDescription([$block]),
            ]),
            '/children/0/children/1/children/0',
        ];
    }

    /**
     * @return iterable<string, array{list<list<\MarkupCarve\Carve\Ast\InlineContent>>, string, list<string>}>
     */
    public static function blocks(): iterable
    {
        [$a, $b, $c, $soft, $hard] = [new Text('a'), new Text('b'), new Text('c'), new SoftBreak(), new HardBreak()];
        $comment = static fn (string $value): Comment => new Comment(CommentForm::Line, $value);

        yield 'soft break in a strong' => [[[new Strong([$a, $soft, $b])], [$c]], "*a\nb*\nc", ['/0/0', '/0/0/1']];
        yield 'hard break in a strong' => [[[new Strong([$a, $hard, $b])], [$c]], "*a\nb*\nc", ['/0/0', '/0/0/1']];
        yield 'break in a strong in a link' => [
            [[new Link([new Text('k'), new Strong([$a, $soft, $b])], href: '/u')]],
            "[k{*a\nb*}](/u)",
            ['/0/0', '/0/0/1', '/0/0/1/1'],
        ];

        yield 'a hard break behind a blank reads back' => [[[new Strong([new Text('a '), $hard, $b])]], "*a \\\nb*", ['/0/0']];
        yield 'small caps have no mark' => [[[new SmallCaps([new Strong([$a, $soft, $b])])]], "*a\nb*", ['/0/0', '/0/0/0', '/0/0/0/1']];

        yield 'a comment escapes the strong behind it' => [[[$comment('x\\'), new Strong([$a])]], '%% x\\*a*', ['/0/0', '/0/1']];
        yield 'a comment escapes the code behind it' => [[[$comment('x\\'), new Code('a')]], '%% x\\`a`', ['/0/0', '/0/1']];
        yield 'an escaped backslash escapes nothing' => [[[$comment('x\\\\'), new Strong([$a])]], '%% x\\\\*a*', ['/0/0']];
        yield 'only the brace is escaped' => [[[$comment('x\\'), new Strong([$a]), $b]], '%% x\\{*a*}b', ['/0/0']];
        yield 'a comment escapes the closer' => [[[new Strong([$b, $comment('x\\')]), $c]], '{*b %% x\\*}c', ['/0/0', '/0/0/1']];
        yield 'a strong that ends in a comment reads back' => [
            [[new Text('a '), new Strong([$b, $comment('x')])]],
            'a {*b %% x*}',
            ['/0/1/1'],
        ];

        yield 'only the escaped mark of its own line' => [
            [[$comment('x\\'), new Strong([$a])], [$comment('x\\'), new Strong([$a]), $b]],
            "%% x\\*a*\n%% x\\{*a*}b",
            ['/0/0', '/0/1', '/1/0'],
        ];

        yield 'a hard break that splits its line' => [[[$hard, $b]], "\\\nb", ['/0/1']];
        yield 'a hard break behind a blank that splits its line' => [
            [[new Text('a '), $hard, new Strong([$b]), $c]],
            "a \\\n{*b*}c",
            ['/0/2'],
        ];

        yield 'a hard break at the end of its line' => [[[new Text('a '), $hard], [$c]], "a \\\nc", []];
        yield 'an empty text before a comment' => [[[new Text(''), $comment('x')]], '', ['/0/1']];
        yield 'a soft break before a comment' => [[[$a, $soft, $comment('x')]], 'a', ['/0/1', '/0/2']];
    }
}
